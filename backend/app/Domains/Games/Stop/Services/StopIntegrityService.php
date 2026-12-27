<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopIntegritySignal;
use App\Domains\Games\Stop\Models\StopRound;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Señales de posible trampa al terminar una partida. Son INDICIOS para revisar a mano (`stop:signals`): nunca
 * sancionan, descartan respuestas ni cambian puntos, porque ambos casos admiten explicaciones inocentes.
 *
 *  - instant_answers: un jugador guardó TODAS las casillas de varias rondas en un tiempo imposible de teclear
 *    (típico de un script o de pegar respuestas ya preparadas).
 *  - shared_answers: dos jugadores repiten palabras que ningún otro jugador de la partida escribió (colusión por
 *    chat externo). Solo con 3 o más jugadores: con 2 todo coincidiría por definición.
 *
 * Idempotente por partida: reanalizar reemplaza las señales anteriores.
 */
final class StopIntegrityService
{
    public const INSTANT = 'instant_answers';

    public const SHARED = 'shared_answers';

    public function analyze(string $gameId) : void
    {
        if (! config('stop.integrity.enabled') || app(StopPracticeService::class)->isPractice($gameId)) {
            return;
        }

        try {
            $signals = $this->detect($gameId);
            DB::transaction(function() use ($gameId, $signals) : void {
                StopIntegritySignal::query()->where('game_id', $gameId)->delete();
                foreach ($signals as $signal) {
                    StopIntegritySignal::query()->create(['game_id' => $gameId] + $signal);
                }
            });
        } catch (Throwable $e) {
            // Un fallo del análisis nunca debe afectar a la partida ya terminada.
            Log::warning('[stop] No se pudo analizar la integridad de la partida', ['game_id' => $gameId, 'exception' => $e::class, 'message' => $e->getMessage()]);
        }
    }

    /** @return list<array{user_id: string, other_user_id: ?string, type: string, count: int, detail: array<string, mixed>}> */
    public function detect(string $gameId) : array
    {
        $rounds = StopRound::query()->where('game_id', $gameId)->get(['id', 'started_at', 'category_ids'])->keyBy('id');
        if ($rounds->isEmpty()) {
            return [];
        }
        $answers = StopAnswer::query()->whereIn('round_id', $rounds->keys())->get(['round_id', 'user_id', 'category_id', 'normalized', 'created_at']);

        return [...$this->instant($rounds, $answers), ...$this->shared($answers)];
    }

    /** @return list<array{user_id: string, other_user_id: ?string, type: string, count: int, detail: array<string, mixed>}> */
    private function instant($rounds, $answers) : array
    {
        $limit = (float) config('stop.integrity.instant_seconds');
        $minCategories = (int) config('stop.integrity.instant_min_categories');
        $perPlayer = [];

        foreach ($answers->groupBy(fn (StopAnswer $a) => $a->round_id . '|' . $a->user_id) as $group) {
            $round = $rounds[$group->first()->round_id];
            $needed = count($round->category_ids);
            if ($needed < $minCategories || $group->count() < $needed || ! $round->started_at) {
                continue;
            }
            // created_at = primera vez que se guardó la casilla (updated_at lo pisa el cierre al puntuar).
            $took = $group->max(fn (StopAnswer $a) => $a->created_at->getTimestamp()) - $round->started_at->getTimestamp();
            if ($took <= $limit) {
                $perPlayer[(string) $group->first()->user_id][] = round(max(0.0, $took), 2);
            }
        }

        $signals = [];
        foreach ($perPlayer as $userId => $times) {
            if (count($times) >= (int) config('stop.integrity.instant_min_rounds')) {
                $signals[] = ['user_id' => (string) $userId, 'other_user_id' => null, 'type' => self::INSTANT, 'count' => count($times), 'detail' => ['fastest_seconds' => min($times), 'limit_seconds' => $limit]];
            }
        }

        return $signals;
    }

    /** @return list<array{user_id: string, other_user_id: ?string, type: string, count: int, detail: array<string, mixed>}> */
    private function shared($answers) : array
    {
        if ($answers->pluck('user_id')->unique()->count() < 3) {
            return [];
        }

        $pairs = [];
        foreach ($answers->groupBy(fn (StopAnswer $a) => $a->round_id . '|' . $a->category_id . '|' . $a->normalized) as $group) {
            if ($group->count() !== 2) {
                continue; // la dio uno solo o 3+ (palabra común): no es indicio
            }
            $ids = $group->pluck('user_id')->map(fn ($id) => (string) $id)->sort()->values()->all();
            $pairs[$ids[0] . '|' . $ids[1]][] = $group->first()->normalized;
        }

        $signals = [];
        foreach ($pairs as $key => $words) {
            if (count($words) >= (int) config('stop.integrity.shared_min')) {
                [$a, $b] = explode('|', $key);
                $signals[] = ['user_id' => $a, 'other_user_id' => $b, 'type' => self::SHARED, 'count' => count($words), 'detail' => ['examples' => array_slice($words, 0, 3)]];
            }
        }

        return $signals;
    }
}
