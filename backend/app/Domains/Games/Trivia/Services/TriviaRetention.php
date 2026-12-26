<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Retención de datos de Trivia. Las respuestas, los usos de poderes y los eventos de partidas terminadas hace más de N días
 * se borran por lotes (una partida de 1000 jugadores deja decenas de miles de filas). Lo que sostiene el historial y el
 * dinero (partidas, puntajes, participantes, preguntas de la partida, premios) no se toca.
 */
final class TriviaRetention
{
    /** @return array{games: int, answers: int, powerups: int, events: int} */
    public function prune(?CarbonInterface $now = null, bool $dryRun = false) : array
    {
        $result = ['games' => 0, 'answers' => 0, 'powerups' => 0, 'events' => 0];
        $days = (int) config('trivia.retention.answers_days');
        if ($days <= 0) {
            return $result;
        }

        $db = DB::connection('pgsql_trivia');
        $cutoff = ($now ?? now())->copy()->subDays($days);
        $chunk = max(1, (int) config('trivia.retention.chunk'));

        // Solo partidas que todavía conservan alguna de estas filas: así cada corrida avanza y no vuelve a recorrer las ya limpias.
        $games = $db->table('trivia_games as g')->whereIn('g.status', ['finished', 'cancelled'])->where('g.ended_at', '<', $cutoff)
            ->where(fn ($q) => $q
                ->whereExists(fn ($e) => $e->selectRaw('1')->from('trivia_answers as a')->whereColumn('a.game_id', 'g.id'))
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('trivia_powerup_uses as u')->whereColumn('u.game_id', 'g.id'))
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('trivia_game_events as v')->whereColumn('v.game_id', 'g.id')))
            ->orderBy('g.id')->limit($chunk)->pluck('g.id')->all();

        $result['games'] = count($games);
        if ($games === [] || $dryRun) {
            return $result;
        }

        $db->transaction(function() use ($db, $games, &$result) {
            $result['answers'] = $db->table('trivia_answers')->whereIn('game_id', $games)->delete();
            $result['powerups'] = $db->table('trivia_powerup_uses')->whereIn('game_id', $games)->delete();
            $result['events'] = $db->table('trivia_game_events')->whereIn('game_id', $games)->delete();
        });

        return $result;
    }
}
