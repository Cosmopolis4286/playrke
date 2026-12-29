<?php

namespace App\Domains\Games\Bingo\Services\Report;

use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Models\Roles\Commerce;
use App\Models\Roles\Subsidiary;
use App\Services\Roles\RoleUserService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Consultas, alcance por rol y mapeo de filas de los reportes de Bingo (cartones vendidos, ventas por sala y por
 * vendedor, ganadores). Extraído de BingoReportController, que conserva solo la capa HTTP (validar, paginar, exportar).
 * Guarda el rol y el alcance del usuario por request, por eso NO debe registrarse como singleton.
 */
final class BingoReportQueryService
{
    /** Rol activo del usuario, resuelto una sola vez por request. */
    private ?string $activeRole = null;

    /** @var array{owner: string, network: string[]}|false|null false = aún no resuelto */
    private array|null|false $ownerScope = false;

    public function __construct(
        private readonly \App\Services\Security\UserContextService $userContext,
        private readonly RoleUserService $roleUserService,
    ) {
    }

    public function activeRole() : string
    {
        return $this->activeRole ??= (string) $this->roleUserService->getActiveUserRolePrefix((int) Auth::id());
    }

    /**
     * Scope para queries sobre BingoRoom en los reportes a nivel SALA
     * (Reporte de Ventas / Ventas por Sala): solo las salas propias. Esos
     * reportes muestran la economía completa de la sala (comisión de
     * plataforma y de sala, neto) — dato del dueño de la sala, no de quien
     * vendió cartones en ella. Las ventas de la red en salas ajenas siguen
     * visibles en Cartones/Ganadores (applySaleScope) y en el Resumen
     * Financiero del comercio.
     */
    public function applyRoomScope(Builder $query) : Builder
    {
        $scope = $this->ownerScope();

        if ($scope === null) {
            return $query;
        }

        return $query->where($query->getModel()->qualifyColumn('creator_user_id'), $scope['owner']);
    }

    /**
     * Scope para queries sobre filas de VENTA (BingoCard, BingoCardPrize —
     * ambas con room_id y seller_user_id):
     * - vendedor: solo las que vendió él;
     * - dueño: todo lo ocurrido en SUS salas + lo vendido por SU red en
     *   cualquier otra sala (p. ej. sus vendedores en una sala pública);
     * - admin: sin filtro.
     */
    public function applySaleScope(Builder $query) : Builder
    {
        $model = $query->getModel();

        if ($this->isSellerView()) {
            return $query->where($model->qualifyColumn('seller_user_id'), (string) Auth::id());
        }

        $scope = $this->ownerScope();

        if ($scope === null) {
            return $query;
        }

        return $query->where(function(Builder $q) use ($model, $scope) {
            $q->whereIn($model->qualifyColumn('room_id'), BingoRoom::query()->select('id')->where('creator_user_id', $scope['owner']))
                ->orWhereIn($model->qualifyColumn('seller_user_id'), $scope['network']);
        });
    }

    /**
     * Aborta con 403 si la sala pedida (route-model-binding directo, ej.
     * salesReportByRoom) no está dentro del scope del usuario — mismo
     * criterio que applyRoomScope() pero para una sala puntual.
     */
    public function assertRoomInScope(BingoRoom $room) : void
    {
        // Vendedor: solo salas donde tiene ventas propias (ver isSellerView()).
        if ($this->isSellerView()) {
            abort_unless(
                BingoCardLot::where('room_id', $room->id)->where('seller_user_id', (string) Auth::id())->exists(),
                403,
            );

            return;
        }

        $scope = $this->ownerScope();

        if ($scope === null) {
            return;
        }

        abort_if((string) $room->creator_user_id !== $scope['owner'], 403);
    }

