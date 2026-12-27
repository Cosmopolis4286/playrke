<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Models\User;
use App\Support\ShortCache;

/** Salas públicas abiertas para entrar sin código. Las privadas nunca aparecen aquí. */
final class StopLobby
{
    /** Máximo de salas por página que se puede pedir. */
    public const LIMIT = 30;

    public const PER_PAGE = 12;

    private const HOST_FALLBACK = 'Anfitrión';

    private const SEARCH_MAX = 40;

    /**
     * Partidas públicas en curso que se pueden mirar (modo espectador), las más nuevas primero. Una privada nunca sale.
     * Se comparte unos segundos en caché; `mine` (estar jugando) se resuelve aparte para no romperla.
     *
     * @return list<array{game_id: string, title: string, locale: string, host: string, players: int, round: int, rounds: int, mine: bool}>
     */
    public function liveRooms(string $userId) : array
    {
        if (! config('stop.spectate.enabled')) {
            return [];
        }

        $rows = ShortCache::remember('stop:lobby:live', (int) config('stop.lobby.cache_seconds'), function() : array {
            $games = StopGame::query()
                ->join('stop_rooms', 'stop_rooms.id', '=', 'stop_games.room_id')
                ->where('stop_games.status', StopGameStatus::PLAYING->value)->where('stop_rooms.visibility', 'public')
                ->orderByDesc('stop_games.id')->limit((int) config('stop.spectate.listed'))
                ->get(['stop_games.id', 'stop_games.room_id', 'stop_games.current_round']);
            if ($games->isEmpty()) {
                return [];
            }

            $rooms = StopRoom::query()->whereIn('id', $games->pluck('room_id'))->get()->keyBy('id');
            $counts = StopPlayer::query()->whereIn('game_id', $games->pluck('id'))->whereNull('left_at')->selectRaw('game_id, COUNT(*) as n')->groupBy('game_id')->pluck('n', 'game_id');
            $hosts = User::query()->whereIn('id', $rooms->pluck('host_id')->unique())->get()->mapWithKeys(fn (User $u) => [
                (string) $u->id => StopDisplayName::for($u, self::HOST_FALLBACK),
            ]);

            return $games->map(fn (StopGame $g) => [
                'game_id' => (string) $g->id,
                'title' => $rooms[$g->room_id]->title,
                'locale' => $rooms[$g->room_id]->locale,
                'host' => $hosts[(string) $rooms[$g->room_id]->host_id] ?? self::HOST_FALLBACK,
                'players' => (int) ($counts[$g->id] ?? 0),
                'round' => (int) $g->current_round,
                'rounds' => (int) $rooms[$g->room_id]->rounds_count,
            ])->all();
        });

        $mine = $rows === [] ? [] : StopPlayer::query()->where('user_id', $userId)->whereIn('game_id', array_column($rows, 'game_id'))->pluck('game_id')->map(fn ($id) => (string) $id)->all();

        return array_map(fn (array $row) => $row + ['mine' => in_array($row['game_id'], $mine, true)], $rows);
    }

    /**
     * Salas públicas abiertas, paginadas en la base de datos. La búsqueda mira el título de la sala y el nombre de
     * usuario del anfitrión; solo recorre salas públicas en espera, así que una privada nunca sale aunque coincida.
     *
     * @return array{rooms: list<array{game_id: string, title: string, locale: string, host: string, players: int, max_players: int, rounds: int, round_seconds: int, mine: bool}>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function openRooms(?string $locale, string $userId, ?string $search = null, int $page = 1, int $perPage = self::PER_PAGE) : array
    {
        $perPage = max(1, min($perPage, self::LIMIT));
        $term = mb_substr(trim((string) $search), 0, self::SEARCH_MAX);

        // Quien está dentro de una sala en espera ve además las suyas aunque estén llenas, y sus datos dependen de él: no
        // se comparte. Los demás (casi todos los que miran el lobby) reciben la misma lista, guardada unos segundos: cada
        // sondeo eran ~6 consultas por espectador. Mientras tanto el lobby se actualiza por tiempo real.
        if ($this->isInsideAWaitingRoom($userId)) {
            return $this->query($locale, $userId, $term, $page, $perPage);
        }

        return ShortCache::remember(
            'stop:lobby:page:' . md5(json_encode([$locale, $term, $page, $perPage])),
            (int) config('stop.lobby.cache_seconds'),
            fn () => $this->query($locale, null, $term, $page, $perPage),
        );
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

    /** Una sola consulta barata: las partidas en espera son pocas y el índice único (partida, jugador) resuelve cada una. */
    private function isInsideAWaitingRoom(string $userId) : bool
    {
        return StopGame::query()->where('status', StopGameStatus::WAITING->value)
            ->whereExists(fn ($e) => $e->from('stop_players')->whereColumn('stop_players.game_id', 'stop_games.id')->where('stop_players.user_id', $userId))
            ->exists();
    }

