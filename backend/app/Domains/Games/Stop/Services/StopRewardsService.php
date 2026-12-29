<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopPlayerStat;
use App\Domains\Games\Stop\Models\StopRound;
use App\Models\GameParticipation;
use App\Models\User;
use App\Services\Games\GameCompletionService;
use App\Services\User\UserLevelService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * XP, misiones diarias y logros por jugar Stop: reporta cada participación a GameCompletionService, el mismo punto que usan
 * Bingo y Trivia (misma cantidad por jugar y por ganar).
 *
 * Reglas contra el abuso (Stop se juega en salas privadas, donde alguien podría armar partidas con cuentas propias):
 * - La práctica contra bots no da nada.
 * - La partida necesita al menos `rewards.min_players` humanos que llegaron al final; quien abandonó no recibe nada.
 * - El jugador debe haber escrito algo en la mitad de las rondas jugadas (y en `min_rounds_answered` como mínimo): no se
 *   cobra por quedarse mirando.
 * - Ganar solo cuenta en una partida competitiva (varios jugadores al final); los empatados en el primer puesto ganan los dos.
 * - Tope diario de partidas con recompensa por jugador.
 * Es idempotente por partida (`game_participations.room_id` = id de la partida) y nunca lanza: un fallo aquí no afecta a la
 * partida que ya terminó.
 */
final class StopRewardsService
{
    public function award(string $gameId) : void
    {
        try {
            $this->run($gameId);
        } catch (Throwable $e) {
            Log::warning('[Stop] no se pudo dar XP/misiones de la partida', ['game_id' => $gameId, 'error' => $e->getMessage()]);
        }
    }

    private function run(string $gameId) : void
    {
        $cfg = (array) config('stop.rewards');
        if (! ($cfg['enabled'] ?? false) || app(StopPracticeService::class)->isPractice($gameId)) {
            return;
        }

        $finishers = StopPlayer::query()->where('game_id', $gameId)->whereNull('left_at')->get(['user_id', 'position']);
        if ($finishers->count() < max(2, (int) $cfg['min_players'])) {
            return;
        }

        $rounds = StopRound::query()->where('game_id', $gameId)->where('status', 'closed')->pluck('id')->all();
        if ($rounds === []) {
            return;
        }
        $needed = max((int) $cfg['min_rounds_answered'], (int) ceil(count($rounds) / 2));
        $answered = DB::table('stop_answers')->whereIn('round_id', $rounds)->whereNull('deleted_at')->where('raw', '!=', '')
            ->groupBy('user_id')->selectRaw('user_id, COUNT(DISTINCT round_id) AS rounds')->pluck('rounds', 'user_id');

        // Respuestas por jugador en toda la partida (para «partida perfecta»: todas escritas y todas válidas).
        $perRound = DB::table('stop_answers')->whereIn('round_id', $rounds)->whereNull('deleted_at')
            ->groupBy('user_id')->selectRaw("user_id, COUNT(*) AS total, SUM(CASE WHEN status = 'valid' THEN 1 ELSE 0 END) AS valid")->get()
            ->mapWithKeys(fn ($r) => [(string) $r->user_id => ['total' => (int) $r->total, 'valid' => (int) $r->valid]])->all();
        $categoriesPerRound = (int) StopRound::query()->whereIn('id', $rounds)->get(['category_ids'])->avg(fn ($r) => count($r->category_ids));
        $expectedAnswers = count($rounds) * max(1, $categoriesPerRound);

        $already = GameParticipation::query()->where(['game' => GameParticipation::GAME_STOP, 'room_id' => $gameId])->pluck('user_id')->map(fn ($id) => (string) $id)->flip()->all();
        $levels = app(UserLevelService::class);
        $xpPlayed = $levels->calculateXpReward('game_played');
        $xpWon = $levels->calculateXpReward('game_won');
        $completion = app(GameCompletionService::class);
        $users = User::query()->whereIn('id', $finishers->pluck('user_id'))->get()->keyBy(fn (User $u) => (string) $u->id);
        $dayStart = now()->startOfDay();
        $cap = (int) $cfg['max_games_per_day'];

        foreach ($finishers as $player) {
            $id = (string) $player->user_id;
            $user = $users[$id] ?? null;
            if (! $user || isset($already[$id]) || (int) ($answered[$id] ?? 0) < $needed) {
                continue;
            }
            if ($cap > 0 && GameParticipation::query()->where(['user_id' => $id, 'game' => GameParticipation::GAME_STOP])->where('created_at', '>=', $dayStart)->count() >= $cap) {
                continue;
            }

            $won = (int) $player->position === 1;
            $stat = StopPlayerStat::query()->find($id);
            $mine = $perRound[$id] ?? ['total' => 0, 'valid' => 0];
            $context = ['stop' => [
                // Acumulados (las estadísticas ya incluyen esta partida: se guardan justo antes) y si esta partida fue perfecta.
                'wins' => (int) ($stat->games_won ?? 0),
                'stops' => (int) ($stat->stops_pressed ?? 0),
                'perfect' => $mine['total'] > 0 && $mine['total'] === $mine['valid'] && $mine['total'] >= $expectedAnswers && count($rounds) >= 3,
            ]];

            try {
                $completion->reportParticipation(user: $user, game: GameParticipation::GAME_STOP, won: $won, xp: $won ? $xpWon : $xpPlayed, roomId: $gameId, customContext: $context);
            } catch (Throwable $e) {
                Log::warning('[Stop] error al dar XP/logros a un jugador', ['game_id' => $gameId, 'user_id' => $id, 'error' => $e->getMessage()]);
            }
        }
    }
}
