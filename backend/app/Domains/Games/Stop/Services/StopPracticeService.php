<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use Illuminate\Support\Facades\DB;

/** Modo práctica: crea una sala privada con un humano y N bots y arranca la partida al instante. */
final class StopPracticeService
{
    public function __construct(
        private readonly StopGameService $games,
        private readonly StopGameRunner $runner,
        private readonly StopBots $bots,
    ) {
    }

    /** Partida de práctica aún abierta de este jugador (se reanuda en vez de crear otra). */
    public function active(string $userId) : ?StopGame
    {
        return StopGame::query()
            ->whereIn('status', [StopGameStatus::WAITING->value, StopGameStatus::PLAYING->value])
            ->whereIn('room_id', StopRoom::query()->where('is_practice', true)->where('host_id', $userId)->select('id'))
            ->whereIn('id', StopPlayer::query()->where('user_id', $userId)->whereNull('left_at')->select('game_id'))
            ->latest('id')->first();
    }

    public function isPractice(string $gameId) : bool
    {
        return StopRoom::query()->whereIn('id', StopGame::query()->where('id', $gameId)->select('room_id'))->where('is_practice', true)->exists();
    }

    /** @param array{bots: int, level: string, rounds_count: int, categories_per_round: int, round_seconds: int, locale: string, hard_letters: bool} $options */
    public function start(string $userId, array $options) : StopGame
    {
        if ($existing = $this->active($userId)) {
            return $existing;
        }

        $game = DB::transaction(function() use ($userId, $options) : StopGame {
            $room = StopRoom::create([
                'code' => StopRoomCode::generate(),
                'title' => 'Práctica',
                'host_id' => $userId,
                'locale' => $options['locale'],
                'visibility' => 'private',
                'max_players' => $options['bots'] + 1,
                'rounds_count' => $options['rounds_count'],
                'categories_per_round' => $options['categories_per_round'],
                'round_seconds' => $options['round_seconds'],
                'grace_seconds' => (int) config('stop.rooms.grace_seconds'),
                'hard_letters' => $options['hard_letters'],
                'is_practice' => true,
                'bot_level' => $options['level'],
            ]);
            $game = $this->games->createGame($room);
            $this->games->join($game, $userId);
            foreach ($this->bots->accounts($options['bots']) as $bot) {
                $this->games->join($game, (string) $bot->id);
            }

            return $game;
        });

        $this->runner->start($game);

        return $game;
    }
}
