<?php

use App\Support\Scheduling\ScheduledCommandGate;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Schedule;

/*
 * Registra un comando programado aplicando, en orden de prioridad:
 *   1. cron_expression editado desde el panel Jobs/Scheduler (BD), si existe.
 *   2. $fallback (método fijo original: ->everyMinute(), ->hourly(), etc.).
 *
 * $fallback recibe el Event y debe devolverlo, para poder encadenar el
 * método de frecuencia igual que antes cuando no hay override.
 *
 * function_exists() evita "Cannot redeclare function schedule_dynamic()":
 * `php artisan test` puede bootstrapear el kernel de consola más de una vez
 * en el mismo proceso PHP (confirmado reproducible con test-docker.sh,
 * incluso en suites sin relación a este archivo) — sin la guardia, ese
 * segundo require de routes/console.php mata la suite completa con un
 * fatal error antes de imprimir un solo resultado.
 */
if (! function_exists('schedule_dynamic')) {
    function schedule_dynamic(string $command, callable $fallback, string $arguments = '') : Event
    {
        // $arguments se añaden al ejecutar, pero el interruptor y el cron del panel siguen
        // identificándose solo por el nombre del comando.
        $event = Schedule::command(trim($command . ' ' . $arguments))
            ->when(fn () => ScheduledCommandGate::isEnabled($command))
            ->timezone('UTC')
            // En segundo plano: por defecto los comandos de un mismo ciclo corren uno tras otro, y uno colgado
            // (una llamada externa sin respuesta) dejaba sin ejecutarse a todos los demás — incluidos el inicio
            // de sorteos de Bingo y la recuperación de partidas de Trivia.
            ->runInBackground()
            // El candado dura 30 min, no los 1440 por defecto: si el scheduler muere con un comando en curso
            // (un despliegue recrea el contenedor), ese comando no debe quedar bloqueado un día entero.
            ->withoutOverlapping(30)
            ->appendOutputTo(storage_path('logs/schedule.log'));

        $cron = ScheduledCommandGate::cronFor($command);

        return $cron ? $event->cron($cron) : $fallback($event);
    }
}

// Latido del scheduler para el healthcheck de Docker (ops:health scheduler). Va aparte de schedule_dynamic: no debe
// poder desactivarse desde el panel, o el contenedor se marcaría no saludable.
Schedule::command('ops:scheduler-heartbeat')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(5);

