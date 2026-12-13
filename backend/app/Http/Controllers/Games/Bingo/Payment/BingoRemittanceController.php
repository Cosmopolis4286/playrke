<?php

namespace App\Http\Controllers\Games\Bingo\Payment;

use App\Domains\Games\Bingo\Models\Remittance\BingoAgencyRemittance;
use App\Domains\Games\Bingo\Services\Remittance\AgencyRemittanceService;
use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Platform\DepositAccount;
use App\Models\Roles\Commerce;
use App\Models\Roles\CommerceReceivingAccount;
use App\Models\Roles\Subsidiary;
use App\Services\NotificationService;
use App\Services\Roles\RoleUserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * Remesas de la agencia a su comercializadora (ver AgencyRemittanceService).
 *
 *  - subsidiary: ve lo que adeuda, declara remesas (con comprobante) a una cuenta
 *    de su comercializadora y consulta su historial.
 *  - commerce: administra sus cuentas receptoras y confirma o disputa las remesas
 *    de sus agencias.
 *  - admin/superadmin: solo lectura de todas las remesas.
 */
final class BingoRemittanceController extends Controller
{
    public function __construct(
        private readonly AgencyRemittanceService $service,
        private readonly RoleUserService $roles,
        private readonly NotificationService $notifications,
    ) {
    }

    public function accountStore(Request $request) : JsonResponse
    {
        $commerce = $this->commerceOrFail();

        $data = $request->validate([
            'currency_id' => ['required', 'string', Rule::exists('currencies', 'id')],
            'method' => ['required', Rule::in(array_keys(DepositAccount::METHODS))],
            'label' => ['required', 'string', 'max:80'],
            'bank_name' => ['nullable', 'string', 'max:80'],
            'holder_name' => ['required', 'string', 'max:120'],
            'holder_document' => ['nullable', 'string', 'max:40'],
            'account_identifier' => ['required', 'string', 'max:120'],
        ]);

        return $this->handleServiceJson(fn () => [
            'account' => CommerceReceivingAccount::create($data + ['commerce_id' => (string) $commerce->id, 'status' => 'ACTIVE'])
                ->load('currency')->toArrayForUi(),
        ]);
    }