    /**
     * @param ?string $userId null = lista común (sin salas propias ni llenas): la que se comparte en caché
     *
     * @return array{rooms: list<array<string, mixed>>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    private function query(?string $locale, ?string $userId, string $term, int $page, int $perPage) : array
    {
        // Una sala que ya superó su tiempo de espera no se ofrece aunque stop:sweep aún no la haya cancelado.
        $oldest = now()->subMinutes((int) config('stop.waiting_ttl_minutes'));

        $query = StopGame::query()
            ->join('stop_rooms', 'stop_rooms.id', '=', 'stop_games.room_id')
            ->where('stop_games.status', StopGameStatus::WAITING->value)->where('stop_games.created_at', '>=', $oldest)
            ->where('stop_rooms.visibility', 'public')->where('stop_rooms.status', StopGameStatus::WAITING->value)
            ->when($locale, fn ($q) => $q->where('stop_rooms.locale', $locale))
            ->when($term !== '', function($q) use ($term) {
                // Los comodines del usuario (% _ \) se escapan: se busca el texto tal cual.
                $like = '%' . addcslashes($term, '\\%_') . '%';
                // El anfitrión se busca por sala (clave primaria de users), no recorriendo todos los usuarios con un LIKE.
                $q->where(fn ($w) => $w->where('stop_rooms.title', 'like', $like)
                    ->orWhereExists(fn ($e) => $e->from('users')->whereColumn('users.id', 'stop_rooms.host_id')->where('users.username', 'like', $like)));
            })
            // Una sala llena no se ofrece, salvo a quien ya está dentro (para volver a ella).
            ->where(fn ($q) => $q
                ->whereRaw('(SELECT COUNT(*) FROM stop_players WHERE stop_players.game_id = stop_games.id) < stop_rooms.max_players')
                ->when($userId !== null, fn ($q) => $q->orWhereExists(fn ($e) => $e->from('stop_players')->whereColumn('stop_players.game_id', 'stop_games.id')->where('stop_players.user_id', $userId))));

        $total = (clone $query)->count('stop_games.id');
        $lastPage = max(1, (int) ceil($total / $perPage));
        // Si la última página se vació (salas que empezaron), se devuelve la última que exista en vez de una página en blanco.
        $page = max(1, min($page, $lastPage));
        $meta = ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $lastPage];

        $games = $query->orderByDesc('stop_games.id')->forPage($page, $perPage)->get(['stop_games.id', 'stop_games.room_id']);
        if ($games->isEmpty()) {
            return ['rooms' => [], 'meta' => $meta];
        }

        $rooms = StopRoom::query()->whereIn('id', $games->pluck('room_id'))->get()->keyBy('id');
        $counts = StopPlayer::query()->whereIn('game_id', $games->pluck('id'))->selectRaw('game_id, COUNT(*) as n')->groupBy('game_id')->pluck('n', 'game_id');
        $mine = $userId === null ? [] : StopPlayer::query()->where('user_id', $userId)->whereIn('game_id', $games->pluck('id'))->pluck('game_id')->map(fn ($id) => (string) $id)->all();
        $hosts = User::query()->whereIn('id', $rooms->pluck('host_id')->unique())->get()->mapWithKeys(fn (User $u) => [
            (string) $u->id => StopDisplayName::for($u, self::HOST_FALLBACK),
        ]);

        $out = [];
        foreach ($games as $game) {
            $room = $rooms[$game->room_id];
            $out[] = $this->row($room, $game, (int) ($counts[$game->id] ?? 0), $hosts[(string) $room->host_id] ?? self::HOST_FALLBACK)
                + ['mine' => in_array((string) $game->id, $mine, true)];
        }

        return ['rooms' => $out, 'meta' => $meta];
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