schedule_dynamic('check:expired-bingo-rooms', fn (Event $e) => $e->everyMinute());
schedule_dynamic('bingo:start-pending-draws', fn (Event $e) => $e->everyMinute());
schedule_dynamic('bingo:handle-pending-payments-at-start', fn (Event $e) => $e->everyMinute());
schedule_dynamic('bingo:expire-external-links', fn (Event $e) => $e->dailyAt('04:00'));
schedule_dynamic('bingo:audit-network', fn (Event $e) => $e->hourly());
// Reconcilia contadores de salas recientes (las antiguas ya no cambian) y detecta botes negativos o comisiones > 100 %.
schedule_dynamic('bingo:sync-room-metrics', fn (Event $e) => $e->dailyAt('03:30'), '--days=3');
schedule_dynamic('bingo:audit-prize-pool-shares', fn (Event $e) => $e->dailyAt('03:45'));
schedule_dynamic('validate:transactions', fn (Event $e) => $e->everyFiveMinutes());
schedule_dynamic('bingo:retry-failed-prize-payouts', fn (Event $e) => $e->everyFiveMinutes());
schedule_dynamic('bingo:retry-failed-refunds', fn (Event $e) => $e->everyFiveMinutes());
schedule_dynamic('generate:bingo-rooms', fn (Event $e) => $e->hourly());
schedule_dynamic('handle:exchange-rates', fn (Event $e) => $e->hourly());
schedule_dynamic('exchange-rates:alerts', fn (Event $e) => $e->everyFifteenMinutes());
schedule_dynamic('trivia:start-scheduled-rooms', fn (Event $e) => $e->everyMinute());
schedule_dynamic('trivia:notify-starting-soon', fn (Event $e) => $e->everyMinute());
schedule_dynamic('bingo:notify-starting-soon', fn (Event $e) => $e->everyMinute());
schedule_dynamic('bingo:prune-sale-idempotency', fn (Event $e) => $e->dailyAt('04:30'));
schedule_dynamic('trivia:recover-stuck-games', fn (Event $e) => $e->everyMinute());
schedule_dynamic('stop:sweep', fn (Event $e) => $e->everyMinute());
schedule_dynamic('stop:prune', fn (Event $e) => $e->daily());
schedule_dynamic('trivia:prune', fn (Event $e) => $e->daily());
schedule_dynamic('stop:health', fn (Event $e) => $e->everyFiveMinutes());
schedule_dynamic('trivia:auto-finish-stale-games', fn (Event $e) => $e->everyMinute());
schedule_dynamic('trivia:retry-failed-prize-payouts', fn (Event $e) => $e->everyFiveMinutes());
schedule_dynamic('audit:prune', fn (Event $e) => $e->daily());
schedule_dynamic('sessions:prune', fn (Event $e) => $e->hourly());
schedule_dynamic('logs:prune', fn (Event $e) => $e->daily());
schedule_dynamic('logs:alert-threshold', fn (Event $e) => $e->everyFifteenMinutes());
schedule_dynamic('permissions:expire-specific-grants', fn (Event $e) => $e->everyFiveMinutes());
schedule_dynamic('permissions:notify-expiring-specific-grants', fn (Event $e) => $e->dailyAt('08:00'));
schedule_dynamic('suspensions:expire-temporary', fn (Event $e) => $e->everyFiveMinutes());
schedule_dynamic('trivia:cancel-stale-rooms', fn (Event $e) => $e->everyFiveMinutes());
// Trivia PvP: vence búsquedas, arma mesas pendientes (red de seguridad del job de emparejamiento) y limpia tickets.
schedule_dynamic('trivia:pvp-sweep', fn (Event $e) => $e->everyMinute());
schedule_dynamic('kyc:notify-pending', fn (Event $e) => $e->dailyAt('08:00'));
schedule_dynamic('kyc:prune', fn (Event $e) => $e->dailyAt('03:30'));
schedule_dynamic('notifications:rollup-stats', fn (Event $e) => $e->dailyAt('00:10'));
schedule_dynamic('metrics:snapshot-user-activity', fn (Event $e) => $e->dailyAt('00:20'));
schedule_dynamic('wallet:snapshot-balances', fn (Event $e) => $e->dailyAt('00:05'));
schedule_dynamic('wallet:notify-stale-movements', fn (Event $e) => $e->everyFifteenMinutes());
schedule_dynamic('wallet:send-movements-summary', fn (Event $e) => $e->weeklyOn(1, '08:00'));
schedule_dynamic('wallet:reconcile-balances', fn (Event $e) => $e->everyFifteenMinutes());
schedule_dynamic('delivery:prune', fn (Event $e) => $e->dailyAt('04:10'));
schedule_dynamic('exports:prune', fn (Event $e) => $e->dailyAt('04:20'));
schedule_dynamic('xp:prune', fn (Event $e) => $e->dailyAt('03:50'));
schedule_dynamic('missions:prune', fn (Event $e) => $e->dailyAt('03:40'));
schedule_dynamic('notifications:prune', fn (Event $e) => $e->daily());
schedule_dynamic('marketplace:expire', fn (Event $e) => $e->everyFiveMinutes());
schedule_dynamic('marketplace:reconcile-escrows', fn (Event $e) => $e->everyFiveMinutes());
schedule_dynamic('marketplace:reconcile', fn (Event $e) => $e->everyFifteenMinutes());
schedule_dynamic('marketplace:reconcile-crypto-deposits', fn (Event $e) => $e->everyFifteenMinutes());
schedule_dynamic('payments:watch-orders', fn (Event $e) => $e->everyMinute());
schedule_dynamic('payments:watch-usdt-deposits', fn (Event $e) => $e->everyMinute());
schedule_dynamic('payments:reconcile-orders', fn (Event $e) => $e->everyFifteenMinutes());
