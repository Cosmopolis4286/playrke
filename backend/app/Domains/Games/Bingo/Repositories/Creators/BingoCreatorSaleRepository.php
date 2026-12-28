<?php

namespace App\Domains\Games\Bingo\Repositories\Creators;

use App\Domains\Games\Bingo\Models\Creator\BingoCreatorSale;
use App\Domains\Games\Bingo\Models\Room\BingoRoomConfig;
use App\Domains\Games\Bingo\Repositories\Creators\Contracts\BingoCreatorSaleRepositoryContract;
use App\Repositories\BaseRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Repositorio para gestionar ventas de creadores de salas de bingo
 *
 * Implementa todas las operaciones de consulta y manipulación de datos
 * para las ventas y comisiones de creadores de salas de bingo.
 *
 * @author Sistema PlayRKE
 *
 * @version 1.0
 */
class BingoCreatorSaleRepository extends BaseRepository implements BingoCreatorSaleRepositoryContract
{
    /**
     * Constructor del repositorio
     */
    public function __construct(BingoCreatorSale $model)
    {
        $this->model = $model;
    }

    /**
     * Verificar si existe una venta para sala, creador y moneda específicos
     */
    public function existsByRoomCreatorAndCurrency(string $roomId, string $creatorUserId, ?string $currency = null) : bool
    {
        $query = $this->model->where('room_id', $roomId)
            ->where('creator_user_id', $creatorUserId);

        if ($currency) {
            $query->where('currency_id', $currency);
        }

        return $query->exists();
    }

    /**
     * Obtener venta por sala, creador y moneda
     */
    public function findByRoomCreatorAndCurrency(string $roomId, string $creatorUserId, string $currency) : ?BingoCreatorSale
    {
        return $this->model->where('room_id', $roomId)
            ->where('creator_user_id', $creatorUserId)
            ->where('currency_id', $currency)
            ->first();
    }

