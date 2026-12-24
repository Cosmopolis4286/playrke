<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Salud de Stop en este momento: partidas vivas, rondas o partidas atascadas, retraso al
 * cerrar rondas, cola de jobs y cola de moderación. Devuelve alertas listas para leer
 * (`stop:health` las registra como críticas para que el monitoreo las vea).
 */
final class StopHealth
{
    private const LATENCY_SAMPLE = 500;
    private const LATENCY_WINDOW_MINUTES = 60;

    /**
     * @return array{live: array<string, int>, stuck: array<string, int>, close_latency: array<string, mixed>, queue: array<string, mixed>, pending_words: array<string, array{pending: int, cap: int}>, alerts: list<string>}
     */
    public function snapshot(?CarbonInterface $now = null) : array
    {
        $now ??= now();
        $stuckAfter = (int) config('stop.health.stuck_seconds');

        $report = [
            'live' => $this->live(),
            'stuck' => $this->stuck($now, $stuckAfter),
            'close_latency' => $this->closeLatency($now),
            'queue' => $this->queue(),
            'pending_words' => $this->pendingWords(),
        ];
        $report['alerts'] = $this->alerts($report, $stuckAfter);

        return $report;
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return list<string>
     */
    private function alerts(array $r, int $stuckAfter) : array
    {
        $alerts = [];
        if ($r['stuck']['rounds_not_closed'] > 0) {
            $alerts[] = "{$r['stuck']['rounds_not_closed']} ronda(s) sin cerrar pasados {$stuckAfter} s de su vencimiento: ¿corre el worker y stop:sweep?";
        }
        if ($r['stuck']['games_not_advancing'] > 0) {
            $alerts[] = "{$r['stuck']['games_not_advancing']} partida(s) sin avanzar tras la revisión.";
        }
        if ($r['stuck']['waiting_rooms_not_cancelled'] > 0) {
            $alerts[] = "{$r['stuck']['waiting_rooms_not_cancelled']} sala(s) en espera pasaron su tiempo y no se cancelaron: ¿corre stop:sweep?";
        }

        $p95 = $r['close_latency']['p95_seconds'];
        $limit = (int) config('stop.health.close_latency_p95_seconds');
        if ($p95 !== null && $p95 > $limit) {
            $alerts[] = "El cierre de rondas tarda p95 = {$p95} s (límite {$limit} s): la cola de jobs va con retraso.";
        }

        $size = $r['queue']['size'];
        if ($size !== null && $size > (int) config('stop.health.queue_backlog')) {
            $alerts[] = "La cola «{$r['queue']['name']}» tiene {$size} jobs pendientes.";
        }

        foreach ($r['pending_words'] as $locale => $w) {
            if ($w['cap'] > 0 && $w['pending'] >= (int) floor($w['cap'] * 0.9)) {
                $alerts[] = "Cola de moderación casi llena en «{$locale}»: {$w['pending']} de {$w['cap']}.";
            }
        }

        return $alerts;
    }

    /**
     * Segundos entre el vencimiento de la ronda (reloj o margen tras ¡STOP!) y su cierre real.
     *
     * @return array{samples: int, avg_seconds: ?float, p95_seconds: ?float, max_seconds: ?float}
     */
    private function closeLatency(CarbonInterface $now) : array
    {
        $delays = StopRound::query()->where('status', StopRoundStatus::CLOSED->value)
            ->where('closed_at', '>=', $now->copy()->subMinutes(self::LATENCY_WINDOW_MINUTES))
            ->orderByDesc('closed_at')->limit(self::LATENCY_SAMPLE)
            ->get(['status', 'ends_at', 'stopped_at', 'grace_ends_at', 'closed_at'])
            ->map(fn (StopRound $r) => max(0, (float) ($r->closed_at->getPreciseTimestamp(3) - ($r->stopped_at ? $r->grace_ends_at : $r->ends_at)->getPreciseTimestamp(3)) / 1000))
            ->sort()->values();

        if ($delays->isEmpty()) {
            return ['samples' => 0, 'avg_seconds' => null, 'p95_seconds' => null, 'max_seconds' => null];
        }

        return [
            'samples' => $delays->count(),
            'avg_seconds' => round($delays->avg(), 2),
            'p95_seconds' => round($delays[(int) max(0, ceil($delays->count() * 0.95) - 1)], 2),
            'max_seconds' => round($delays->last(), 2),
        ];
    }

    /** @return array<string, int> */
    private function live() : array
    {
        $playing = StopGame::query()->where('status', StopGameStatus::PLAYING->value);

        return [
            'playing_games' => (clone $playing)->count(),
            'players_in_play' => StopPlayer::query()->whereIn('game_id', (clone $playing)->select('id'))->count(),
            'waiting_rooms' => StopGame::query()->where('status', StopGameStatus::WAITING->value)->count(),
        ];
    }

    /** @return array<string, array{pending: int, cap: int}> */
    private function pendingWords() : array
    {
        $cap = (int) config('stop.moderation.max_pending_words');
        $out = [];
        foreach ((array) config('stop.locales') as $locale) {
            $out[(string) $locale] = ['pending' => StopWord::query()->where(['locale' => $locale, 'status' => 'pending'])->count(), 'cap' => $cap];
        }

        return $out;
    }

    /** @return array{name: string, size: ?int} Tamaño de la cola de los jobs (null si el driver no lo informa). */
    private function queue() : array
    {
        $name = (string) (config('stop.queue') ?: 'default');

        try {
            $size = Queue::size($name);
        } catch (Throwable) {
            $size = null;
        }

        return ['name' => $name, 'size' => $size];
    }

    /** @return array<string, int> */
    private function stuck(CarbonInterface $now, int $stuckAfter) : array
    {
        $limit = $now->copy()->subSeconds($stuckAfter);

        $rounds = StopRound::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', StopRoundStatus::OPEN->value)->where('ends_at', '<', $limit))
                ->orWhere(fn ($q) => $q->where('status', StopRoundStatus::STOPPED->value)->where('grace_ends_at', '<', $limit)))
            ->count();

        // Partida en juego cuya última ronda lleva cerrada más que la revisión más la holgura.
        $advanceLimit = $now->copy()->subSeconds((int) config('stop.reveal_seconds') + $stuckAfter);
        $games = StopGame::query()->where('status', StopGameStatus::PLAYING->value)
            ->whereIn('id', StopRound::query()->where('status', StopRoundStatus::CLOSED->value)->where('closed_at', '<', $advanceLimit)->select('game_id'))
            ->get(['id', 'current_round'])
            ->filter(fn (StopGame $g) => StopRound::query()->where(['game_id' => $g->id, 'number' => $g->current_round, 'status' => StopRoundStatus::CLOSED->value])
                ->where('closed_at', '<', $advanceLimit)->exists())
            ->count();

        $waiting = StopGame::query()->where('status', StopGameStatus::WAITING->value)
            ->where('created_at', '<', $now->copy()->subMinutes((int) config('stop.waiting_ttl_minutes') + 5))->count();

        return ['rounds_not_closed' => $rounds, 'games_not_advancing' => $games, 'waiting_rooms_not_cancelled' => $waiting];
    }
}
