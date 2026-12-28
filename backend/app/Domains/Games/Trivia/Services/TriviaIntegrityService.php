<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Models\TriviaIntegritySignal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Señales de posible trampa al terminar una partida. Son INDICIOS para revisar a mano (`trivia:signals`): nunca
 * sancionan, ni quitan puntos o premios, porque todas admiten explicaciones inocentes.
 *
 *  - uniform_timing: tiempos de respuesta casi idénticos pregunta tras pregunta (un script, no una persona).
 *  - fast_perfect: todas correctas y todas en un tiempo menor al de leer la pregunta.
 *  - shared_wrong: dos jugadores (de 3 o más) eligieron la misma opción incorrecta, que nadie más eligió, en varias
 *    preguntas (se pasan las respuestas).
 *  - tab_away: salió de la pestaña en la mayoría de las preguntas Y acertó casi todas (puede estar buscando la respuesta).
 *    Salir sin acertar no cuenta: un aviso del móvil o cambiar de app también lo produce.
 *  - shared_network: dos jugadores respondieron la misma partida desde la misma red (varias cuentas de una persona).
 *    Una casa o una oficina también lo produce.
 *
 * Idempotente por partida: reanalizar reemplaza las señales anteriores.
 */
final class TriviaIntegrityService
{
    public const FAST_PERFECT = 'fast_perfect';

    public const SHARED_NETWORK = 'shared_network';

    public const SHARED_WRONG = 'shared_wrong';

    public const TAB_AWAY = 'tab_away';

    public const UNIFORM_TIMING = 'uniform_timing';

    /**
     * Huella de la IP para comparar jugadores sin guardar la IP: HMAC con la clave de la app, truncado.
     */
    public static function networkHash(?string $ip) : ?string
    {
        return $ip ? substr(hash_hmac('sha256', $ip, (string) config('app.key')), 0, 16) : null;
    }

    public function analyze(string $gameId) : void
    {
        if (! config('trivia.integrity.enabled')) {
            return;
        }

        try {
            $signals = $this->detect($gameId);
            DB::connection('pgsql_trivia')->transaction(function() use ($gameId, $signals) : void {
                TriviaIntegritySignal::query()->where('game_id', $gameId)->delete();
                foreach ($signals as $signal) {
                    TriviaIntegritySignal::query()->create(['game_id' => $gameId] + $signal);
                }
            });
        } catch (Throwable $e) {
            // Un fallo del análisis nunca debe afectar a la partida ya terminada.
            Log::warning('[trivia] No se pudo analizar la integridad de la partida', ['game_id' => $gameId, 'exception' => $e::class, 'message' => $e->getMessage()]);
        }
    }

    /** @return list<array{user_id: string, other_user_id: ?string, type: string, count: int, detail: array<string, mixed>}> */
    public function detect(string $gameId) : array
    {
        $answers = DB::connection('pgsql_trivia')->table('trivia_answers')
            ->where('game_id', $gameId)->whereNull('deleted_at')
            ->get(['player_id', 'question_id', 'selected_option_index', 'is_correct', 'is_late', 'response_time_ms', 'ip_hash', 'blur_count', 'hidden_ms'])
            ->map(fn ($a) => (object) [
                'player' => (string) $a->player_id,
                'question' => (string) $a->question_id,
                'option' => (int) $a->selected_option_index,
                'correct' => (bool) $a->is_correct,
                'valid' => ! $a->is_late && (int) $a->selected_option_index >= 0,
                'ms' => (int) $a->response_time_ms,
                'net' => $a->ip_hash,
                'blur' => $a->blur_count === null ? null : (int) $a->blur_count, // null = el cliente no lo informó
                'hidden' => (int) ($a->hidden_ms ?? 0),
            ]);

        if ($answers->isEmpty()) {
            return [];
        }

        return [...$this->timing($answers), ...$this->sharedWrong($answers), ...$this->sharedNetwork($answers), ...$this->tabAway($answers)];
    }