    /**
     * Página del reporte de Ventas (filas + resumen + paginación), común al
     * render Inertia y al refetch paginado.
     *
     * @return array{rows: array, summary: array, paginator: LengthAwarePaginator|null}
     */
    public function buildSalesReport(?string $currency, ?string $dateFilter, Collection $currenciesById, int $perPage, int $page) : array
    {
        if ($this->isSellerView()) {
            $paginator = $this->sellerSalesRowsQuery($dateFilter, $currency)->paginate($perPage, ['*'], 'page', $page);

            return [
                'rows' => $this->mapSellerSalesRows($paginator->getCollection(), $currenciesById),
                'summary' => $this->sellerSalesSummary($dateFilter, $currency, $currenciesById),
                'paginator' => $paginator,
            ];
        }

        $paginator = $this->salesReportRoomsQuery($dateFilter)->paginate($perPage, ['*'], 'page', $page);

        return [
            'rows' => $this->mapSalesReportRows($paginator->getCollection(), $currency, $currenciesById),
            'summary' => $this->salesReportSummary($dateFilter, $currency, $currenciesById),
            'paginator' => $paginator,
        ];
    }

    /**
     * Columnas de la tabla de Cartones Vendidos — compartidas entre el render
     * inicial y el refetch paginado para que ambos formatos coincidan siempre.
     */
    public function cardsSoldColumns() : array
    {
        return [
            ['key' => 'id', 'label' => 'ID', 'sortable' => true],
            ['key' => 'card_number', 'label' => 'Número de Cartón', 'sortable' => true],
            ['key' => 'room_name', 'label' => 'Sala', 'sortable' => true],
            ['key' => 'player_name', 'label' => 'Jugador', 'sortable' => true],
            ['key' => 'sale_date', 'label' => 'Fecha de Venta', 'sortable' => true],
            ['key' => 'amount', 'label' => 'Monto', 'sortable' => true],
            ['key' => 'currency', 'label' => 'Moneda', 'sortable' => true],
            ['key' => 'status', 'label' => 'Estado', 'sortable' => true],
        ];
    }

    /**
     * Query base del reporte de Cartones Vendidos, con los mismos filtros
     * aplicados tanto en el render Inertia como en el refetch server-side.
     */
    public function cardsSoldQuery(?string $currency, ?string $dateFilter) : \Illuminate\Database\Eloquent\Builder
    {
        $query = BingoCard::query()
            ->with(['room', 'roomUser.user', 'currency', 'cardLot'])
            ->orderByDesc('created_at');

        $this->applySaleScope($query);

        if ($currency) {
            $query->where('currency_id', $currency);
        }

        if ($dateFilter) {
            $query->whereOnDay('created_at', $dateFilter);
        }

        return $query;
    }

    /**
     * Etiquetas de estado de BingoCard, compartidas entre el render Inertia
     * (primera página) y el endpoint de paginación (cardsSoldData).
     *
     * @return array<int, string>
     */
    public function cardStatusLabels() : array
    {
        return [
            BingoCard::STATUS_ACTIVE => 'Active',
            BingoCard::STATUS_INACTIVE => 'Used',
            BingoCard::STATUS_WINNER => 'Winner',
            BingoCard::STATUS_CANCELLED => 'Refunded',
        ];
    }

    /**
     * El vendedor ve SOLO sus propias ventas (seller_user_id = su user_id),
     * no el scope de dueño de sala: le mostraría las ventas de TODOS los
     * vendedores de su comercio (con nombres de jugadores y comisiones de
     * sala/plataforma). Mismo criterio que ya usa su dashboard
     * (SellerDashboardContextService). seller_user_id se escribe en
     * bingo_card_lots/bingo_cards al vender (BingoCardGenerationService) y
     * se copia a bingo_card_prizes al premiar (BingoDrawService).
     */
    public function isSellerView() : bool
    {
        return $this->activeRole() === 'seller';
    }

    /**
     * Query base del reporte de Ventas por Sala, con los mismos filtros
     * aplicados tanto en el render Inertia como en el refetch server-side.
     */
    /**
     * Recorre la consulta por bloques de 500 con desempate por id: cursor() ignora los with() (N+1 por fila) y en MySQL
     * carga el resultado completo en memoria; lazy() respeta el eager loading y mantiene la memoria plana.
     */
    public function lazyExport(\Illuminate\Database\Eloquent\Builder $query) : \Illuminate\Support\LazyCollection
    {
        return $query->orderByDesc($query->getModel()->getQualifiedKeyName())->lazy(500);
    }

