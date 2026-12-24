<?php

declare(strict_types=1);

namespace App\Support\Ops;

/**
 * Latidos en archivos locales para los healthchecks de Docker: un contenedor "healthy" solo prueba que el proceso
 * existe, no que el worker o el scheduler sigan trabajando. Cada contenedor tiene su propio archivo.
 */
final class Heartbeat
{
    public static function scheduler() : ?int
    {
        $data = self::read('scheduler.json');

        return is_array($data) && isset($data['at']) ? (int) $data['at'] : null;
    }

    public static function schedulerBeat(?int $now = null) : void
    {
        self::write('scheduler.json', ['at' => $now ?? time()]);
    }

    /** @return array{at: int, busy_since: int|null}|null */
    public static function worker() : ?array
    {
        $data = self::read('worker.json');

        return is_array($data) && isset($data['at']) ? ['at' => (int) $data['at'], 'busy_since' => isset($data['busy_since']) ? (int) $data['busy_since'] : null] : null;
    }

    /** El worker empezó un trabajo; mientras dure no habrá latidos de ciclo. */
    public static function workerBusy(?int $now = null) : void
    {
        $now ??= time();
        self::write('worker.json', ['at' => $now, 'busy_since' => $now]);
    }

    /** El worker está vivo y esperando trabajo (cada vuelta de su ciclo). */
    public static function workerIdle(?int $now = null) : void
    {
        self::write('worker.json', ['at' => $now ?? time(), 'busy_since' => null]);
    }

    private static function path(string $file) : string
    {
        return storage_path('framework/health/' . $file);
    }

    private static function read(string $file) : mixed
    {
        $path = self::path($file);

        if (! is_file($path)) {
            return null;
        }

        return json_decode((string) @file_get_contents($path), true);
    }

    private static function write(string $file, array $data) : void
    {
        $path = self::path($file);

        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }

        @file_put_contents($path, json_encode($data), LOCK_EX);
    }
}
