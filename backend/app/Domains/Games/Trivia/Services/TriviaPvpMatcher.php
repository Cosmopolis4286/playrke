<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Empareja tickets de Trivia PvP de un mismo bucket (moneda, entrada, tamaño de mesa).
 *
 * Reglas: el más antiguo es el ancla; se le suman los de rating más cercano dentro de una ventana que se amplía con la
 * espera; nunca se juntan dos tickets con la misma red o dispositivo, ni dos jugadores que ya compartieron demasiadas mesas
 * en 24 h (anti-colusión). El grupo se reclama de forma atómica (searching → matching) antes de tocar dinero.
 */
final class TriviaPvpMatcher
{
    /** Anclas que se prueban por pasada: acota el trabajo cuando hay muchos tickets incompatibles entre sí. */
    private const MAX_ANCHORS = 20;
    private const MAX_TICKETS = 300;

    public function __construct(private readonly TriviaPvpTableService $tables)
    {
    }

    /** Arma todas las mesas posibles del bucket. Devuelve cuántas partidas empezaron. */
    public function matchBucket(string $currencyId, float $entry, int $size) : int
    {
        $lock = Cache::lock('trivia:pvp:bucket:' . $currencyId . ':' . number_format($entry, 8, '.', '') . ':' . $size, 60);
        if (! $lock->get()) {
            return 0; // otro proceso ya está armando mesas de este bucket
        }

        $started = 0;

        try {
            for ($i = 0; $i < 10; $i++) {
                $group = $this->claimGroup($currencyId, $entry, $size);
                if ($group === null) {
                    break;
                }
                if ($this->tables->play($group)) {
                    $started++;
                }
            }
        } finally {
            $lock->release();
        }

        return $started;
    }

    /**
     * Arranca el reto si están todos. Entre amigos no se aplican las reglas de red/dispositivo/repetición (juegan juntos
     * a propósito), pero sí el cobro con sus validaciones y el reembolso si algo falla. true si la partida empezó.
     */
    public function matchChallenge(string $code) : bool
    {
        $lock = Cache::lock('trivia:pvp:challenge:' . $code, 60);
        if (! $lock->get()) {
            return false;
        }

        try {
            $db = DB::connection('pgsql_trivia');
            $tickets = $db->table('trivia_pvp_tickets')->where('challenge_code', $code)->where('status', 'searching')->where('expires_at', '>', now())
                ->orderBy('created_at')->orderBy('id')->get()->all();
            if ($tickets === [] || count($tickets) < (int) $tickets[0]->size) {
                return false;
            }

            $group = array_slice($tickets, 0, (int) $tickets[0]->size);
            $ids = array_map(fn ($t) => (string) $t->id, $group);
            if ($db->table('trivia_pvp_tickets')->whereIn('id', $ids)->where('status', 'searching')->update(['status' => 'matching', 'claimed_at' => now()]) !== count($ids)) {
                $db->table('trivia_pvp_tickets')->whereIn('id', $ids)->where('status', 'matching')->whereNull('room_id')->update(['status' => 'searching', 'claimed_at' => null]);

                return false;
            }

            return $this->tables->play($group);
        } finally {
            $lock->release();
        }
    }

    /** Buckets con suficientes tickets abiertos para armar al menos una mesa. @return array<int, array{currency_id: string, entry_fee: string, size: int}> */
    public function readyBuckets() : array
    {
        return DB::connection('pgsql_trivia')->table('trivia_pvp_tickets')
            ->where('status', 'searching')->where('expires_at', '>', now())->whereNull('challenge_code')
            ->groupBy('currency_id', 'entry_fee', 'size')
            ->havingRaw('COUNT(*) >= size')
            ->get(['currency_id', 'entry_fee', 'size'])
            ->map(fn ($r) => ['currency_id' => (string) $r->currency_id, 'entry_fee' => (string) $r->entry_fee, 'size' => (int) $r->size])
            ->all();
    }

    /** Retos por código con todos los jugadores ya dentro. @return list<string> */
    public function readyChallenges() : array
    {
        return DB::connection('pgsql_trivia')->table('trivia_pvp_tickets')
            ->where('status', 'searching')->where('expires_at', '>', now())->whereNotNull('challenge_code')
            ->groupBy('challenge_code')->havingRaw('COUNT(*) >= MAX(size)')
            ->pluck('challenge_code')->map(fn ($c) => (string) $c)->all();
    }

