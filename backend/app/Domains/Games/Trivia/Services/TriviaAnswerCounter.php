<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Contador barato de respuestas por pregunta, para decidir el cierre anticipado ("ya respondieron todos") sin consultar
 * la base en cada respuesta: con 1000 jugadores eran miles de consultas pesadas en los pocos segundos de cada pregunta.
 *
 * Es solo una compuerta: el cierre anticipado sigue confirmándose con la consulta exacta cuando el contador llega al
 * total. Si el contador se pierde (Redis reiniciado) se queda corto y la pregunta cierra por tiempo, nunca antes.
 */
final class TriviaAnswerCounter
{
    private const COUNT_TTL = 900;

    /** Vigencia del total de jugadores activos en caché: un abandono tarda a lo sumo esto en reflejarse. */
    private const EXPECTED_TTL = 15;

    public static function count(string $gameId, string $questionId) : ?int
    {
        $value = Cache::get(self::countKey($gameId, $questionId));

        return $value === null ? null : (int) $value;
    }

    public static function expectedPlayers(string $gameId) : ?int
    {
        $value = Cache::get(self::expectedKey($gameId));

        return $value === null ? null : (int) $value;
    }

    /** Suma una respuesta recién guardada (solo tras un insert confirmado: la restricción única evita duplicados). */
    public static function record(string $gameId, string $questionId) : ?int
    {
        $key = self::countKey($gameId, $questionId);
        Cache::add($key, 0, self::COUNT_TTL);
        $count = Cache::increment($key);

        return is_int($count) ? $count : null;
    }

    public static function rememberExpectedPlayers(string $gameId, int $players) : void
    {
        Cache::put(self::expectedKey($gameId), $players, self::EXPECTED_TTL);
    }

    /** ¿Seguro que aún faltan respuestas? Si no hay datos en caché responde false: que decida la consulta exacta. */
    public static function surelyMissing(string $gameId, string $questionId) : bool
    {
        $count = self::count($gameId, $questionId);
        $expected = self::expectedPlayers($gameId);

        return $count !== null && $expected !== null && $count < $expected;
    }

    private static function countKey(string $gameId, string $questionId) : string
    {
        return "trivia:game:{$gameId}:answered:{$questionId}";
    }

    private static function expectedKey(string $gameId) : string
    {
        return "trivia:game:{$gameId}:active-players";
    }
}
