<?php

namespace App\Services\Roles\Admin;

use App\Models\KycDocument;
use App\Models\User;
use App\Services\KycService;
use App\Support\ShortCache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Throwable;

/**
 * Capa admin sobre KycService: cola de revisión (listado/detalle/stats/
 * historial) de documentos enviados por jugadores. KycService concentra la
 * lógica de dominio (submitDocument/approve/reject, usada también desde el
 * lado jugador); este servicio solo arma las vistas de consulta que el panel
 * admin necesita y delega aprobar/rechazar al service existente.
 */
final class AdminKycService
{
    public const STATS_CACHE_KEY = 'kyc:admin-stats';

    private const PAGE_SIZE = 20;

    public function __construct(
        private readonly KycService $kycService,
    ) {
    }

    /** Últimos accesos a un documento: quién y cuándo (para el detalle). */
    public function accessLog(KycDocument $document) : array
    {
        return DB::table('kyc_access_logs as l')
            ->leftJoin('users as u', 'u.id', '=', 'l.user_id')
            ->where('l.kyc_document_id', $document->id)
            ->orderByDesc('l.created_at')
            ->limit(30)
            ->get(['l.action', 'l.ip_address', 'l.created_at', 'u.username'])
            ->map(fn ($r) => [
                'action' => $r->action,
                'username' => $r->username,
                'ip_address' => $r->ip_address,
                'created_at' => \Illuminate\Support\Carbon::parse($r->created_at)->format('d/m/Y H:i:s'),
            ])->all();
    }

    public function approve(KycDocument $document) : void
    {
        $this->kycService->approve($document, Auth::user());
    }

    /**
     * @return LazyCollection<int, KycDocument>
     */
    public function exportForCsv(array $filters = []) : LazyCollection
    {
        $query = $this->buildFilteredQuery($filters);

        return $query->reorder()->orderByDesc($query->getModel()->getQualifiedKeyName())->lazy(500);
    }

    /**
     * $filters acepta: status (pending|approved|rejected|all), document_type,
     * search (nombre/username/email del jugador). Sin filtro de status,
     * PENDING es el valor por defecto real de trabajo del admin — es la cola
     * de documentos por revisar, no un archivo histórico.
     */
    public function fetchList(array $filters = [], int $page = 1) : array
    {
        $paginator = $this->buildFilteredQuery($filters)
            ->latest('created_at')
            ->paginate(self::PAGE_SIZE, ['*'], 'page', $page);

        return [
            'columns' => $this->columns(),
            'rows' => $this->rowsWithSharedFlag($paginator->getCollection()),
            'total' => $paginator->total(),
            'per_page' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ];
    }

