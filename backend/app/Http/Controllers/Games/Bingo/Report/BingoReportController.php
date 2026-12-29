<?php

namespace App\Http\Controllers\Games\Bingo\Report;

use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Traits\StreamsCsvExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controlador de administración del juego de Bingo.
 *
 * Responsabilidades:
 * - Orquestar requests HTTP
 * - Delegar lógica de negocio al servicio
 * - Unificar respuestas JSON
 *
 * NO contiene lógica de dominio ni mensajes de error.
 */
final class BingoReportController extends Controller
{
    use StreamsCsvExport;

    public function __construct(
        private readonly \App\Services\Security\UserContextService $userContext,
        private readonly \App\Domains\Games\Bingo\Services\Report\BingoReportQueryService $reports,
    ) {
        $this->authorizeResource(BingoRoom::class, 'room');
    }

    /**
     * Display the cards sold report page.
     */
    public function cardsSold(?string $currency = null, ?string $dateFilter = null) : Response
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        // Antes traía hasta 500 filas resueltas en un solo request (truncando
        // silenciosamente ventas por encima de ese límite) — ahora solo la
        // primera página, igual que el refetch de cardsSoldData().
        $paginator = $this->reports->cardsSoldQuery($currency, $dateFilter)->paginate(15);

        $cardsData = [
            'columns' => $this->reports->cardsSoldColumns(),
            'rows' => $this->reports->mapCardsSoldRows($paginator->getCollection()),
        ];

        $currencies = Currency::query()->orderBy('iso_code')->get(['id', 'iso_code']);

