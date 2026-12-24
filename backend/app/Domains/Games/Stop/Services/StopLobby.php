<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Models\User;

/** Salas públicas abiertas para entrar sin código. Las privadas nunca aparecen aquí. */
final class StopLobby
{
    public const LIMIT = 30;

    private const HOST_FALLBACK = 'Anfitrión';

    /**
     * @return list<array{game_id: string, title: string, locale: string, host: string, players: int, max_players: int, rounds: int, round_seconds: int, mine: bool}>
     */
    public function openRooms(?string $locale, string $userId) : array
    {
        // Una sala que ya superó su tiempo de espera no se ofrece aunque stop:sweep aún no la haya cancelado.
        $oldest = now()->subMinutes((int) config('stop.waiting_ttl_minutes'));
        $visibleRooms = StopRoom::query()->where('visibility', 'public')->where('status', StopGameStatus::WAITING->value)
            ->when($locale, fn ($q) => $q->where('locale', $locale))->select('id');

        $games = StopGame::query()->where('status', StopGameStatus::WAITING->value)->where('created_at', '>=', $oldest)
            ->whereIn('room_id', $visibleRooms)->orderByDesc('id')->limit(self::LIMIT * 2)->get(['id', 'room_id']);

        if ($games->isEmpty()) {
            return [];
        }

        $rooms = StopRoom::query()->whereIn('id', $games->pluck('room_id'))->get()->keyBy('id');

        $counts = StopPlayer::query()->whereIn('game_id', $games->pluck('id'))->selectRaw('game_id, COUNT(*) as n')->groupBy('game_id')->pluck('n', 'game_id');
        $mine = StopPlayer::query()->where('user_id', $userId)->whereIn('game_id', $games->pluck('id'))->pluck('game_id')->map(fn ($id) => (string) $id)->all();
        $hosts = User::query()->whereIn('id', $rooms->pluck('host_id')->unique())->get()->mapWithKeys(fn (User $u) => [
            (string) $u->id => StopDisplayName::for($u, self::HOST_FALLBACK),
        ]);

        $out = [];
        foreach ($games as $game) {
            $room = $rooms[$game->room_id];
            $players = (int) ($counts[$game->id] ?? 0);
            // Una sala llena no se ofrece, salvo a quien ya está dentro (para volver a ella).
            if ($players >= $room->max_players && ! in_array((string) $game->id, $mine, true)) {
                continue;
            }

            $out[] = $this->row($room, $game, $players, $hosts[(string) $room->host_id] ?? self::HOST_FALLBACK)
                + ['mine' => in_array((string) $game->id, $mine, true)];

            if (count($out) >= self::LIMIT) {
                break;
            }
        }

        return $out;
    }

    /**
     * Resumen público de una sala (el mismo que ve el lobby, sin `mine`): lo usa el aviso en tiempo real.
     *
     * @return array{game_id: string, title: string, locale: string, host: string, players: int, max_players: int, rounds: int, round_seconds: int}
     */
    public function summary(StopRoom $room, StopGame $game, int $players) : array
    {
        $host = User::query()->find($room->host_id);

        return $this->row($room, $game, $players, $host ? StopDisplayName::for($host, self::HOST_FALLBACK) : self::HOST_FALLBACK);
    }

    /** @return array{game_id: string, title: string, locale: string, host: string, players: int, max_players: int, rounds: int, round_seconds: int} */
    private function row(StopRoom $room, StopGame $game, int $players, string $host) : array
    {
        return [
            'game_id' => (string) $game->id,
            'title' => $room->title,
            'locale' => $room->locale,
            'host' => $host,
            'players' => $players,
            'max_players' => (int) $room->max_players,
            'rounds' => (int) $room->rounds_count,
            'round_seconds' => (int) $room->round_seconds,
        ];
    }
}