    /**
     * Mapea un único BingoCard al shape de fila del reporte — usado tanto por
     * mapCardsSoldRows() (páginas ya cargadas en memoria) como por
     * cardsSoldExport() (cursor, una fila a la vez, sin paginar).
     */
    public function mapCardsSoldRow(BingoCard $card, array $cardStatusToLabel) : array
    {
        return [
            'id' => (string) $card->id,
            'card_number' => $card->serial_number,
            'room_name' => $this->roomLabel($card->room),
            'player_name' => $card->roomUser?->user?->name ?? '—',
            'sale_date' => optional($card->created_at)->format('Y-m-d H:i:s'),
            'amount' => (float) ($card->cardLot?->card_price ?? 0),
            'currency' => $card->currency?->iso_code ?? '—',
            'status' => $cardStatusToLabel[(int) $card->status] ?? (string) $card->status,
        ];
    }

    /**
     * Mapea una página de BingoCard al shape de fila del reporte.
     *
     * @param Collection<int, BingoCard> $cards
     */
    public function mapCardsSoldRows(Collection $cards) : array
    {
        $cardStatusToLabel = $this->cardStatusLabels();

        return $cards
            ->map(fn (BingoCard $card) => $this->mapCardsSoldRow($card, $cardStatusToLabel))
            ->all();
    }

    /**
     * Mapea un único BingoCard al shape de fila del reporte por sala — usado
     * tanto por mapSalesByRoomRows() como por salesReportByRoomExport() (cursor).
     */
    public function mapSalesByRoomRow(BingoCard $card, array $paymentStatusToLabel) : array
    {
        $payment = $card->cardLot?->payments?->first();

        return [
            'id' => (string) $card->id,
            'card_number' => $card->serial_number,
            'player_name' => $card->roomUser?->user?->name ?? '—',
            'card_price' => (float) ($card->cardLot?->card_price ?? 0),
            'currency' => $card->currency?->iso_code ?? '—',
            // Tasa con la que se cobró (snapshot del lote).
            'exchange_rate' => $card->cardLot?->exchange_rate !== null ? round((float) $card->cardLot->exchange_rate, 4) : null,
            'sale_date' => optional($card->created_at)->format('Y-m-d H:i:s'),
            'payment_method' => $payment?->payment_method ?? '—',
            'status' => $paymentStatusToLabel[$payment?->payment_status] ?? ($payment?->payment_status ?? 'Pending'),
        ];
    }

    /**
     * Mapea una página de BingoCard al shape de fila del reporte por sala.
     *
     * @param Collection<int, BingoCard> $cards
     */
    public function mapSalesByRoomRows(Collection $cards) : array
    {
        $paymentStatusToLabel = $this->paymentStatusLabels();

        return $cards
            ->map(fn (BingoCard $card) => $this->mapSalesByRoomRow($card, $paymentStatusToLabel))
            ->all();
    }

    /**
     * Expande una página de salas en filas por moneda (una fila por cada
     * entrada de metrics_by_currency), aplicando el filtro de moneda si
     * corresponde. No calcula totales — eso lo hace salesReportSummary()
     * sobre el dataset COMPLETO, no solo la página visible.
     *
     * @param Collection<int, BingoRoom> $rooms
     */
    public function mapSalesReportRows(Collection $rooms, ?string $currency, Collection $currenciesById) : array
    {
        $rows = [];

        foreach ($rooms as $room) {
            /** @var BingoRoom $room */
            $metricsByCurrency = (array) ($room->metrics_by_currency ?? []);

            foreach ($metricsByCurrency as $currencyId => $metrics) {
                if ($currency && (string) $currencyId !== (string) $currency) {
                    continue;
                }

                $isoCode = $currenciesById->get($currencyId)?->iso_code ?? '—';
                $totalSales = (float) ($metrics['total_sales'] ?? 0);
                $commission = (float) ($metrics['rke_commission'] ?? 0) + (float) ($metrics['room_commission'] ?? 0);
                $cardsSold = (int) ($metrics['total_cards'] ?? 0);

                $rows[] = [
                    // getRouteKey() (hash), no el id crudo: Sales.vue arma
                    // /bingo/sales-report/room/{room} con la parte previa a
                    // ':' y el binding de BingoRoom (HasHashedRouteKey) solo
                    // decodifica hashes — con el id crudo daba 404.
                    'id' => $room->getRouteKey() . ':' . $currencyId,
                    'room_name' => $this->roomLabel($room),
                    'room_type' => $room->config?->roomType?->code ?? 'PUBLIC',
                    'total_cards_sold' => $cardsSold,
                    'total_amount' => $totalSales,
                    'currency' => $isoCode,
                    'commission' => $commission,
                    'net_amount' => $totalSales - $commission,
                    'sale_date' => optional($room->created_at)->format('Y-m-d'),
                    'status' => $room->status?->code ?? '—',
                ];
            }
        }

        return $rows;
    }

