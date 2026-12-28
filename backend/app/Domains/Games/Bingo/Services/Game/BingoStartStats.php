<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Retraso real entre la hora programada de una sala y su primera ficha: contadores diarios (solo números). */
final class BingoStartStats
{
    public const KINDS = ['starts', 'delay_sum', 'delay_max', 'over_15s', 'over_60s'];

    public static function get(string $kind, string $date) : int
    {
        return (int) Cache::get(self::key($kind, $date), 0);
    }

    public static function record(BingoRoom $room) : void
    {
        try {
            $scheduled = (int) ($room->config?->unix_date ?? 0);
            if ($scheduled <= 0) {
                return;
            }

            $delay = max(0, time() - $scheduled);
            self::bump('starts', 1);
            self::bump('delay_sum', $delay);
            if ($delay > 15) {
                self::bump('over_15s', 1);
            }
            if ($delay > 60) {
                self::bump('over_60s', 1);
            }

            $maxKey = self::key('delay_max', now()->format('Y-m-d'));
            if ($delay > (int) Cache::get($maxKey, 0)) {
                Cache::put($maxKey, $delay, now()->addDays(35));
            }

            if ($delay > (int) config('bingo.start_delay_alert_seconds', 30)) {
                Log::error('[Bingo] Sala iniciada con retraso', [
                    'room_id' => (string) $room->id,
                    'delay_seconds' => $delay,
                    'draw_workers' => (int) config('bingo.draw_workers'),
                    'hint' => 'Revisa bingo:draw-capacity: puede faltar un worker de bingo-draw.',
                ]);
            }
        } catch (Throwable) {
            // las métricas nunca bloquean un sorteo
        }
    }

    private static function bump(string $kind, int $by) : void
    {
        $key = self::key($kind, now()->format('Y-m-d'));
        Cache::add($key, 0, now()->addDays(35));
        Cache::increment($key, $by);
    }

    private static function key(string $kind, string $date) : string
    {
        return "bingo_start:{$kind}:{$date}";
    }
}
