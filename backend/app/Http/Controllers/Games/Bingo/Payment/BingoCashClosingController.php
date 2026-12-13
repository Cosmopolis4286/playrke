<?php

namespace App\Http\Controllers\Games\Bingo\Payment;

use App\Domains\Games\Bingo\Services\Cash\CashClosingService;
use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Roles\Commerce;
use App\Models\Roles\Subsidiary;
use App\Models\User;
use App\Services\Roles\RoleUserService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cierre de caja diario: el revisor (agencia sobre sus vendedores, comercializadora
 * sobre su red, admin sobre todos) contrasta el efectivo entregado con lo esperado.
 */
final class BingoCashClosingController extends Controller
{
    public function __construct(
        private readonly CashClosingService $service,
        private readonly RoleUserService $roles,
    ) {
    }

    public function close(Request $request) : JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'seller_user_id' => ['required', 'string'],
            'currency_id' => ['required', 'string'],
            'counted' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $scope = $this->scope();
        abort_if($scope !== null && ! in_array($data['seller_user_id'], $scope, true), 403);

        return $this->handleServiceJson(function() use ($data) {
            $closing = $this->service->close(
                CarbonImmutable::createFromFormat('Y-m-d', $data['date']),
                $data['seller_user_id'],
                $data['currency_id'],
                (float) $data['counted'],
                (int) Auth::id(),
                $this->role(),
                $data['notes'] ?? null,
            );

            return ['difference' => (float) $closing->difference];
        });
    }

    public function index(Request $request) : Response
    {
        $date = CarbonImmutable::createFromFormat('Y-m-d', $request->query('date', now()->toDateString())) ?: CarbonImmutable::today();
        $rows = $this->service->summary($date, $this->scope());

        $sellers = User::whereIn('id', $rows->pluck('seller_user_id')->unique())->get(['id', 'username'])->keyBy(fn ($u) => (string) $u->id);
        $currencies = Currency::whereIn('id', $rows->pluck('currency_id')->unique())->get(['id', 'iso_code', 'symbol'])->keyBy(fn ($c) => (string) $c->id);

        return Inertia::render('Roles/Admin/BingoCashClosings/Index', [
            'title' => 'Cierre de caja',
            'date' => $date->toDateString(),
            'rows' => $rows->map(fn (array $r) => $r + [
                'seller' => $sellers->get($r['seller_user_id'])?->username ?? $r['seller_user_id'],
                'currency_code' => $currencies->get($r['currency_id'])?->iso_code,
                'currency_symbol' => $currencies->get($r['currency_id'])?->symbol,
            ])->values(),
        ]);
    }

    private function role() : string
    {
        return match ($prefix = $this->roles->getActiveUserRolePrefix((int) Auth::id())) {
            'superadmin', 'admin' => 'admin',
            default => $prefix,
        };
    }

    /** @return string[]|null user_ids de vendedores visibles; null = todos (admin). */
    private function scope() : ?array
    {
        $userId = (string) Auth::id();

        return match ($this->role()) {
            'admin' => null,
            'commerce' => Commerce::where('user_id', $userId)->first()?->networkUserIds() ?? [],
            'subsidiary' => Subsidiary::where('user_id', $userId)->first()?->networkUserIds() ?? [],
            default => abort(403),
        };
    }
}
