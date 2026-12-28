<?php

namespace App\Domains\Games\Bingo\Services\History;

use App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser;
use App\Support\ShortCache;
use Illuminate\Support\Facades\DB;

/**
 * Liga semanal de Bingo y racha de días jugando. Solo `username` y conteos: nunca nombre real, correo ni id.
 * Sin premios propios: alimenta la vista del jugador; los logros y rankings existentes siguen siendo la recompensa.
 */
class BingoLeagueService
{
    private const STREAK_LOOKBACK_DAYS = 90;
    private const TOP = 20;

    /** Días seguidos (hasta hoy o ayer) con al menos una sala de Bingo jugada. */
    public function streakDays(string $userId) : int
    {
        $days = BingoRoomUser::query()
            ->where('user_id', $userId)
            ->whereIn('role', [BingoRoomUser::ROLE_PLAYER, BingoRoomUser::ROLE_PLAYER_SELLER])
            ->where('created_at', '>=', now()->subDays(self::STREAK_LOOKBACK_DAYS)->startOfDay())
            ->selectRaw('DATE(created_at) as d')->distinct()->orderByDesc('d')
            ->pluck('d')->map(fn ($d) => (string) $d)->all();

        $expected = now()->toDateString();
        if (($days[0] ?? null) !== $expected) {
            $expected = now()->subDay()->toDateString();
        }

        $streak = 0;
        foreach ($days as $day) {
            if ($day !== $expected) {
                break;
            }
            $streak++;
            $expected = \Illuminate\Support\Carbon::parse($expected)->subDay()->toDateString();
        }

        return $streak;
    }

    /** @return array{week_starts_at: string, top: list<array<string, mixed>>, me: array<string, mixed>} */
    public function weekly(string $userId) : array
    {
        $board = ShortCache::remember('bingo:league:weekly', 60, fn () => $this->board());

        return [
            'week_starts_at' => $board['week_starts_at'],
            // user_id solo sirve para marcar la fila propia: no sale en la respuesta.
            'top' => array_map(fn (array $row) => collect($row)->except('user_id')->all() + ['is_me' => $row['user_id'] === $userId], $board['top']),
            'me' => $this->mine($userId, $board['week_starts_at']),
        ];
    }

    private function base(string $weekStart)
    {
        return DB::table('bingo_room_users as bru')
            ->join('users as u', 'u.id', '=', 'bru.user_id')
            ->whereIn('bru.role', [BingoRoomUser::ROLE_PLAYER, BingoRoomUser::ROLE_PLAYER_SELLER])
            ->where('bru.created_at', '>=', $weekStart)
            ->where('u.is_system_account', false)
            ->whereNull('u.deleted_at');
    }

    private function board() : array
    {
        $weekStart = now()->startOfWeek()->toDateTimeString();

        $rows = $this->base($weekStart)
            ->groupBy('bru.user_id', 'u.username')
            ->selectRaw("bru.user_id, u.username, COUNT(DISTINCT bru.room_id) as rooms_played, SUM(bru.winner = 'Y') as rooms_won, SUM(bru.cards_purchased) as cards")
            ->orderByDesc('rooms_won')->orderByDesc('rooms_played')->orderBy('bru.user_id')
            ->limit(self::TOP)->get();

        return [
            'week_starts_at' => $weekStart,
            'top' => $rows->values()->map(fn ($r, int $i) => [
                'position' => $i + 1,
                'user_id' => (string) $r->user_id,
                'username' => (string) $r->username,
                'rooms_played' => (int) $r->rooms_played,
                'rooms_won' => (int) $r->rooms_won,
                'cards' => (int) $r->cards,
            ])->all(),
        ];
    }

    private function mine(string $userId, string $weekStart) : array
    {
        $row = $this->base($weekStart)->where('bru.user_id', $userId)
            ->selectRaw("COUNT(DISTINCT bru.room_id) as rooms_played, COALESCE(SUM(bru.winner = 'Y'), 0) as rooms_won, COALESCE(SUM(bru.cards_purchased), 0) as cards")
            ->first();

        return [
            'rooms_played' => (int) ($row->rooms_played ?? 0),
            'rooms_won' => (int) ($row->rooms_won ?? 0),
            'cards' => (int) ($row->cards ?? 0),
            'streak_days' => $this->streakDays($userId),
        ];
    }
}
