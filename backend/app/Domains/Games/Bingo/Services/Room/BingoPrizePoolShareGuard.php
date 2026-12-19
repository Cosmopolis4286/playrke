<?php

namespace App\Domains\Games\Bingo\Services\Room;

use App\Models\Games\Common\Utils\GameConfig;
use App\Models\Roles\Commerce;

/**
 * Cuánto de cada venta queda comprometido ANTES de llegar al bote de premios.
 *
 * El bote de una venta es: venta − RKE − comisión de sala − comisión de la red
 * (vendedor / agencia / comercializadora) − aporte al jackpot
 * (RoomMetricsService::updateRoomMetricsWithCommissions()). Si esos porcentajes
 * suman más de 100 el bote queda NEGATIVO y los premios en porcentaje se
 * calculan sobre un número sin sentido.
 *
 * Este guard es la validación de CONFIGURACIÓN de la sala. La red de una
 * venta concreta depende de quién vende, así que a la sala se le exige lo que
 * sí se conoce al configurarla: RKE + sala + jackpot + la tasa de la
 * comercializadora creadora (que es el tope de su red, ver
 * CommissionHierarchyGuard). La verificación exacta, con la red real de cada
 * venta, es la del propio RoomMetricsService.
 */
final class BingoPrizePoolShareGuard
{
    /** Misma comisión de RKE por defecto que usa BingoRoomCrudService. */
    private const DEFAULT_RKE_PCT = 5.0;

    public static function rkePct() : float
    {
        $value = GameConfig::whereHas('game', fn ($q) => $q->where('name', 'BINGO'))
            ->where('param', 'COMMISSION')
            ->value('value');

        return $value === null ? self::DEFAULT_RKE_PCT : (float) $value;
    }

    /** Tasa de la comercializadora creadora de la sala (0 si el creador no lo es). */
    public static function networkPct(int|string|null $creatorUserId) : float
    {
        if ($creatorUserId === null || $creatorUserId === '') {
            return 0.0;
        }

        return (float) (Commerce::where('user_id', (string) $creatorUserId)->value('commission') ?? 0);
    }

    /**
     * @return array{rke: float, room: float, jackpot: float, network: float, total: float}
     */
    public static function committed(float $roomPct, float $jackpotPct, int|string|null $creatorUserId) : array
    {
        $rke = self::rkePct();
        $network = self::networkPct($creatorUserId);

        return [
            'rke' => $rke,
            'room' => $roomPct,
            'jackpot' => $jackpotPct,
            'network' => $network,
            'total' => round($rke + $roomPct + $jackpotPct + $network, 2),
        ];
    }

    /** Mensaje para el formulario de la sala, o null si el reparto es viable. */
    public static function violationMessage(float $roomPct, float $jackpotPct, int|string|null $creatorUserId) : ?string
    {
        $c = self::committed($roomPct, $jackpotPct, $creatorUserId);

        if ($c['total'] <= 100) {
            return null;
        }

        return sprintf(
            'RKE %s%% + sala %s%% + jackpot %s%% + red comercial %s%% = %s%%: excede el 100%% y dejaría el bote de premios en negativo. Baje la comisión de sala o el jackpot.',
            self::pct($c['rke']),
            self::pct($c['room']),
            self::pct($c['jackpot']),
            self::pct($c['network']),
            self::pct($c['total']),
        );
    }

    private static function pct(float $value) : string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
