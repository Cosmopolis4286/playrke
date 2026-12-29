<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Models\GameParticipation;
use App\Models\User;
use App\Models\UserAchievement;
use Carbon\CarbonInterface;

/**
 * Datos de Stop para el cliente (HTTP y tiempo real). Regla de privacidad:
 * mientras la ronda no cierra, un jugador solo ve sus propias respuestas; la
 * revisión con las de todos sale únicamente con la ronda cerrada.
 */
final class StopStatePresenter
{
    /** Olvida la revisión en caché de una ronda (p. ej. al ocultarse una respuesta por reportes). */
    public static function forgetReveal(StopRound $round) : void
    {
        StopRevealPresenter::forgetReveal($round);
    }

    public function __construct(
        private readonly StopRoundPresenter $rounds,
        private readonly StopRevealPresenter $reveals,
    ) {
    }

    /** @return array<string, mixed> */
    public function round(StopRound $round, ?string $locale = null) : array
    {
        return $this->rounds->round($round, $locale);
    }

    /** @return array<string, mixed> */
    public function snapshot(StopGame $game, string $userId, CarbonInterface $now) : array
    {
        $round = StopRound::query()->where('game_id', $game->id)->orderByDesc('number')->first();

        $room = StopRoom::query()->find($game->room_id);
        $isHost = $room && (string) $room->host_id === $userId;
        $locale = $room ? ((string) $room->locale ?: 'en') : ($round ? $this->rounds->roomLocale($round) : 'en');
        $standings = $this->standings((string) $game->id);

        $snapshot = [
            // El código solo lo ve el anfitrión: es lo que comparte para invitar a una sala privada.
            'room' => $room ? ['title' => $room->title, 'locale' => $room->locale, 'visibility' => $room->visibility, 'practice' => (bool) $room->is_practice, 'is_host' => $isHost, 'code' => $isHost ? $room->code : null] : null,
            'game' => ['id' => (string) $game->id, 'status' => $game->status, 'current_round' => $game->current_round, 'rematch_game_id' => $game->status === StopGameStatus::FINISHED->value ? $game->openRematchId() : null],
            'standings' => $standings,
            'server_now_ms' => $this->rounds->ms($now),
            'round' => $round ? $this->rounds->round($round, $locale) : null,
            'my_answers' => (object) [],
            'my_votes' => (object) [],
            'my_reports' => [],
            'reveal' => null,
        ];

        // Partida terminada: lo que recibió el jugador (XP y logros de esta partida); null si no hubo recompensa.
        if ($game->status === StopGameStatus::FINISHED->value) {
            $snapshot['my_rewards'] = $this->rewardsFor($game, $userId);
        }

        if ($round && $round->status !== StopRoundStatus::CLOSED->value) {
            $snapshot['my_answers'] = (object) StopAnswer::query()
                ->where(['round_id' => $round->id, 'user_id' => $userId])->pluck('raw', 'category_id')->all();
        }

        if ($round && $round->status === StopRoundStatus::CLOSED->value) {
            $snapshot = array_merge($snapshot, $this->reveals->forViewer($round, $room, $locale, $standings, $userId));
        }

        return $snapshot;
    }

    /** @return list<array{user_id: string, name: string, total_score: int, position: ?int}> */
    public function standings(string $gameId) : array
    {
        $players = StopPlayer::query()->where('game_id', $gameId)->orderByDesc('total_score')->get();
        $names = $this->namesFor($players->pluck('user_id')->all());

        return $players->map(fn (StopPlayer $p) => [
            'user_id' => (string) $p->user_id,
            'name' => $names[(string) $p->user_id] ?? 'Jugador',
            'total_score' => $p->total_score,
            'position' => $p->position,
            'left' => $p->left_at !== null,
        ])->all();
    }

    /**
     * Nombre visible de cada usuario (solo las columnas que hacen falta: no se cargan los datos personales).
     *
     * @param list<int|string> $ids
     *
     * @return array<string, string>
     */
    private function namesFor(array $ids) : array
    {
        if ($ids === []) {
            return [];
        }

        return User::query()->whereIn('id', $ids)->get(['id', 'username', 'first_name'])->mapWithKeys(fn (User $u) => [
            (string) $u->id => StopDisplayName::for($u),
        ])->all();
    }

    /** @return array{xp: int, won: bool, achievements: list<string>}|null */
    private function rewardsFor(StopGame $game, string $userId) : ?array
    {
        $part = GameParticipation::query()->where(['user_id' => $userId, 'game' => GameParticipation::GAME_STOP, 'room_id' => (string) $game->id])->first(['xp_awarded', 'won', 'created_at']);
        if (! $part) {
            return null;
        }

        // Logros de Stop desbloqueados al terminar esta partida (en el mismo minuto que su participación).
        $achievements = UserAchievement::query()->where('user_id', $userId)->where('unlocked_at', '>=', $part->created_at->copy()->subSeconds(5))
            ->whereHas('achievement', fn ($q) => $q->where('code', 'like', 'stop\_%'))->with('achievement:id,name')->get()
            ->map(fn (UserAchievement $u) => (string) $u->achievement->name)->values()->all();

        return ['xp' => (int) $part->xp_awarded, 'won' => (bool) $part->won, 'achievements' => $achievements];
    }
}
