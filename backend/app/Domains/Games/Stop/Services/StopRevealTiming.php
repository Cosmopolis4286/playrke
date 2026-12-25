<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

/**
 * Cuánto dura la revisión de una ronda antes de pasar a la siguiente. Crece con el número de jugadores (hay más
 * respuestas que leer, votar y reportar) hasta un tope: con 4 o menos dura lo de siempre (`stop.reveal_seconds`).
 */
final class StopRevealTiming
{
    /** Jugadores a partir de los cuales la revisión empieza a alargarse. */
    private const FREE_PLAYERS = 4;

    /** Lo más que puede durar: los barridos que vigilan partidas atascadas esperan al menos esto. */
    public static function max() : int
    {
        return max((int) config('stop.reveal_seconds'), (int) config('stop.reveal_seconds_max'));
    }

    public static function seconds(int $players) : int
    {
        $base = max(0, (int) config('stop.reveal_seconds'));
        $extra = (int) ceil(max(0.0, (float) config('stop.reveal_seconds_per_player')) * max(0, $players - self::FREE_PLAYERS));

        return min(self::max(), $base + $extra);
    }
}