    /** @return list<array{user_id: string, other_user_id: ?string, type: string, count: int, detail: array<string, mixed>}> */
    private function sharedNetwork($answers) : array
    {
        $signals = [];

        foreach ($answers->whereNotNull('net')->groupBy('net') as $group) {
            $players = $group->pluck('player')->unique()->sort()->values();
            if ($players->count() < 2) {
                continue;
            }
            // Una señal por pareja, con el primer jugador como ancla.
            for ($i = 1; $i < $players->count(); $i++) {
                $signals[] = ['user_id' => $players[0], 'other_user_id' => $players[$i], 'type' => self::SHARED_NETWORK, 'count' => $group->pluck('question')->unique()->count(), 'detail' => ['players_on_network' => $players->count()]];
            }
        }

        return $signals;
    }

    /** @return list<array{user_id: string, other_user_id: ?string, type: string, count: int, detail: array<string, mixed>}> */
    private function sharedWrong($answers) : array
    {
        if ($answers->pluck('player')->unique()->count() < 3) {
            return [];
        }

        $pairs = [];
        foreach ($answers->where('valid', true)->where('correct', false)->groupBy(fn ($a) => $a->question . '|' . $a->option) as $group) {
            if ($group->count() !== 2) {
                continue; // la eligió uno solo o 3+ (señuelo común): no es indicio
            }
            $ids = $group->pluck('player')->sort()->values()->all();
            $pairs[$ids[0] . '|' . $ids[1]][] = $group->first()->question;
        }

        $signals = [];
        foreach ($pairs as $key => $questions) {
            if (count($questions) >= (int) config('trivia.integrity.shared_wrong_min')) {
                [$a, $b] = explode('|', $key);
                $signals[] = ['user_id' => $a, 'other_user_id' => $b, 'type' => self::SHARED_WRONG, 'count' => count($questions), 'detail' => ['questions' => array_slice($questions, 0, 5)]];
            }
        }

        return $signals;
    }

    /** @return list<array{user_id: string, other_user_id: ?string, type: string, count: int, detail: array<string, mixed>}> */
    private function tabAway($answers) : array
    {
        $min = (int) config('trivia.integrity.min_answers');
        $signals = [];

        foreach ($answers->where('valid', true)->whereNotNull('blur')->groupBy('player') as $player => $mine) {
            if ($mine->count() < $min) {
                continue;
            }
            $away = $mine->where('blur', '>', 0);
            $share = $away->count() / $mine->count();
            $accuracy = $mine->where('correct', true)->count() / $mine->count();

            if ($share >= (float) config('trivia.integrity.tab_away_min_share') && $accuracy >= (float) config('trivia.integrity.tab_away_min_accuracy')) {
                $signals[] = ['user_id' => (string) $player, 'other_user_id' => null, 'type' => self::TAB_AWAY, 'count' => $away->count(), 'detail' => ['answers' => $mine->count(), 'accuracy' => round($accuracy, 2), 'hidden_ms' => $away->sum('hidden')]];
            }
        }

        return $signals;
    }

    /** @return list<array{user_id: string, other_user_id: ?string, type: string, count: int, detail: array<string, mixed>}> */
    private function timing($answers) : array
    {
        $min = (int) config('trivia.integrity.min_answers');
        $signals = [];

        foreach ($answers->where('valid', true)->groupBy('player') as $player => $mine) {
            if ($mine->count() < $min) {
                continue;
            }
            $times = $mine->pluck('ms')->map(fn ($ms) => (float) $ms);
            $mean = $times->avg();
            $deviation = sqrt($times->map(fn ($ms) => ($ms - $mean) ** 2)->avg());

            if ($deviation <= (float) config('trivia.integrity.uniform_stddev_ms')) {
                $signals[] = ['user_id' => (string) $player, 'other_user_id' => null, 'type' => self::UNIFORM_TIMING, 'count' => $mine->count(), 'detail' => ['stddev_ms' => round($deviation), 'mean_ms' => round($mean)]];
            }
            if ($mine->every('correct') && $mean <= (float) config('trivia.integrity.fast_perfect_mean_ms')) {
                $signals[] = ['user_id' => (string) $player, 'other_user_id' => null, 'type' => self::FAST_PERFECT, 'count' => $mine->count(), 'detail' => ['mean_ms' => round($mean)]];
            }
        }

        return $signals;
    }
}
