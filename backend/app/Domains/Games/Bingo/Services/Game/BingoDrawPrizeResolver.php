<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Exceptions\Domain\ExchangeRate\ExchangeRateException;
use App\Services\ExchangeRate\CurrencyExchangeRateService;
use Illuminate\Support\Facades\Log;

/**
 * Importes de premio del sorteo: reparto entre ganadores, conversión USD↔moneda local y tasa activa por moneda.
 * Extraído de BingoDrawService para que el motor del sorteo no cargue con las reglas de cálculo.
 * Guarda una caché de tasas POR CORRIDA: reset() la vacía al empezar cada sorteo.
 */
final class BingoDrawPrizeResolver
{
    /** Cache de tasas de cambio activas resuelta por moneda durante la corrida actual. */
    private array $rateCache = [];

    /** Parte igual de $amount entre $shares, truncada a $decimals (nunca hacia arriba). */
    public static function shareDown(float $amount, int $shares, int $decimals) : float
    {
        if ($shares <= 1) {
            return $amount;
        }

        $factor = 10 ** $decimals;

        return floor(round($amount * $factor / $shares, 6)) / $factor;
    }

    public function __construct(private readonly CurrencyExchangeRateService $currencyExchangeRate)
    {
    }

    /**
     * Convierte un monto USD a moneda local con la tasa activa de la moneda del
     * cartón. Sin tasa activa lanza (requireActiveRate): nunca se paga el monto
     * en USD como si fuera moneda local.
     */
    public function convertToLocal(float $usdAmount, string $currencyId) : float
    {
        return round($usdAmount * $this->requireActiveRate($currencyId), 4);
    }

    /**
     * No permitir fallback 1:1 entre monedas distintas.
     *
     * @throws ExchangeRateException
     */
    public function requireActiveRate(string $currencyId) : float
    {
        $rate = $this->getActiveRateOrNull($currencyId);

        if ($rate === null || $rate <= 0) {
            throw ExchangeRateException::noActiveRate($currencyId);
        }

        return $rate;
    }

    public function reset() : void
    {
        $this->rateCache = [];
    }

    /**
     * Monto del premio de UN cartón ganador. Con $shareCount > 1 (varios
     * cartones completaron el patrón con la misma ficha) cada uno recibe una
     * parte igual, redondeada hacia abajo para que la suma nunca supere el
     * premio de la ronda.
     */
    public function resolvePrizeAmounts(BingoRoom $room, BingoRound $round, BingoCard $card, int $shareCount = 1) : array
    {
        $shareCount = max(1, $shareCount);

        if ($round->prize_type === 'FIXED') {
            // prizes pre-cargados por claimCardWin() antes de abrir la TX
            $fixedPrize = $round->prizes->firstWhere('currency_id', (string) $card->currency_id);

            if ($fixedPrize) {
                $localAmount = self::shareDown((float) $fixedPrize->prize_value, $shareCount, 2);
                $rate = $this->requireActiveRate((string) $card->currency_id);
                $usdAmount = round($localAmount / $rate, 4);

                return ['usd_amount' => $usdAmount, 'local_amount' => $localAmount];
            }

            // Sin precio configurado para la moneda del cartón — sin pago monetario
            Log::warning('[BingoDrawService] Ronda FIXED sin precio para la moneda del cartón ganador', [
                'round_id' => $round->id,
                'room_id' => $room->id,
                'currency_id' => $card->currency_id,
            ]);

            return ['usd_amount' => 0.0, 'local_amount' => 0.0];
        }

        // Rondas de tipo OTHER son premios físicos — sin monto monetario
        if ($round->prize_type === 'OTHER') {
            return ['usd_amount' => 0.0, 'local_amount' => 0.0];
        }

        $totalUsd = (float) ($room->prize_pool ?? 0);

        // Para rondas PCT, el porcentaje está en bingo_round_prizes.prize_value (sin currency_id)
        if ($round->prize_type === 'PCT') {
            // prizes pre-cargados por claimCardWin() antes de abrir la TX
            $pctEntry = $round->prizes->firstWhere('currency_id', null);
            if ($pctEntry) {
                $pct = (float) $pctEntry->prize_value;
            } else {
                // Fallback 1: rounds_pct del config ÷ número de rondas
                // Fallback 2: división igualitaria del 100%
                $totalRounds = max(1, (int) ($room->config?->rounds ?? 1));
                $pct = $room->config?->rounds_pct !== null
                    ? (float) $room->config->rounds_pct / $totalRounds
                    : (100.0 / $totalRounds);

                Log::warning('[BingoDrawService] Ronda PCT sin entrada en bingo_round_prizes — usando fallback', [
                    'round_id' => $round->id,
                    'room_id' => $room->id,
                    'fallback_pct' => $pct,
                ]);
            }
            $usdAmount = round($totalUsd * ($pct / 100.0), 4);
        } else {
            $totalRounds = max(1, (int) ($room->config?->rounds ?? 1));
            $usdAmount = round($totalUsd / $totalRounds, 4);
        }

        // usd_amount es decimal(12,2): truncar a 2 decimales (MySQL redondearía, a veces hacia arriba).
        $usdAmount = self::shareDown($usdAmount, $shareCount, 2);
        $localAmount = $this->convertToLocal($usdAmount, (string) $card->currency_id);

        return [
            'usd_amount' => $usdAmount,
            // La billetera acredita con 2 decimales: redondear hacia abajo evita
            // que el redondeo de cada parte sume más que el premio.
            'local_amount' => $shareCount > 1 ? floor($localAmount * 100) / 100 : $localAmount,
        ];
    }

    /**
     * Obtiene la tasa de cambio activa más reciente para una moneda, delegando
     * a la fuente única de verdad (CurrencyExchangeRateService → exchange_rates).
     * Cacheada en memoria por moneda durante la corrida actual del servicio:
     * un sorteo puede tener decenas de cartones ganadores y todos comparten
     * la misma tasa vigente en ese instante.
     *
     * Devuelve null (en vez de lanzar) si no hay tasa activa: un sorteo ya en
     * curso no debe interrumpirse a mitad de camino por esto — el llamador
     * decide cómo proceder (ver convertToLocal) y siempre queda registrado.
     */
    private function getActiveRateOrNull(string $currencyId) : ?float
    {
        if (array_key_exists($currencyId, $this->rateCache)) {
            return $this->rateCache[$currencyId];
        }

        try {
            return $this->rateCache[$currencyId] = $this->currencyExchangeRate->getActiveRate($currencyId);
        } catch (ExchangeRateException $e) {
            Log::error('[BingoDrawService] Sin tasa de cambio activa al calcular premio — monto quedará SIN CONVERTIR (revisar manualmente)', [
                'currency_id' => $currencyId,
                'error' => $e->getMessage(),
            ]);

            return $this->rateCache[$currencyId] = null;
        }
    }
}