        return Inertia::render('Games/Bingo/Report/CardsSold', [
            'title' => 'Reporte de Cartones Vendidos',
            'cards' => $cardsData,
            'cards_pagination' => $this->reports->paginationMeta($paginator),
            'currencies' => $currencies,
            'selectedCurrency' => $currency,
            'dateFilter' => $dateFilter,
        ]);
    }

    /**
     * Refetch paginado/filtrado del reporte de Cartones Vendidos, usado por
     * la tabla en modo server-side tras la carga inicial de la página —
     * mismo patrón que BingoRoomController::summaryData().
     */
    public function cardsSoldData(Request $request) : JsonResponse
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        $currency = $request->query('currency');
        $dateFilter = $request->query('dateFilter');
        $perPage = (int) $request->query('per_page', 15);
        $page = (int) $request->query('page', 1);

        $paginator = $this->reports->cardsSoldQuery($currency, $dateFilter)->paginate($perPage, ['*'], 'page', $page);

        return $this->handleServiceJson(fn () => [
            'cards' => [
                'columns' => $this->reports->cardsSoldColumns(),
                'rows' => $this->reports->mapCardsSoldRows($paginator->getCollection()),
            ],
            'pagination' => $this->reports->paginationMeta($paginator),
        ]);
    }

    /**
     * Exporta el reporte completo de Cartones Vendidos a CSV, con los mismos
     * filtros que la vista — usa cursor() para no materializar en memoria el
     * dataset completo (a diferencia de cardsSold()/cardsSoldData(), que solo
     * traen una página).
     */
    public function cardsSoldExport(Request $request) : StreamedResponse
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        $currency = $request->query('currency');
        $dateFilter = $request->query('dateFilter');
        $cardStatusToLabel = $this->reports->cardStatusLabels();

        return $this->streamCsvExport(
            'bingo-cartones-vendidos',
            ['ID', 'Número de Cartón', 'Sala', 'Jugador', 'Fecha de Venta', 'Monto', 'Moneda', 'Estado'],
            $this->reports->lazyExport($this->reports->cardsSoldQuery($currency, $dateFilter)),
            fn ($card) => $this->reports->mapCardsSoldRow($card, $cardStatusToLabel),
        );
    }

    /**
     * Display the sales report page.
     */
    public function salesReport(?string $currency = null, ?string $dateFilter = null) : Response
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        $currenciesById = Currency::query()->orderBy('iso_code')->get(['id', 'iso_code'])->keyBy('id');

        // Se pagina sobre salas (15 por página); metrics_by_currency de cada
        // sala se expande después, solo para las salas de esta página. En
        // vista vendedor, sobre sus propias ventas agrupadas por sala+moneda.
        $report = $this->reports->buildSalesReport($currency, $dateFilter, $currenciesById, 15, 1);
        $paginator = $report['paginator'];

        $salesData = [
            'columns' => $this->reports->salesReportColumns(),
            'rows' => $report['rows'],
            'summary' => $report['summary'],
        ];

        $roomTypes = \App\Models\Games\Common\Room\RoomType::query()
            ->get(['code', 'label'])
            ->map(fn ($rt) => ['value' => $rt->code, 'label' => $rt->label])
            ->all();

        return Inertia::render('Games/Bingo/Report/Sales', [
            'title' => 'Reporte de Ventas',
            'sales' => $salesData,
            'sales_pagination' => $this->reports->paginationMeta($paginator),
            'currencies' => $currenciesById->values(),
            'roomTypes' => $roomTypes,
            'selectedCurrency' => $currency,
            'dateFilter' => $dateFilter,
            'sellerView' => $this->reports->isSellerView(),
        ]);
    }

    /**
     * Display the sales report for a specific room.
     */
    public function salesReportByRoom(BingoRoom $room, ?string $currency = null) : Response
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        $room->load(['config.roomType']);
        $this->reports->assertRoomInScope($room);

        $paginator = $this->reports->salesByRoomQuery($room, $currency)->paginate(15);

        $roomSalesData = [
            'columns' => $this->reports->salesByRoomColumns(),
            'rows' => $this->reports->mapSalesByRoomRows($paginator->getCollection()),
            'room_info' => $this->reports->salesByRoomInfo($room, $currency),
        ];

        $currencies = Currency::query()->orderBy('iso_code')->get(['id', 'iso_code']);

        $paymentMethods = BingoCardPayment::query()
            ->whereNotNull('payment_method')
            ->distinct()
            ->orderBy('payment_method')
            ->pluck('payment_method')
            ->map(fn (string $method) => ['value' => $method, 'label' => $method])
            ->all();

        return Inertia::render('Games/Bingo/Report/SalesByRoom', [
            'title' => "Reporte de Ventas - {$roomSalesData['room_info']['name']}",
            'roomSales' => $roomSalesData,
            'room_sales_pagination' => $this->reports->paginationMeta($paginator),
            'currencies' => $currencies,
            'paymentMethods' => $paymentMethods,
            'selectedCurrency' => $currency,
            // Hash (getRouteKey), no id crudo: SalesByRoom.vue lo usa para
            // sales-report-room-data/{room} y sales-report-room-export/{room},
            // cuyo binding (HasHashedRouteKey) solo decodifica hashes.
            'roomId' => $room->getRouteKey(),
            'sellerView' => $this->reports->isSellerView(),
        ]);
    }

    /**
     * Refetch paginado/filtrado del reporte de Ventas por Sala, usado por la
     * tabla en modo server-side tras la carga inicial de la página.
     */
    public function salesReportByRoomData(BingoRoom $room, Request $request) : JsonResponse
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        $currency = $request->query('currency');
        $perPage = (int) $request->query('per_page', 15);
        $page = (int) $request->query('page', 1);

        $room->load(['config.roomType']);
        $this->reports->assertRoomInScope($room);

        $paginator = $this->reports->salesByRoomQuery($room, $currency)->paginate($perPage, ['*'], 'page', $page);

        return $this->handleServiceJson(fn () => [
            'roomSales' => [
                'columns' => $this->reports->salesByRoomColumns(),
                'rows' => $this->reports->mapSalesByRoomRows($paginator->getCollection()),
                'room_info' => $this->reports->salesByRoomInfo($room, $currency),
            ],
            'pagination' => $this->reports->paginationMeta($paginator),
        ]);
    }

    /**
     * Exporta el reporte completo de Ventas de una sala a CSV, con los mismos
     * filtros que la vista — usa cursor() para no materializar el dataset
     * completo (a diferencia de salesReportByRoom()/salesReportByRoomData(),
     * que solo traen una página).
     */
    public function salesReportByRoomExport(BingoRoom $room, Request $request) : StreamedResponse
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        $room->load(['config.roomType']);
        $this->reports->assertRoomInScope($room);

        $currency = $request->query('currency');
        $paymentStatusToLabel = $this->reports->paymentStatusLabels();

        return $this->streamCsvExport(
            'bingo-ventas-sala-' . $room->uuid_code,
            ['ID', 'Número de Cartón', 'Jugador', 'Precio Cartón', 'Moneda', 'Tasa (1 USD)', 'Fecha de Venta', 'Método de Pago', 'Estado'],
            $this->reports->lazyExport($this->reports->salesByRoomQuery($room, $currency)),
            fn ($card) => $this->reports->mapSalesByRoomRow($card, $paymentStatusToLabel),
        );
    }

    /**
     * Refetch paginado/filtrado del reporte de Ventas, usado por la tabla en
     * modo server-side tras la carga inicial de la página. El summary se
     * recalcula sobre el dataset completo en cada refetch (misma lógica que
     * el render Inertia) para reflejar siempre los filtros activos, no solo
     * la página visible.
     */
    public function salesReportData(Request $request) : JsonResponse
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        $currency = $request->query('currency');
        $dateFilter = $request->query('dateFilter');
        $perPage = (int) $request->query('per_page', 15);
        $page = (int) $request->query('page', 1);

        $currenciesById = Currency::query()->orderBy('iso_code')->get(['id', 'iso_code'])->keyBy('id');

        $report = $this->reports->buildSalesReport($currency, $dateFilter, $currenciesById, $perPage, $page);

        return $this->handleServiceJson(fn () => [
            'sales' => [
                'columns' => $this->reports->salesReportColumns(),
                'rows' => $report['rows'],
                'summary' => $report['summary'],
            ],
            'pagination' => $this->reports->paginationMeta($report['paginator']),
        ]);
    }

    /**
     * Exporta el reporte completo de Ventas a CSV, con los mismos filtros que
     * la vista — una fila por sala+moneda, igual que mapSalesReportRows(),
     * pero recorriendo TODAS las salas vía cursor() en vez de una página.
     */
    public function salesReportExport(Request $request) : StreamedResponse
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        $currency = $request->query('currency');
        $dateFilter = $request->query('dateFilter');
        $currenciesById = Currency::query()->orderBy('iso_code')->get(['id', 'iso_code'])->keyBy('id');

        $rows = (function() use ($dateFilter, $currency, $currenciesById) {
            if ($this->reports->isSellerView()) {
                // get() y no cursor(): cursor() ignora los with() (N+1 por
                // fila), y el dataset agrupado de un solo vendedor es chico
                // (una fila por sala+moneda donde vendió).
                yield from $this->reports->mapSellerSalesRows(
                    $this->reports->sellerSalesRowsQuery($dateFilter, $currency)->get(),
                    $currenciesById,
                );

                return;
            }

            foreach ($this->reports->lazyExport($this->reports->salesReportRoomsQuery($dateFilter)) as $room) {
                foreach ($this->reports->mapSalesReportRows(collect([$room]), $currency, $currenciesById) as $row) {
                    yield $row;
                }
            }
        })();

        return $this->streamCsvExport(
            'bingo-ventas',
            array_values($this->reports->salesReportLabels()),
            $rows,
            fn (array $row) => $row,
        );
    }

    /**
     * Display the winners report page.
     */
    public function winners(?string $type = null, ?string $dateFilter = null, ?string $currency = null) : Response
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        // Igual que cardsSold(): primera página en vez de limit(500), que
        // truncaba silenciosamente ganadores por encima del límite.
        $paginator = $this->reports->winnersQuery($type, $currency, $dateFilter)->paginate(15);

        $winnersData = [
            'columns' => $this->reports->winnersColumns(),
            'rows' => $this->reports->mapWinnersRows($paginator->getCollection()),
        ];

        $currencies = Currency::query()->orderBy('iso_code')->get(['id', 'iso_code']);

        $prizeTypes = collect(BingoCardPrize::PRIZE_TYPES)
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
            ->values()
            ->all();

        return Inertia::render('Games/Bingo/Report/Winners', [
            'title' => 'Reporte de Ganadores',
            'winners' => $winnersData,
            'winners_pagination' => $this->reports->paginationMeta($paginator),
            'currencies' => $currencies,
            'prizeTypes' => $prizeTypes,
            'selectedType' => $type,
            'dateFilter' => $dateFilter,
            'selectedCurrency' => $currency,
        ]);
    }

    /**
     * Refetch paginado/filtrado del reporte de Ganadores, usado por la tabla
     * en modo server-side tras la carga inicial de la página.
     */
    public function winnersData(Request $request) : JsonResponse
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        $type = $request->query('type');
        $currency = $request->query('currency');
        $dateFilter = $request->query('dateFilter');
        $perPage = (int) $request->query('per_page', 15);
        $page = (int) $request->query('page', 1);

        $paginator = $this->reports->winnersQuery($type, $currency, $dateFilter)->paginate($perPage, ['*'], 'page', $page);

        return $this->handleServiceJson(fn () => [
            'winners' => [
                'columns' => $this->reports->winnersColumns(),
                'rows' => $this->reports->mapWinnersRows($paginator->getCollection()),
            ],
            'pagination' => $this->reports->paginationMeta($paginator),
        ]);
    }

    /**
     * Exporta el reporte completo de Ganadores a CSV, con los mismos filtros
     * que la vista — usa cursor() para no materializar el dataset completo.
     */
    public function winnersExport(Request $request) : StreamedResponse
    {
        abort_if($this->userContext->userHasRole('player'), 403);

        $type = $request->query('type');
        $currency = $request->query('currency');
        $dateFilter = $request->query('dateFilter');
        $prizeStatusToLabel = $this->reports->prizeStatusLabels();

        return $this->streamCsvExport(
            'bingo-ganadores',
            ['ID', 'Ganador', 'Sala', 'Tipo de Premio', 'Monto del Premio', 'Moneda', 'Fecha de Ganancia', 'Estado'],
            $this->reports->lazyExport($this->reports->winnersQuery($type, $currency, $dateFilter)),
            fn ($prize) => $this->reports->mapWinnersRow($prize, $prizeStatusToLabel),
        );
    }
}