    /**
     * @param Collection<int, BingoCardLot> $groups Filas agrupadas de sellerSalesRowsQuery()
     */
    public function mapSellerSalesRows(Collection $groups, Collection $currenciesById) : array
    {
        return $groups->map(function(BingoCardLot $group) use ($currenciesById) {
            $amount = (float) $group->getAttribute('total_amount');
            $commission = (float) $group->getAttribute('commission_total');
            $lastSaleAt = $group->getAttribute('last_sale_at');

            return [
                'id' => ($group->room?->getRouteKey() ?? (string) $group->room_id) . ':' . $group->currency_id,
                'room_name' => $this->roomLabel($group->room),
                'room_type' => $group->room?->config?->roomType?->code ?? 'PUBLIC',
                'total_cards_sold' => (int) $group->getAttribute('cards_sold'),
                'total_amount' => $amount,
                'currency' => $currenciesById->get($group->currency_id)?->iso_code ?? '—',
                'commission' => $commission,
                'net_amount' => $amount - $commission,
                'sale_date' => $lastSaleAt ? Carbon::parse($lastSaleAt)->format('Y-m-d') : '—',
                'status' => $group->room?->status?->code ?? '—',
            ];
        })->values()->all();
    }

    /**
     * Mapea un único BingoCardPrize al shape de fila del reporte — usado
     * tanto por mapWinnersRows() como por winnersExport() (cursor).
     */
    public function mapWinnersRow(BingoCardPrize $prize, array $prizeStatusToLabel) : array
    {
        return [
            'id' => (string) $prize->id,
            'winner_name' => $prize->creatorUser?->name ?? '—',
            'room_name' => $this->roomLabel($prize->room),
            'prize_type' => $prize->prize_type_description,
            'prize_amount' => (float) $prize->local_amount,
            'currency' => $prize->currency?->iso_code ?? '—',
            'win_date' => optional($prize->claimed_at ?? $prize->created_at)->format('Y-m-d H:i:s'),
            'status' => $prizeStatusToLabel[$prize->prize_status] ?? $prize->prize_status,
        ];
    }

    /**
     * Mapea una página de BingoCardPrize al shape de fila del reporte.
     *
     * @param Collection<int, BingoCardPrize> $prizes
     */
    public function mapWinnersRows(Collection $prizes) : array
    {
        $prizeStatusToLabel = $this->prizeStatusLabels();

        return $prizes
            ->map(fn (BingoCardPrize $prize) => $this->mapWinnersRow($prize, $prizeStatusToLabel))
            ->all();
    }

    /**
     * Scope de los roles "dueños" (commerce/subsidiary/customer), o null
     * para admin/superadmin (sin restricción). El vendedor no pasa por aquí
     * (ver isSellerView()).
     *
     * - owner:   su user_id — creator_user_id de las salas que le pertenecen.
     * - network: user_ids cuyas ventas son "suyas" en CUALQUIER sala
     *            (seller_user_id): el propio usuario + su red de vendedores,
     *            directos y de sus agencias. Misma definición que ya usan el
     *            dashboard y el Resumen Financiero (Commerce::networkUserIds(),
     *            Subsidiary::networkUserIds()).
     *
     * Antes el scope era BingoRoom::scopeAccessibleBy() — "mis salas + TODAS
     * las PUBLIC" —, lo que exponía a cualquier comercio/agencia las ventas,
     * jugadores, ganadores y comisiones de las salas públicas de OTROS
     * comercios. accessibleBy() es correcto para decidir en qué salas se
     * puede JUGAR/VENDER, no para decidir qué datos de negocio se pueden ver.
     *
     * @return array{owner: string, network: string[]}|null
     */
    public function ownerScope() : ?array
    {
        if ($this->ownerScope !== false) {
            return $this->ownerScope;
        }

        $userId = (string) Auth::id();

        return $this->ownerScope = match ($this->activeRole()) {
            'superadmin', 'admin' => null,
            'commerce' => [
                'owner' => $userId,
                'network' => Commerce::where('user_id', $userId)->first()?->networkUserIds() ?? [$userId],
            ],
            'subsidiary' => [
                'owner' => $userId,
                'network' => Subsidiary::where('user_id', $userId)->first()?->networkUserIds() ?? [$userId],
            ],
            // customer y cualquier otro rol con acceso: solo lo propio.
            default => ['owner' => $userId, 'network' => [$userId]],
        };
    }