    public function accountToggle(string $account) : JsonResponse
    {
        $commerce = $this->commerceOrFail();
        $row = CommerceReceivingAccount::where('id', $account)->where('commerce_id', $commerce->id)->firstOrFail();
        $row->update(['status' => $row->status === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE']);

        return response()->json(['success' => true, 'status' => $row->status]);
    }

    public function confirm(Request $request, string $remittance) : JsonResponse
    {
        return $this->resolve($request, $remittance, 'confirm');
    }

    public function dispute(Request $request, string $remittance) : JsonResponse
    {
        return $this->resolve($request, $remittance, 'dispute');
    }

    public function index() : Response
    {
        $role = $this->role();
        $agency = $role === 'subsidiary' ? Subsidiary::where('user_id', Auth::id())->first() : null;
        $commerce = $role === 'commerce' ? Commerce::where('user_id', Auth::id())->first() : null;

        $query = BingoAgencyRemittance::query()
            ->with(['subsidiary:id,name', 'currency:id,iso_code,symbol', 'receivingAccount:id,label'])
            ->when($agency, fn ($q) => $q->where('subsidiary_id', $agency->id))
            ->when($role === 'commerce', fn ($q) => $q->where('commerce_id', $commerce?->id ?? '0'))
            ->orderByRaw("CASE status WHEN 'PENDING' THEN 0 ELSE 1 END")
            ->latest('created_at')
            ->limit(200);

        $currencies = Currency::query()->orderBy('iso_code')->get(['id', 'iso_code', 'symbol'])->keyBy(fn ($c) => (string) $c->id);

        // Saldos: la agencia ve el suyo; la comercializadora el de cada una de sus agencias.
        $balances = collect();
        if ($agency) {
            $balances = $this->balanceRows(collect([$agency]), $currencies);
        } elseif ($commerce) {
            $balances = $this->balanceRows(Subsidiary::where('commerce_id', $commerce->id)->get(['id', 'name', 'user_id', 'commerce_id']), $currencies);
        }

        $accountsOwner = $commerce?->id ?? $agency?->commerce_id;

        return Inertia::render('Roles/Admin/BingoRemittances/Index', [
            'title' => 'Remesas de agencias',
            'role' => $role,
            'balances' => $balances->values(),
            'remittances' => $query->get()->map(fn (BingoAgencyRemittance $r) => [
                'id' => (string) $r->id,
                'agency' => $r->subsidiary?->name,
                'amount' => (float) $r->amount,
                'currency_code' => $r->currency?->iso_code,
                'currency_symbol' => $r->currency?->symbol,
                'reference' => $r->reference,
                'account' => $r->receivingAccount?->label,
                'notes' => $r->notes,
                'status' => $r->status,
                'has_proof' => (bool) $r->proof_path,
                'proof_url' => $r->proof_path ? route('bingo-remittances.proof', ['remittance' => $r->id]) : null,
                'resolution_notes' => $r->resolution_notes,
                'created_at' => $r->created_at?->toIso8601String(),
                'resolved_at' => $r->resolved_at?->toIso8601String(),
            ])->values(),
            'accounts' => $accountsOwner
                ? CommerceReceivingAccount::with('currency:id,iso_code')
                    ->where('commerce_id', $accountsOwner)
                    ->when($role === 'subsidiary', fn ($q) => $q->where('status', 'ACTIVE'))
                    ->orderBy('currency_id')->orderBy('label')->get()->map->toArrayForUi()->values()
                : [],
            'currencies' => $currencies->map(fn ($c) => ['id' => (string) $c->id, 'iso_code' => $c->iso_code])->values(),
            'methods' => collect(DepositAccount::METHODS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
        ]);
    }

    public function proof(string $remittance) : SymfonyResponse
    {
        $row = BingoAgencyRemittance::findOrFail($remittance);
        $this->assertCanSee($row);

        $disk = Storage::disk(BingoAgencyRemittance::DISK);
        abort_unless($row->proof_path && $disk->exists($row->proof_path), 404);

        return $disk->response($row->proof_path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(Request $request) : JsonResponse
    {
        abort_unless($this->role() === 'subsidiary', 403);
        $agency = Subsidiary::where('user_id', Auth::id())->firstOrFail();

        $data = $request->validate([
            'currency_id' => ['required', 'string', Rule::exists('currencies', 'id')],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'reference' => ['required', 'string', 'max:100'],
            'receiving_account_id' => ['nullable', 'string'],
            'notes' => ['nullable', 'string', 'max:500'],
            'proof' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png', 'max:2048'],
        ]);

        return $this->handleServiceJson(function() use ($agency, $data, $request) {
            $remittance = $this->service->declare($agency, $data, (int) Auth::id(), $request->file('proof'));

            $this->notifyBestEffort(
                Commerce::whereKey($agency->commerce_id)->value('user_id'),
                'Remesa por confirmar',
                "La agencia {$agency->name} declaró una remesa de {$remittance->amount}. Confírmala cuando el dinero llegue a tu cuenta.",
            );

            return ['remittance_id' => (string) $remittance->id];
        });
    }

    /** @return array<int, array<string, mixed>>|\Illuminate\Support\Collection */
    private function balanceRows(\Illuminate\Support\Collection $agencies, \Illuminate\Support\Collection $currencies) : \Illuminate\Support\Collection
    {
        return $agencies->flatMap(fn (Subsidiary $a) => $this->service->balances($a)->map(fn (array $row) => $row + [
            'agency' => $a->name,
            'currency_code' => $currencies->get($row['currency_id'])?->iso_code,
            'currency_symbol' => $currencies->get($row['currency_id'])?->symbol,
        ])->values());
    }

    private function assertCanSee(BingoAgencyRemittance $row) : void
    {
        $role = $this->role();

        $allowed = match ($role) {
            'superadmin', 'admin' => true,
            'commerce' => (string) Commerce::where('user_id', Auth::id())->value('id') === (string) $row->commerce_id,
            'subsidiary' => (string) Subsidiary::where('user_id', Auth::id())->value('id') === (string) $row->subsidiary_id,
            default => false,
        };

        abort_unless($allowed, 403);
    }

    private function commerceOrFail() : Commerce
    {
        abort_unless($this->role() === 'commerce', 403);

        return Commerce::where('user_id', Auth::id())->firstOrFail();
    }

    private function notifyBestEffort(mixed $userId, string $title, string $message) : void
    {
        if (! $userId) {
            return;
        }

        try {
            $this->notifications->create((string) $userId, 'GAME_ALERT', $title, $message, ['url' => '/bingo/remittances']);
        } catch (Throwable) {
            // El aviso es best-effort: la remesa ya quedó registrada.
        }
    }

    private function resolve(Request $request, string $remittanceId, string $action) : JsonResponse
    {
        $commerce = $this->commerceOrFail();
        $notes = $request->validate(['notes' => ['nullable', 'string', 'max:500']])['notes'] ?? null;

        $row = BingoAgencyRemittance::where('id', $remittanceId)->where('commerce_id', $commerce->id)->firstOrFail();

        return $this->handleServiceJson(function() use ($row, $action, $notes) {
            $done = $action === 'confirm'
                ? $this->service->confirm($row, (int) Auth::id(), $notes)
                : $this->service->dispute($row, (int) Auth::id(), $notes);

            $this->notifyBestEffort(
                Subsidiary::whereKey($done->subsidiary_id)->value('user_id'),
                $action === 'confirm' ? 'Remesa confirmada' : 'Remesa disputada',
                $action === 'confirm'
                    ? "Tu comercializadora confirmó la remesa de {$done->amount}."
                    : "Tu comercializadora disputó la remesa de {$done->amount}" . ($notes ? ": {$notes}" : '.') . ' Revisa y vuelve a declararla.',
            );

            return ['status' => $done->status];
        });
    }

    private function role() : string
    {
        return $this->roles->getActiveUserRolePrefix((int) Auth::id());
    }
}