    /** Registra que el usuario abrió un documento (o exportó el CSV, con $document null). */
    public function logAccess(?KycDocument $document, string $action) : void
    {
        try {
            DB::table('kyc_access_logs')->insert([
                'kyc_document_id' => $document?->id,
                'user_id' => Auth::id(),
                'action' => $action,
                'ip_address' => request()->ip(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            // El registro nunca debe impedir que el revisor trabaje; queda en el log de la app.
            \Illuminate\Support\Facades\Log::warning('[KYC] No se pudo registrar el acceso', ['error' => $e->getMessage()]);
        }
    }

    public function reject(KycDocument $document, string $reason, ?string $code = null) : void
    {
        $this->kycService->reject($document, Auth::user(), $reason, $code);
    }

    /** Otras cuentas que enviaron el mismo documento (misma huella de tipo + número). */
    public function sharedDocumentAccounts(KycDocument $document) : array
    {
        if (! $document->document_number_hash) {
            return [];
        }

        return DB::table('kyc_documents as d')
            ->join('users as u', 'u.id', '=', 'd.user_id')
            ->where('d.document_number_hash', $document->document_number_hash)
            ->where('d.user_id', '!=', $document->user_id)
            ->where('d.status', '!=', KycDocument::STATUS_SUPERSEDED)
            ->distinct()
            ->limit(10)
            ->get(['u.id', 'u.username', 'u.kyc_status'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'username' => $r->username, 'kyc_status' => $r->kyc_status])
            ->all();
    }

    public function show(KycDocument $document) : array
    {
        $document->load('user:id,first_name,last_name,username,email,kyc_level,kyc_status');

        return [
            'id' => (string) $document->id,
            'document_type' => $document->document_type,
            'document_number' => $document->document_number,
            'status' => $document->status,
            'rejection_reason' => $document->rejection_reason,
            'reviewed_at' => $document->reviewed_at?->format('d/m/Y H:i:s'),
            'reviewed_by' => $this->reviewerName($document),
            'created_at' => $document->created_at?->format('d/m/Y H:i:s'),
            'has_front' => (bool) $document->front_path,
            'has_back' => (bool) $document->back_path,
            'has_selfie' => (bool) $document->selfie_path,
            'user' => [
                'id' => (string) $document->user->id,
                'full_name' => trim("{$document->user->first_name} {$document->user->last_name}"),
                'username' => $document->user->username,
                'email' => $document->user->email,
                'kyc_level' => $document->user->kyc_level,
                'kyc_status' => $document->user->kyc_status,
            ],
            'history' => $this->historyFor($document),
            'shared_document_accounts' => $this->sharedDocumentAccounts($document),
        ];
    }

    /**
     * Contadores para los StatTile del panel — total pendiente (la cola de
     * trabajo real), aprobados/rechazados hoy (productividad del día) y tasa
     * de rechazo histórica (señal de calidad de las solicitudes entrantes).
     */
    public function stats() : array
    {
        // Una sola pasada (antes 5 conteos sobre toda la tabla) y con caché corta; se invalida al enviar o resolver.
        return ShortCache::remember(self::STATS_CACHE_KEY, (int) config('kyc.stats_cache_seconds', 30), function() {
            $today = now()->startOfDay();
            $row = DB::table('kyc_documents')->selectRaw(
                "COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending, "
                . "COALESCE(SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END), 0) AS approved, "
                . "COALESCE(SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END), 0) AS rejected, "
                . "COALESCE(SUM(CASE WHEN status = 'approved' AND reviewed_at >= ? THEN 1 ELSE 0 END), 0) AS approved_today, "
                . "COALESCE(SUM(CASE WHEN status = 'rejected' AND reviewed_at >= ? THEN 1 ELSE 0 END), 0) AS rejected_today",
                [$today, $today],
            )->first();

            $reviewed = (int) $row->approved + (int) $row->rejected;

            return [
                'pending' => (int) $row->pending,
                'approved_today' => (int) $row->approved_today,
                'rejected_today' => (int) $row->rejected_today,
                // Los reemplazados (superseded) no son rechazos: no entran en la tasa.
                'rejection_rate' => $reviewed > 0 ? round(((int) $row->rejected / $reviewed) * 100, 1) : 0.0,
            ];
        });
    }

    private function buildFilteredQuery(array $filters = [])
    {
        $status = $filters['status'] ?? KycDocument::STATUS_PENDING;

        return KycDocument::query()
            ->with('user:id,first_name,last_name,username,email,kyc_level')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(! empty($filters['document_type']), fn ($q) => $q->where('document_type', $filters['document_type']))
            ->when(! empty($filters['search']), function($q) use ($filters) {
                $term = $filters['search'];
                $q->whereHas('user', function($userQuery) use ($term) {
                    $userQuery->where('first_name', 'LIKE', \App\Support\Search\SearchTerm::prefix((string) $term))
                        ->orWhere('last_name', 'LIKE', \App\Support\Search\SearchTerm::prefix((string) $term))
                        ->orWhere('username', 'LIKE', \App\Support\Search\SearchTerm::prefix((string) $term))
                        ->orWhere('email', 'LIKE', \App\Support\Search\SearchTerm::prefix((string) $term));
                });
            });
    }

    private function columns() : array
    {
        return [
            ['key' => 'player_name',     'label' => 'Jugador',        'sortable' => false],
            ['key' => 'document_type',   'label' => 'Tipo documento', 'sortable' => false],
            ['key' => 'kyc_level',       'label' => 'Nivel KYC',      'sortable' => false],
            ['key' => 'status',          'label' => 'Estado',         'sortable' => false],
            ['key' => 'submitted_at',    'label' => 'Enviado',        'sortable' => false],
        ];
    }

    /**
     * Envíos previos del mismo usuario (excluyendo el documento actual) —
     * contexto de decisión clave: un jugador con 3 rechazos previos amerita
     * más escrutinio que uno enviando por primera vez.
     */
    private function historyFor(KycDocument $document) : array
    {
        return KycDocument::where('user_id', $document->user_id)
            ->where('id', '!=', $document->id)
            ->latest('created_at')
            ->limit(10)
            ->get()
            ->map(fn (KycDocument $d) => [
                'id' => (string) $d->id,
                'document_type' => $d->document_type,
                'status' => $d->status,
                'rejection_reason' => $d->rejection_reason,
                'created_at' => $d->created_at?->format('d/m/Y H:i:s'),
                'reviewed_at' => $d->reviewed_at?->format('d/m/Y H:i:s'),
            ])
            ->values()
            ->all();
    }

    private function reviewerName(KycDocument $document) : ?string
    {
        if (! $document->reviewed_by) {
            return null;
        }

        $reviewer = User::query()->select('id', 'first_name', 'last_name', 'username')->find($document->reviewed_by);

        if (! $reviewer) {
            return null;
        }

        return trim("{$reviewer->first_name} {$reviewer->last_name}") ?: $reviewer->username;
    }

    /**
     * Filas de la página con la marca "documento compartido con otra cuenta": una sola consulta agrupada por huella
     * para toda la página (no una por fila).
     */
    private function rowsWithSharedFlag($documents) : \Illuminate\Support\Collection
    {
        $hashes = $documents->pluck('document_number_hash')->filter()->unique()->values();
        $shared = $hashes->isEmpty() ? collect() : DB::table('kyc_documents')
            ->whereIn('document_number_hash', $hashes->all())
            ->where('status', '!=', KycDocument::STATUS_SUPERSEDED)
            ->groupBy('document_number_hash')
            ->havingRaw('COUNT(DISTINCT user_id) > 1')
            ->pluck('document_number_hash')
            ->flip();

        return $documents->map(fn (KycDocument $d) => $this->toRow($d) + [
            'shared_document' => $d->document_number_hash !== null && $shared->has($d->document_number_hash),
        ])->values();
    }

    private function toRow(KycDocument $document) : array
    {
        return [
            'id' => (string) $document->id,
            'document_type' => $document->document_type,
            'kyc_level' => $document->user?->kyc_level,
            'status' => $document->status,
            'player_name' => trim("{$document->user?->first_name} {$document->user?->last_name}"),
            'player_username' => $document->user?->username,
            'player_email' => $document->user?->email,
            'submitted_at' => $document->created_at?->format('d/m/Y H:i:s'),
        ];
    }
}