    /**
     * Elige un grupo compatible y lo reclama. null si no hay ninguno.
     *
     * @return array<int, object>|null
     */
    private function claimGroup(string $currencyId, float $entry, int $size) : ?array
    {
        $db = DB::connection('pgsql_trivia');
        $tickets = $db->table('trivia_pvp_tickets')
            ->where('status', 'searching')->where('expires_at', '>', now())
            ->whereNull('challenge_code')->where('currency_id', $currencyId)->where('entry_fee', number_format($entry, 8, '.', ''))->where('size', $size)
            ->orderBy('created_at')->limit(self::MAX_TICKETS)->get()->all();

        if (count($tickets) < $size) {
            return null;
        }

        $together = $this->recentTables(array_map(fn ($t) => (string) $t->user_id, $tickets));
        $cap = (int) config('trivia.pvp.max_repeat_pairing_24h', 3);

        foreach (array_slice($tickets, 0, self::MAX_ANCHORS) as $anchor) {
            $group = $this->groupAround($anchor, $tickets, $size, $together, $cap);
            if ($group === null) {
                continue;
            }

            $ids = array_map(fn ($t) => (string) $t->id, $group);
            $claimed = $db->table('trivia_pvp_tickets')->whereIn('id', $ids)->where('status', 'searching')->update(['status' => 'matching', 'claimed_at' => now()]);

            if ($claimed === count($ids)) {
                return $group;
            }

            // Alguien canceló o venció entre la lectura y la reclamación: se devuelve lo reclamado y se reintenta.
            $db->table('trivia_pvp_tickets')->whereIn('id', $ids)->where('status', 'matching')->whereNull('room_id')->update(['status' => 'searching', 'claimed_at' => null]);

            return $this->claimGroup($currencyId, $entry, $size);
        }

        return null;
    }

    /** @param array<int, object> $group */
    private function conflicts(object $c, array $group, array $together, int $cap) : bool
    {
        foreach ($group as $m) {
            if ($c->ip_hash !== null && $c->ip_hash === $m->ip_hash) {
                return true; // misma red
            }
            if ($c->client_id !== null && $c->client_id === $m->client_id) {
                return true; // mismo dispositivo
            }
            if ($cap > 0 && (($together[(string) $c->user_id][(string) $m->user_id] ?? 0) >= $cap)) {
                return true; // ya jugaron demasiadas veces entre ellos hoy
            }
        }

        return false;
    }

    /**
     * @param array<int, object>                $tickets
     * @param array<string, array<string, int>> $together user → (otro user → mesas compartidas en 24 h)
     *
     * @return array<int, object>|null
     */
    private function groupAround(object $anchor, array $tickets, int $size, array $together, int $cap) : ?array
    {
        $anchorWindow = $this->window($anchor);
        $candidates = array_values(array_filter($tickets, fn ($t) => $t->id !== $anchor->id));
        usort($candidates, fn ($a, $b) => abs($a->rating - $anchor->rating) <=> abs($b->rating - $anchor->rating));

        $group = [$anchor];

        foreach ($candidates as $c) {
            if (count($group) >= $size) {
                break;
            }
            // Rating: vale la ventana más ancha de los dos (el que más espera flexibiliza el emparejamiento).
            if (abs($c->rating - $anchor->rating) > max($anchorWindow, $this->window($c))) {
                continue;
            }
            if ($this->conflicts($c, $group, $together, $cap)) {
                continue;
            }
            $group[] = $c;
        }

        return count($group) === $size ? $group : null;
    }

    /**
     * Mesas PvP que cada par de jugadores compartió en las últimas 24 h (una consulta para todos los candidatos).
     *
     * @param array<int, string> $userIds
     *
     * @return array<string, array<string, int>>
     */
    private function recentTables(array $userIds) : array
    {
        if ((int) config('trivia.pvp.max_repeat_pairing_24h', 3) <= 0) {
            return [];
        }

        $rows = DB::connection('pgsql_trivia')->table('trivia_pvp_tickets')
            ->where('status', 'matched')->where('matched_at', '>=', now()->subDay())->whereNotNull('room_id')
            ->whereIn('room_id', function($q) use ($userIds) : void {
                $q->select('room_id')->from('trivia_pvp_tickets')->where('status', 'matched')
                    ->where('matched_at', '>=', now()->subDay())->whereIn('user_id', $userIds);
            })
            ->get(['room_id', 'user_id']);

        $byRoom = [];
        foreach ($rows as $r) {
            $byRoom[(string) $r->room_id][] = (string) $r->user_id;
        }

        $pairs = [];
        foreach ($byRoom as $users) {
            foreach ($users as $a) {
                foreach ($users as $b) {
                    if ($a !== $b) {
                        $pairs[$a][$b] = ($pairs[$a][$b] ?? 0) + 1;
                    }
                }
            }
        }

        return $pairs;
    }

    /** Ventana de rating aceptada según lo que lleva esperando el ticket. */
    private function window(object $ticket) : int
    {
        $waited = max(0, (int) now()->diffInSeconds($ticket->created_at, true));

        return (int) config('trivia.pvp.rating_window', 200) + intdiv($waited, 10) * (int) config('trivia.pvp.rating_widen_per_10s', 100);
    }
}
