<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Models\TriviaRoom;

/** Reglas de negocio de una sala que no dependen del estado de la partida. */
final class TriviaRoomRules
{
    /**
     * Una sala con premio paga a ganadores: con un solo jugador (o dos cuentas de la misma persona) el
     * «concurso» no existe y el premio se lo lleva quien se inscribió, así que exige más jugadores.
     */
    public function hasPrize(TriviaRoom $room) : bool
    {
        if ((float) ($room->prize_amount ?? 0) > 0 || (float) ($room->sponsor_prize ?? 0) > 0) {
            return true;
        }

        return ($room->prize_model ?? null) === 'pool' && (float) ($room->entry_fee ?? 0) > 0;
    }

    /** Cuántos jugadores (sin contar al anfitrión) hacen falta para iniciar la sala. */
    public function minPlayers(TriviaRoom $room) : int
    {
        // Mesa PvP: arranca solo cuando están todos los jugadores de la mesa (el pozo y el reparto se calcularon para ese tamaño).
        if ($room->settings['pvp'] ?? false) {
            return max(2, (int) ($room->settings['pvp_size'] ?? 2));
        }

        $base = max(1, (int) config('trivia.game.min_players', 1));

        return $this->hasPrize($room)
            ? max($base, (int) config('trivia.game.min_players_with_prize', 3))
            : $base;
    }
}
