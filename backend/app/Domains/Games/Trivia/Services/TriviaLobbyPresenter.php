<?php

namespace App\Domains\Games\Trivia\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Datos del lobby de Trivia: salas visibles para el usuario (las privadas solo para su creador o inscritos), conteo real
 * de participantes, símbolos de moneda, categorías y totales. Extraído de TriviaGameController::lobby.
 */
final class TriviaLobbyPresenter
{
    /** @return array<string, mixed> props de la página Games/Trivia/Lobby */
    public function present(string $userId, string $search, string $category) : array
    {
        $pgsql = DB::connection('pgsql_trivia');

        $visibleToUser = function($q) use ($userId) : void {
            $q->where('visibility', 'public')
                ->orWhere('host_id', $userId)
                ->orWhereIn('id', function($sub) use ($userId) : void {
                    $sub->select('room_id')
                        ->from('trivia_participants')
                        ->where('user_id', $userId)
                        ->whereNull('deleted_at')
                        ->where('status', '!=', 'abandoned');
                });
        };

        $rooms = $this->rooms($pgsql, $visibleToUser, $search, $category);

        return [
            'rooms' => $rooms,
            'categories' => $this->categories($pgsql, $visibleToUser),
            'stats' => $this->stats($pgsql, $visibleToUser),
            'filters' => compact('search', 'category'),
            'pvpEnabled' => (bool) config('trivia.pvp.enabled', false),
        ];
    }

    private function categories($pgsql, Closure $visibleToUser) : array
    {
        // ── Categorías disponibles para filtro ────────────────────────────────
        return $pgsql->table('trivia_rooms')
            ->whereNull('deleted_at')
            ->whereIn('status', ['waiting', 'playing'])
            ->where($visibleToUser)
            ->whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->all();
    }

    /** Salas activas con jugadores reales, símbolos de moneda y modo de juego. */
    private function rooms($pgsql, Closure $visibleToUser, string $search, string $category) : \Illuminate\Support\Collection
    {
        $query = $pgsql->table('trivia_rooms')
            ->whereNull('deleted_at')
            ->whereIn('status', ['waiting', 'playing'])
            ->where($visibleToUser)
            ->orderByRaw("CASE WHEN status = 'waiting' THEN 0 ELSE 1 END")
            ->orderBy('created_at', 'desc');

        if ($search !== '') {
            $query->where(function($q) use ($search) {
                $q->where('title', 'ilike', \App\Support\Search\SearchTerm::contains((string) $search))
                    ->orWhere('code', 'ilike', \App\Support\Search\SearchTerm::contains((string) $search))
                    ->orWhere('category', 'ilike', \App\Support\Search\SearchTerm::contains((string) $search));
            });
        }

        if ($category !== '') {
            $query->where('category', $category);
        }

        // Tope de salas por consulta: el lobby no se pagina y una lista enorme solo encarece la página y el cliente.
        $rooms = $query->limit(200)->select(
            'id',
            'code',
            'title',
            'description',
            'category',
            'status',
            'visibility',
            'game_mode_id',
            'max_players',
            'question_count',
            'time_per_question',
            'created_at',
            'entry_fee',
            'entry_currency_id',
            'prize_amount',
            'prize_type',
            'prize_currency_id',
        )->get();

        // ── Contar participantes reales desde trivia_participants ─────────────
        // current_players en trivia_rooms es denormalizado y puede estar desactualizado.
        // La fuente de verdad es trivia_participants (igual que waitingRoom).
        $roomIds = $rooms->pluck('id')->all();
        $participantCounts = [];
        if (! empty($roomIds)) {
            $participantCounts = $pgsql->table('trivia_participants')
                ->whereIn('room_id', $roomIds)
                ->whereNull('deleted_at')
                ->whereNotIn('status', ['abandoned'])
                ->selectRaw('room_id, COUNT(*) as cnt')
                ->groupBy('room_id')
                ->pluck('cnt', 'room_id')
                ->all();
        }

        // ── Resolver símbolos de moneda (cacheados 5 min, ver Currency::symbolsByIds) ──
        $currencyIds = collect($rooms)
            ->flatMap(fn ($r) => array_filter([$r->entry_currency_id, $r->prize_currency_id]))
            ->unique()
            ->values()
            ->all();

        $currencySymbols = \App\Models\Currency::symbolsByIds($currencyIds);

        // El frontend (Lobby.vue) espera 'game_mode' como código legible en
        // minúsculas ('free_for_all'|'teams'|'duel'), no el game_mode_id crudo
        // — se resuelve vía el catálogo (MySQL, cross-conexión con trivia_rooms
        // en Postgres, igual patrón que TriviaRoom::gameModeCode()).
        // El catálogo de modos casi no cambia: se recuerda unos minutos en vez de consultarlo en cada visita al lobby.
        $gameModeIds = collect($rooms)->pluck('game_mode_id')->filter()->unique()->values()->all();
        $gameModeCodes = empty($gameModeIds)
            ? []
            : array_intersect_key(
                Cache::remember('trivia:game-mode-codes', 300, fn () => \App\Models\Games\Common\GameMode\GameMode::query()
                    ->pluck('code', 'id')->map(fn ($code) => strtolower($code))->all()),
                array_flip(array_map('strval', $gameModeIds)),
            );

        $rooms = $rooms->map(function($room) use ($currencySymbols, $participantCounts, $gameModeCodes) {
            return array_merge((array) $room, [
                'current_players' => (int) ($participantCounts[$room->id] ?? 0),
                'entry_currency_symbol' => $room->entry_currency_id
                    ? ($currencySymbols[$room->entry_currency_id] ?? null)
                    : null,
                'prize_currency_symbol' => $room->prize_currency_id
                    ? ($currencySymbols[$room->prize_currency_id] ?? null)
                    : null,
                'game_mode' => $gameModeCodes[$room->game_mode_id] ?? 'free_for_all',
            ]);
        });

        return $rooms;
    }

    private function stats($pgsql, Closure $visibleToUser) : array
    {
        // ── Stats rápidas ─────────────────────────────────────────────────────
        // Un solo recorrido con conteos condicionales (antes eran tres consultas iguales).
        $counts = $pgsql->table('trivia_rooms')->whereNull('deleted_at')->whereIn('status', ['waiting', 'playing'])->where($visibleToUser)
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'waiting') AS waiting, COUNT(*) FILTER (WHERE status = 'playing') AS playing, COUNT(*) AS total")
            ->first();
        $stats = ['waiting' => (int) ($counts->waiting ?? 0), 'playing' => (int) ($counts->playing ?? 0), 'total' => (int) ($counts->total ?? 0)];

        return $stats;
    }
}