    /**
     * Obtener promedio de comisiones por tipo
     *
     * @return array{
     *     avg_rke_commission: float,
     *     avg_room_commission: float,
     *     avg_seller_commission: float
     * }
     */
    public function getAverageCommissions() : array
    {
        $averages = $this->model->selectRaw('
                AVG(rke_commission) as avg_rke_commission,
                AVG(room_commission) as avg_room_commission,
                AVG(seller_commission) as avg_seller_commission
            ')
            ->first();

        return [
            'avg_rke_commission' => (float) ($averages->avg_rke_commission ?? 0),
            'avg_room_commission' => (float) ($averages->avg_room_commission ?? 0),
            'avg_seller_commission' => (float) ($averages->avg_seller_commission ?? 0),
        ];
    }

    /**
     * Obtener todas las ventas por creador
     *
     * @return Collection<int, BingoCreatorSale>
     */
    public function getByCreatorUser(string $creatorUserId) : Collection
    {
        return $this->model->where('creator_user_id', $creatorUserId)->get();
    }

    /**
     * Obtener todas las ventas por moneda
     *
     * @return Collection<int, BingoCreatorSale>
     */
    public function getByCurrency(string $currency) : Collection
    {
        return $this->model->where('currency_id', $currency)->get();
    }

    /**
     * Obtener ventas por rango de fechas
     *
     * @return Collection<int, BingoCreatorSale>
     */
    public function getByDateRange(string $startDate, string $endDate) : Collection
    {
        return $this->model->whereBetween('created_at', [$startDate, $endDate])->get();
    }

    /**
     * Obtener todas las ventas por sala
     *
     * @return Collection<int, BingoCreatorSale>
     */
    public function getByRoom(string $roomId) : Collection
    {
        return $this->model->where('room_id', $roomId)->get();
    }

    /**
     * Obtener ventas por rango de montos
     *
     * @return Collection<int, BingoCreatorSale>
     */
    public function getBySaleAmountRange(float $minAmount, float $maxAmount) : Collection
    {
        return $this->model->whereBetween('sale_amount', [$minAmount, $maxAmount])->get();
    }

    /**
     * Obtener resumen diario de ventas
     *
     * @return array{
     *     total_sales: float,
     *     total_transactions: int,
     *     total_commission: float,
     *     total_prize_pool: float
     * }
     */
    public function getDailySummary(string $date) : array
    {
        $summary = $this->model->whereOnDay('created_at', $date)
            ->selectRaw('
                SUM(sale_amount) as total_sales,
                COUNT(*) as total_transactions,
                SUM(rke_commission + room_commission + seller_commission) as total_commission,
                SUM(prize_pool_amount) as total_prize_pool
            ')
            ->first();

        return [
            'total_sales' => (float) ($summary->total_sales ?? 0),
            'total_transactions' => (int) ($summary->total_transactions ?? 0),
            'total_commission' => (float) ($summary->total_commission ?? 0),
            'total_prize_pool' => (float) ($summary->total_prize_pool ?? 0),
        ];
    }

    /**
     * Obtener resumen mensual de ventas
     *
     * @return array{
     *     total_sales: float,
     *     total_transactions: int,
     *     total_commission: float,
     *     total_prize_pool: float,
     *     daily_breakdown: array
     * }
     */
    public function getMonthlySummary(int $year, int $month) : array
    {
        $monthlySummary = $this->model->whereInMonth('created_at', $year, $month)
            ->selectRaw('
                SUM(sale_amount) as total_sales,
                COUNT(*) as total_transactions,
                SUM(rke_commission + room_commission + seller_commission) as total_commission,
                SUM(prize_pool_amount) as total_prize_pool
            ')
            ->first();

        $dailyBreakdown = $this->model->whereInMonth('created_at', $year, $month)
            ->selectRaw('
                DATE(created_at) as date,
                SUM(sale_amount) as daily_sales,
                COUNT(*) as daily_transactions
            ')
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->toArray();

        return [
            'total_sales' => (float) ($monthlySummary->total_sales ?? 0),
            'total_transactions' => (int) ($monthlySummary->total_transactions ?? 0),
            'total_commission' => (float) ($monthlySummary->total_commission ?? 0),
            'total_prize_pool' => (float) ($monthlySummary->total_prize_pool ?? 0),
            'daily_breakdown' => $dailyBreakdown,
        ];
    }

    /**
     * Obtener total del premio acumulado por sala y moneda
     */
    public function getPrizePoolAmountByRoomAndCurrency(string $roomId, string $currency) : float
    {
        return (float) $this->model->where('room_id', $roomId)
            ->where('currency_id', $currency)
            ->sum('prize_pool_amount');
    }

    /**
     * Obtener ventas agrupadas por moneda
     */
    public function getSalesGroupedByCurrency() : Collection
    {
        return $this->model->selectRaw('
                currency_id,
                SUM(sale_amount) as total_sales,
                COUNT(*) as transaction_count,
                AVG(sale_amount) as avg_sale_amount
            ')
            ->groupBy('currency_id')
            ->orderByDesc('total_sales')
            ->get();
    }

    /**
     * Obtener estadísticas de ventas por creador
     *
     * @return array{
     *     total_sales: float,
     *     total_rke_commission: float,
     *     total_room_commission: float,
     *     total_seller_commission: float,
     *     total_prize_pool: float,
     *     room_count: int,
     *     by_currency: array
     * }
     */
    public function getSalesStatsByCreator(string $creatorUserId) : array
    {
        $totalSales = $this->getTotalSalesByCreator($creatorUserId);
        $totalRkeCommission = $this->getTotalRkeCommissionByCreator($creatorUserId);
        $totalRoomCommission = $this->getTotalRoomCommissionByCreator($creatorUserId);
        $totalSellerCommission = $this->getTotalSellerCommissionByCreator($creatorUserId);
        $totalPrizePool = (float) $this->model->where('creator_user_id', $creatorUserId)->sum('prize_pool_amount');
        $roomCount = $this->model->where('creator_user_id', $creatorUserId)->distinct('room_id')->count('room_id');

        $byCurrency = $this->model->where('creator_user_id', $creatorUserId)
            ->selectRaw('currency_id, SUM(sale_amount) as total_sales, SUM(prize_pool_amount) as total_prize_pool')
            ->groupBy('currency_id')
            ->get()
            ->keyBy('currency_id')
            ->toArray();

        return [
            'total_sales' => $totalSales,
            'total_rke_commission' => $totalRkeCommission,
            'total_room_commission' => $totalRoomCommission,
            'total_seller_commission' => $totalSellerCommission,
            'total_prize_pool' => $totalPrizePool,
            'room_count' => $roomCount,
            'by_currency' => $byCurrency,
        ];
    }

    /**
     * Obtener estadísticas de ventas por sala
     *
     * @return array{
     *     total_sales: float,
     *     total_rke_commission: float,
     *     total_room_commission: float,
     *     total_seller_commission: float,
     *     total_prize_pool: float,
     *     by_currency: array
     * }
     */
    public function getSalesStatsByRoom(string $roomId) : array
    {
        $totalSales = $this->getTotalSalesByRoom($roomId);
        $totalRkeCommission = $this->getTotalRkeCommissionByRoom($roomId);
        $totalRoomCommission = $this->getTotalRoomCommissionByRoom($roomId);
        $totalSellerCommission = $this->getTotalSellerCommissionByRoom($roomId);
        $totalPrizePool = (float) $this->model->where('room_id', $roomId)->sum('prize_pool_amount');

        $byCurrency = $this->model->where('room_id', $roomId)
            ->selectRaw('currency_id, SUM(sale_amount) as total_sales, SUM(prize_pool_amount) as total_prize_pool')
            ->groupBy('currency_id')
            ->get()
            ->keyBy('currency_id')
            ->toArray();

        return [
            'total_sales' => $totalSales,
            'total_rke_commission' => $totalRkeCommission,
            'total_room_commission' => $totalRoomCommission,
            'total_seller_commission' => $totalSellerCommission,
            'total_prize_pool' => $totalPrizePool,
            'by_currency' => $byCurrency,
        ];
    }

    /**
     * Obtener creadores con mayores ventas
     */
    public function getTopCreatorsBySales(int $limit = 10) : Collection
    {
        return $this->model->selectRaw('creator_user_id, SUM(sale_amount) as total_sales')
            ->groupBy('creator_user_id')
            ->orderByDesc('total_sales')
            ->limit($limit)
            ->get();
    }

    /**
     * Obtener salas con mayores ventas
     */
    public function getTopRoomsBySales(int $limit = 10) : Collection
    {
        return $this->model->selectRaw('room_id, SUM(sale_amount) as total_sales')
            ->groupBy('room_id')
            ->orderByDesc('total_sales')
            ->limit($limit)
            ->get();
    }

    /**
     * Obtener ventas con mayor volumen
     *
     * @return Collection<int, BingoCreatorSale>
     */
    public function getTopSalesByVolume(int $limit = 10) : Collection
    {
        return $this->model->orderByDesc('sale_amount')->limit($limit)->get();
    }

    /**
     * Obtener total de comisiones RKE por creador
     */
    public function getTotalRkeCommissionByCreator(string $creatorUserId) : float
    {
        return (float) $this->model->where('creator_user_id', $creatorUserId)->sum('rke_commission');
    }

    /**
     * Obtener total de comisiones RKE por sala
     */
    public function getTotalRkeCommissionByRoom(string $roomId) : float
    {
        return (float) $this->model->where('room_id', $roomId)->sum('rke_commission');
    }

    /**
     * Obtener total de comisiones de sala por creador
     */
    public function getTotalRoomCommissionByCreator(string $creatorUserId) : float
    {
        return (float) $this->model->where('creator_user_id', $creatorUserId)->sum('room_commission');
    }

    /**
     * Obtener total de comisiones de sala por sala
     */
    public function getTotalRoomCommissionByRoom(string $roomId) : float
    {
        return (float) $this->model->where('room_id', $roomId)->sum('room_commission');
    }

    /**
     * Obtener total de ventas por creador
     */
    public function getTotalSalesByCreator(string $creatorUserId) : float
    {
        return (float) $this->model->where('creator_user_id', $creatorUserId)->sum('sale_amount');
    }

    /**
     * Obtener total de ventas por sala
     */
    public function getTotalSalesByRoom(string $roomId) : float
    {
        return (float) $this->model->where('room_id', $roomId)->sum('sale_amount');
    }

    /**
     * Obtener total de comisiones de vendedor por creador
     */
    public function getTotalSellerCommissionByCreator(string $creatorUserId) : float
    {
        return (float) $this->model->where('creator_user_id', $creatorUserId)->sum('seller_commission');
    }

    /**
     * Obtener total de comisiones de vendedor por sala
     */
    public function getTotalSellerCommissionByRoom(string $roomId) : float
    {
        return (float) $this->model->where('room_id', $roomId)->sum('seller_commission');
    }

    /**
     * Incrementar monto de venta existente
     */
    public function incrementSaleAmounts(string $saleId, float $amount, float $rkeCommission, float $roomCommission, float $sellerCommission, float $prizePoolAmount) : bool
    {
        return $this->model->where('id', $saleId)->update([
            'sale_amount' => DB::raw("sale_amount + {$amount}"),
            'rke_commission' => DB::raw("rke_commission + {$rkeCommission}"),
            'room_commission' => DB::raw("room_commission + {$roomCommission}"),
            'seller_commission' => DB::raw("seller_commission + {$sellerCommission}"),
            'prize_pool_amount' => DB::raw("prize_pool_amount + {$prizePoolAmount}"),
        ]) > 0;
    }

    /**
     * Buscar ventas por término de búsqueda
     *
     * @return Collection<int, BingoCreatorSale>
     */
    public function searchSales(string $searchTerm) : Collection
    {
        return $this->model->where(function($query) use ($searchTerm) {
            $query->where('room_id', 'like', \App\Support\Search\SearchTerm::contains((string) $searchTerm))
                ->orWhere('creator_user_id', 'like', \App\Support\Search\SearchTerm::contains((string) $searchTerm))
                ->orWhere('currency_id', 'like', \App\Support\Search\SearchTerm::contains((string) $searchTerm));
        })->get();
    }

    /**
     * Crear o actualizar una venta
     */
    public function updateOrCreateSale(string $roomId, string $creatorUserId, string $currency, float $amount, ?float $sellerCommission = null) : BingoCreatorSale
    {
        // Obtener configuración de la sala
        $roomConfig = BingoRoomConfig::where('room_id', $roomId)->first(['rke_commission', 'room_commission']);

        $rkeCommission = round($amount * (($roomConfig->rke_commission ?? 0) / 100), 3);
        $roomCommission = round($amount * (($roomConfig->room_commission ?? 0) / 100), 3);
        $sellerCommission = round($sellerCommission ?? 0, 3);
        $prizePool = round($amount - $rkeCommission - $roomCommission - $sellerCommission, 3);

        $sale = $this->model->firstOrCreate(
            [
                'room_id' => $roomId,
                'creator_user_id' => $creatorUserId,
                'currency_id' => $currency,
            ],
            [
                'sale_amount' => $amount,
                'rke_commission' => $rkeCommission,
                'room_commission' => $roomCommission,
                'seller_commission' => $sellerCommission,
                'prize_pool_amount' => $prizePool,
            ],
        );

        if (! $sale->wasRecentlyCreated && $amount > 0) {
            // Una sola sentencia atómica en vez de cinco UPDATE seguidos.
            $this->model->newQuery()->whereKey($sale->getKey())->incrementEach([
                'sale_amount' => $amount,
                'rke_commission' => $rkeCommission,
                'room_commission' => $roomCommission,
                'seller_commission' => $sellerCommission,
                'prize_pool_amount' => $prizePool,
            ]);
            $sale->refresh();
        }

        return $sale;
    }

    /**
     * Verificar integridad de datos de venta
     */
    public function validateSaleIntegrity(string $saleId) : bool
    {
        $sale = $this->find($saleId);

        if (! $sale) {
            return false;
        }

        // venta = RKE + creador + vendedor + jackpot + premios
        $calculatedTotal = $sale->rke_commission + $sale->room_commission + $sale->seller_commission
            + ($sale->jackpot_contribution ?? 0) + $sale->prize_pool_amount;
        $tolerance = 0.01; // Tolerancia para errores de redondeo

        return abs($sale->sale_amount - $calculatedTotal) <= $tolerance;
    }
}