    /**
     * Shape estándar {total, per_page, current_page, last_page, from, to} —
     * mismo formato usado por BingoRoomContextService::resolveSummaryGameRooms
     * para que el frontend comparta un único tipo Pagination.
     */
    public function paginationMeta(LengthAwarePaginator $paginator) : array
    {
        return [
            'total' => $paginator->total(),
            'per_page' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }

    /**
     * Etiquetas de estado de pago (BingoCardPayment) — compartidas entre el
     * render Inertia y el refetch paginado.
     *
     * @return array<string, string>
     */
    public function paymentStatusLabels() : array
    {
        return [
            'PENDING' => 'Pending',
            // Enum real de bingo_card_payments.payment_status.
            'APPROVED' => 'Paid',
            'REJECTED' => 'Cancelled',
            'CANCELLED' => 'Cancelled',
        ];
    }

    /**
     * Etiquetas de estado de BingoCardPrize — compartidas entre el render
     * Inertia y el refetch paginado.
     *
     * @return array<string, string>
     */
    public function prizeStatusLabels() : array
    {
        return [
            'waiting' => 'Pending',
            'processing' => 'Processing',
            'claimed' => 'Paid',
            'cancelled' => 'Cancelled',
            'suspended' => 'Suspended',
        ];
    }

    /**
     * Etiqueta legible de una sala para las columnas de reporte: no existe un
     * campo "nombre" en bingo_rooms (ver BingoPrizePayoutService, que usa el
     * mismo criterio) — se identifica por su uuid_code corto.
     */
    public function roomLabel(?BingoRoom $room) : string
    {
        if ($room === null) {
            return '—';
        }

        return 'Sala #' . strtoupper(substr((string) $room->uuid_code, 0, 8));
    }

    /**
     * Columnas de la tabla de Ventas por Sala — compartidas entre el render
     * inicial y el refetch paginado.
     */
    public function salesByRoomColumns() : array
    {
        return [
            ['key' => 'id', 'label' => 'ID', 'sortable' => true],
            ['key' => 'card_number', 'label' => 'Número de Cartón', 'sortable' => true],
            ['key' => 'player_name', 'label' => 'Jugador', 'sortable' => true],
            ['key' => 'card_price', 'label' => 'Precio Cartón', 'sortable' => true],
            ['key' => 'currency', 'label' => 'Moneda', 'sortable' => true],
            ['key' => 'exchange_rate', 'label' => 'Tasa (1 USD)', 'sortable' => true],
            ['key' => 'sale_date', 'label' => 'Fecha de Venta', 'sortable' => true],
            ['key' => 'payment_method', 'label' => 'Método de Pago', 'sortable' => true],
            ['key' => 'status', 'label' => 'Estado', 'sortable' => true],
        ];
    }

    /**
     * Totales de la sala (room_info), agregados con una query de agregación
     * SQL sobre TODOS los cartones de la sala que matchean el filtro de
     * moneda — no solo la página visible, igual criterio que
     * salesReportSummary(). primaryCurrency se resuelve por separado porque
     * es un dato de la fila más reciente, no algo agregable.
     */
    public function salesByRoomInfo(BingoRoom $room, ?string $currency) : array
    {
        if ($this->isSellerView()) {
            return $this->sellerSalesByRoomInfo($room, $currency);
        }

        // Columnas calificadas: bingo_card_lots también tiene room_id y
        // currency_id — sin prefijo MySQL rechazaba el query por ambiguo (1052).
        $totalsQuery = BingoCard::query()
            ->where('bingo_cards.room_id', $room->id)
            ->when($currency, fn ($q) => $q->where('bingo_cards.currency_id', $currency))
            ->join('bingo_card_lots', 'bingo_card_lots.id', '=', 'bingo_cards.card_lot_id');

        $totals = (clone $totalsQuery)
            ->selectRaw('COUNT(bingo_cards.id) as cards_count, COALESCE(SUM(bingo_card_lots.card_price), 0) as total_amount')
            ->first();

        $primaryCurrency = BingoCard::query()
            ->where('room_id', $room->id)
            ->when($currency, fn ($q) => $q->where('currency_id', $currency))
            ->with('currency')
            ->orderByDesc('created_at')
            ->first()
            ?->currency?->iso_code ?? '—';

        $totalAmount = (float) ($totals?->total_amount ?? 0);
        $commission = (float) ($room->room_commission ?? 0) + (float) ($room->rke_commission ?? 0);

        return [
            'id' => (string) $room->id,
            'name' => $this->roomLabel($room),
            'type' => $room->config?->roomType?->code ?? 'PUBLIC',
            'total_cards_sold' => (int) ($totals?->cards_count ?? 0),
            'total_amount' => $totalAmount,
            'currency' => $primaryCurrency,
            'commission' => $commission,
            'net_amount' => $totalAmount - $commission,
        ];
    }

    public function salesByRoomQuery(BingoRoom $room, ?string $currency) : \Illuminate\Database\Eloquent\Builder
    {
        $query = BingoCard::query()
            ->where('room_id', $room->id)
            ->with(['roomUser.user', 'currency', 'cardLot.payments'])
            ->orderByDesc('created_at');

        // Vendedor: solo sus cartones de esta sala, no los de otros vendedores.
        if ($this->isSellerView()) {
            $query->where('seller_user_id', (string) Auth::id());
        }

        if ($currency) {
            $query->where('currency_id', $currency);
        }

        return $query;
    }

    /**
     * Columnas de la tabla de Ventas — compartidas entre el render inicial y
     * el refetch paginado.
     */
    public function salesReportColumns() : array
    {
        return array_map(
            fn (string $key, string $label) => ['key' => $key, 'label' => $label, 'sortable' => true],
            array_keys($this->salesReportLabels()),
            $this->salesReportLabels(),
        );
    }

    /**
     * Etiquetas de columna del reporte de Ventas (tabla y CSV). Para el
     * vendedor, "Comisión" es SU comisión y el neto es lo que debe entregar al
     * comercio — mismo vocabulario que el formulario de generar cartones.
     *
     * @return array<string, string> key => label
     */
    public function salesReportLabels() : array
    {
        $seller = $this->isSellerView();

        return [
            'id' => 'ID',
            'room_name' => 'Sala',
            'room_type' => 'Tipo de Sala',
            'total_cards_sold' => 'Cartones Vendidos',
            'total_amount' => 'Monto Total',
            'currency' => 'Moneda',
            'commission' => $seller ? 'Mi Comisión' : 'Comisión',
            'net_amount' => $seller ? 'Total Banca' : 'Monto Neto',
            'sale_date' => $seller ? 'Última Venta' : 'Fecha',
            'status' => 'Estado',
        ];
    }

    /**
     * Query base del reporte de Ventas — se pagina sobre SALAS (no sobre las
     * filas expandidas por moneda): metrics_by_currency es un array JSON por
     * sala (ver RoomMetricsService::registerSale), así que paginar después de
     * expandir dejaría el conteo de páginas dependiendo de cuántas monedas
     * vendió cada sala, en vez de cuántas salas hay.
     */
    public function salesReportRoomsQuery(?string $dateFilter) : \Illuminate\Database\Eloquent\Builder
    {
        $query = BingoRoom::query()
            ->with(['config.roomType', 'status'])
            ->orderByDesc('created_at');

        $this->applyRoomScope($query);

        if ($dateFilter) {
            $query->whereOnDay('created_at', $dateFilter);
        }

        return $query;
    }

    /**
     * Totales reales del reporte de Ventas, agregados sobre TODAS las salas
     * que matchean los filtros (no solo la página visible) — sin esto, el
     * "Resumen de Ventas" mostraría solo un subconjunto arbitrario según qué
     * página esté abierta. Solo trae la columna metrics_by_currency (JSON
     * pequeño por fila) en vez de repetir el with() de relaciones de
     * salesReportRoomsQuery(), que sería innecesariamente pesado para un
     * simple sumatorio.
     */
    public function salesReportSummary(?string $dateFilter, ?string $currency, Collection $currenciesById) : array
    {
        $query = BingoRoom::query()->select(['id', 'metrics_by_currency']);

        $this->applyRoomScope($query);

        if ($dateFilter) {
            $query->whereOnDay('created_at', $dateFilter);
        }

        $totalsByCurrency = [];
        $totalCardsSold = 0;
        $roomsWithSales = 0;

        // chunkById evita cargar todas las salas en memoria a la vez cuando el
        // histórico crece — cada chunk solo trae id + metrics_by_currency.
        $query->orderBy('id')->chunkById(500, function(\Illuminate\Support\Collection $rooms) use (
            &$totalsByCurrency,
            &$totalCardsSold,
            &$roomsWithSales,
            $currency,
            $currenciesById
        ) {
            foreach ($rooms as $room) {
                /** @var BingoRoom $room */
                $metricsByCurrency = (array) ($room->metrics_by_currency ?? []);

                if (empty($metricsByCurrency)) {
                    continue;
                }

                $roomHasMatchingSale = false;

                foreach ($metricsByCurrency as $currencyId => $metrics) {
                    if ($currency && (string) $currencyId !== (string) $currency) {
                        continue;
                    }

                    $isoCode = $currenciesById->get($currencyId)?->iso_code ?? '—';
                    $totalSales = (float) ($metrics['total_sales'] ?? 0);
                    $commission = (float) ($metrics['rke_commission'] ?? 0) + (float) ($metrics['room_commission'] ?? 0);

                    $totalsByCurrency[$isoCode] ??= ['amount' => 0.0, 'commission' => 0.0];
                    $totalsByCurrency[$isoCode]['amount'] += $totalSales;
                    $totalsByCurrency[$isoCode]['commission'] += $commission;
                    $totalCardsSold += (int) ($metrics['total_cards'] ?? 0);
                    $roomHasMatchingSale = true;
                }

                if ($roomHasMatchingSale) {
                    $roomsWithSales++;
                }
            }
        });

        return [
            'total_rooms' => $roomsWithSales,
            'total_cards_sold' => $totalCardsSold,
            'by_currency' => $totalsByCurrency,
            'total_commission' => array_sum(array_column($totalsByCurrency, 'commission')),
        ];
    }

    /**
     * room_info en vista vendedor: totales de SUS lotes en la sala (sin
     * REFUNDED) y SU comisión — no room_commission/rke_commission de la sala,
     * que son datos del comercio/plataforma. net_amount = lo que debe entregar
     * al comercio (mismo "Total Banca" que el reporte de Ventas).
     */
    public function sellerSalesByRoomInfo(BingoRoom $room, ?string $currency) : array
    {
        $lots = $this->sellerSalesQuery(null, $currency)->where('room_id', $room->id);

        $totals = (clone $lots)
            ->toBase()
            ->selectRaw('COALESCE(SUM(card_count), 0) as cards_sold, COALESCE(SUM(sale_amount), 0) as total_amount, COALESCE(SUM(commission_amount), 0) as commission_total')
            ->first();

        $primaryCurrency = (clone $lots)->with('currency:id,iso_code')->latest('created_at')->first()?->currency?->iso_code ?? '—';

        $totalAmount = (float) ($totals?->total_amount ?? 0);
        $commission = (float) ($totals?->commission_total ?? 0);

        return [
            'id' => (string) $room->id,
            'name' => $this->roomLabel($room),
            'type' => $room->config?->roomType?->code ?? 'PUBLIC',
            'total_cards_sold' => (int) ($totals?->cards_sold ?? 0),
            'total_amount' => $totalAmount,
            'currency' => $primaryCurrency,
            'commission' => $commission,
            'net_amount' => $totalAmount - $commission,
        ];
    }

    /**
     * Lotes de venta propios del vendedor (base del reporte de Ventas en
     * vista vendedor). Excluye lotes REFUNDED — venta revertida, mismo
     * criterio que CheckExpiredBingoRoomsService. El filtro de fecha es por
     * fecha de VENTA (created_at del lote), no de creación de la sala.
     */
    public function sellerSalesQuery(?string $dateFilter, ?string $currency) : Builder
    {
        return BingoCardLot::query()
            ->where('seller_user_id', (string) Auth::id())
            ->where('status', '!=', 'REFUNDED')
            ->when($dateFilter, fn ($q) => $q->whereOnDay('created_at', $dateFilter))
            ->when($currency, fn ($q) => $q->where('currency_id', $currency));
    }

    /**
     * Una fila por sala+moneda (mismo shape que mapSalesReportRows()), con
     * los totales de las ventas del vendedor — su comisión real
     * (commission_amount del lote), no las comisiones de sala/plataforma.
     */
    public function sellerSalesRowsQuery(?string $dateFilter, ?string $currency) : Builder
    {
        return $this->sellerSalesQuery($dateFilter, $currency)
            ->select(['room_id', 'currency_id'])
            ->selectRaw('SUM(card_count) as cards_sold, SUM(sale_amount) as total_amount, SUM(commission_amount) as commission_total, MAX(created_at) as last_sale_at')
            ->groupBy('room_id', 'currency_id')
            ->with([
                'room:id,uuid_code,status_id',
                'room.status:id,code',
                'room.config:id,room_id,room_type_id',
                'room.config.roomType:id,code',
            ])
            ->orderByDesc('last_sale_at');
    }

    /**
     * Resumen del reporte de Ventas en vista vendedor — mismo shape que
     * salesReportSummary(), agregado en SQL sobre TODAS sus ventas que
     * matchean los filtros (no solo la página visible).
     */
    public function sellerSalesSummary(?string $dateFilter, ?string $currency, Collection $currenciesById) : array
    {
        $byCurrency = $this->sellerSalesQuery($dateFilter, $currency)
            ->toBase()
            ->selectRaw('currency_id, SUM(card_count) as cards_sold, SUM(sale_amount) as total_amount, SUM(commission_amount) as commission_total')
            ->groupBy('currency_id')
            ->get();

        $totalsByCurrency = [];
        $totalCardsSold = 0;

        foreach ($byCurrency as $row) {
            $isoCode = $currenciesById->get($row->currency_id)?->iso_code ?? '—';
            $totalsByCurrency[$isoCode] ??= ['amount' => 0.0, 'commission' => 0.0];
            $totalsByCurrency[$isoCode]['amount'] += (float) $row->total_amount;
            $totalsByCurrency[$isoCode]['commission'] += (float) $row->commission_total;
            $totalCardsSold += (int) $row->cards_sold;
        }

        return [
            'total_rooms' => (int) $this->sellerSalesQuery($dateFilter, $currency)->distinct()->count('room_id'),
            'total_cards_sold' => $totalCardsSold,
            'by_currency' => $totalsByCurrency,
            'total_commission' => array_sum(array_column($totalsByCurrency, 'commission')),
        ];
    }

    /**
     * Columnas de la tabla de Ganadores — compartidas entre el render inicial
     * y el refetch paginado.
     */
    public function winnersColumns() : array
    {
        return [
            ['key' => 'id', 'label' => 'ID', 'sortable' => true],
            ['key' => 'winner_name', 'label' => 'Ganador', 'sortable' => true],
            ['key' => 'room_name', 'label' => 'Sala', 'sortable' => true],
            ['key' => 'prize_type', 'label' => 'Tipo de Premio', 'sortable' => true],
            ['key' => 'prize_amount', 'label' => 'Monto del Premio', 'sortable' => true],
            ['key' => 'currency', 'label' => 'Moneda', 'sortable' => true],
            ['key' => 'win_date', 'label' => 'Fecha de Ganancia', 'sortable' => true],
            ['key' => 'status', 'label' => 'Estado', 'sortable' => true],
        ];
    }

    /**
     * Query base del reporte de Ganadores, con los mismos filtros aplicados
     * tanto en el render Inertia como en el refetch server-side.
     */
    public function winnersQuery(?string $type, ?string $currency, ?string $dateFilter) : \Illuminate\Database\Eloquent\Builder
    {
        $query = BingoCardPrize::query()
            ->with(['room', 'creatorUser', 'currency'])
            ->orderByDesc('created_at');

        $this->applySaleScope($query);

        if ($type) {
            $query->where('prize_type', $type);
        }

        if ($currency) {
            $query->where('currency_id', $currency);
        }

        if ($dateFilter) {
            $query->whereOnDay('created_at', $dateFilter);
        }

        return $query;
    }
}
