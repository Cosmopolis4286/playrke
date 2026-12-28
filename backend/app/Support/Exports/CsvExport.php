<?php

namespace App\Support\Exports;

use App\Models\ExportLog;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Punto único de todas las exportaciones CSV: límite de frecuencia por usuario, BOM UTF-8 (Excel respeta las tildes),
 * cabeceras uniformes, tope de filas, fórmulas neutralizadas y registro (quién, qué, filas, duración).
 */
final class CsvExport
{
    public const THROTTLED_COUNTER = 'exports:throttled:';

    /**
     * @param  callable(CsvWriter): void  $write
     */
    public static function download(Request $request, string $type, callable $write, ?string $filename = null) : StreamedResponse
    {
        self::guard($request, $type);

        $userId = $request->user()?->id;
        $filterKeys = self::filterKeys($request);
        $name = ($filename ?? $type) . '-' . now()->format('Y-m-d-His') . '.csv';
        $max = (int) config('exports.max_rows', 100000);

        return response()->streamDownload(function() use ($write, $type, $userId, $filterKeys, $max) {
            $started = microtime(true);
            $status = ExportLog::STATUS_COMPLETED;
            $error = null;
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            $csv = new CsvWriter($handle, $max);

            try {
                $write($csv);
            } catch (ExportRowLimitReached) {
                $csv->truncationNote();
                $status = ExportLog::STATUS_TRUNCATED;
            } catch (\Throwable $e) {
                $status = ExportLog::STATUS_FAILED;
                $error = mb_substr($e->getMessage(), 0, 250);
                throw $e;
            } finally {
                fclose($handle);
                ExportLog::record([
                    'user_id' => $userId, 'type' => $type, 'status' => $status, 'row_count' => $csv->count(),
                    'duration_ms' => (int) round((microtime(true) - $started) * 1000), 'filter_keys' => $filterKeys,
                    'error' => $error, 'finished_at' => now(),
                ]);
            }
        }, $name, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Límite de frecuencia por usuario (compartido por todos los exports). Lanza 429 al pasarse. */
    public static function guard(Request $request, string $type) : void
    {
        $key = 'export:' . ($request->user()?->id ?? $request->ip());
        $minute = Limit::perMinute((int) config('exports.per_minute', 5));
        $hour = Limit::perHour((int) config('exports.per_hour', 40));

        foreach ([[$key . ':m', $minute->maxAttempts, 60], [$key . ':h', $hour->maxAttempts, 3600]] as [$k, $max, $decay]) {
            if (RateLimiter::tooManyAttempts($k, $max)) {
                self::countThrottled();
                throw new ThrottleRequestsException('Demasiadas exportaciones. Espera ' . RateLimiter::availableIn($k) . ' s e inténtalo de nuevo.', null, ['Retry-After' => RateLimiter::availableIn($k)]);
            }
        }

        RateLimiter::hit($key . ':m', 60);
        RateLimiter::hit($key . ':h', 3600);
    }

    /** Nombres de los filtros usados (nunca sus valores: pueden ser búsquedas con datos personales). */
    public static function filterKeys(Request $request) : array
    {
        return array_values(array_filter(array_keys($request->query()), fn ($k) => is_string($k) && $request->query($k) !== null && $request->query($k) !== ''));
    }

    private static function countThrottled() : void
    {
        try {
            $key = self::THROTTLED_COUNTER . now()->format('Y-m-d');
            Cache::add($key, 0, now()->addDays(35));
            Cache::increment($key);
        } catch (\Throwable) {
            // las métricas nunca bloquean
        }
    }
}
