<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Exceptions\Battle\TriviaBattleException;
use App\Models\BaseModel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Energía de Trivia Battle: ganar y gastar de forma atómica e idempotente.
 *
 * PostgreSQL es la fuente de verdad. Cada gasto:
 *  1. bloquea la fila de la partida y luego la del jugador (siempre en ese
 *     orden, para no producir interbloqueos),
 *  2. comprueba que no exista ya un evento con la misma clave de idempotencia
 *     (una repetición devuelve el resultado original sin volver a cobrar),
 *  3. descuenta la energía y registra el evento en trivia_game_events con un
 *     `sequence` monótono por partida asignado por el servidor.
 *
 * No decide qué habilidad se puede usar ni cuándo: eso es de la capa de
 * habilidades. Aquí solo se protege el saldo.
 */
final class TriviaBattleResourceService
{
    public const EVENT_ENERGY_GAINED = 'battle_energy_gained';
    public const EVENT_ENERGY_SPENT = 'battle_energy_spent';
    public const MAX_ENERGY = 100;

    public function energyOf(string $gameId, string $playerId) : int
    {
        return (int) DB::connection('pgsql_trivia')->table('trivia_battle_players')
            ->where('game_id', $gameId)
            ->where('player_id', $playerId)
            ->value('energy');
    }

    /** Crea (si falta) el estado de batalla del jugador. Idempotente. */
    public function ensurePlayer(string $gameId, string $playerId) : void
    {
        DB::connection('pgsql_trivia')->table('trivia_battle_players')->insertOrIgnore([
            'id' => BaseModel::generateSnowflakeId(),
            'game_id' => $gameId,
            'player_id' => $playerId,
            'energy' => 0,
            'cooldowns' => '{}',
            'effects' => '[]',
            'version' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Suma energía (con tope MAX_ENERGY) y devuelve el saldo resultante.
     * Con `$idempotencyKey` una repetición no vuelve a sumar.
     *
     * @return array{energy: int, gained: int, replayed: bool}
     */
    public function grantEnergy(string $gameId, string $playerId, int $amount, string $reason, ?string $idempotencyKey = null) : array
    {
        if ($amount <= 0) {
            throw TriviaBattleException::invalidAmount();
        }

        return $this->mutate(
            $gameId,
            $playerId,
            self::EVENT_ENERGY_GAINED,
            $idempotencyKey,
            ['reason' => $reason],
            fn (int $energy) : int => min(self::MAX_ENERGY, $energy + $amount),
        );
    }

    /**
     * Descuenta `$cost` de energía. Falla sin cambios si no alcanza. Con la
     * misma `$idempotencyKey` devuelve el resultado original (replayed=true).
     *
     * @param array<string, mixed> $context datos para la auditoría (habilidad, pregunta, objetivo...)
     *
     * @return array{energy: int, spent: int, replayed: bool}
     */
    public function spendEnergy(string $gameId, string $playerId, int $cost, string $idempotencyKey, array $context = []) : array
    {
        if ($cost <= 0) {
            throw TriviaBattleException::invalidAmount();
        }

        $result = $this->mutate(
            $gameId,
            $playerId,
            self::EVENT_ENERGY_SPENT,
            $idempotencyKey,
            $context + ['cost' => $cost],
            function(int $energy) use ($cost) : int {
                if ($energy < $cost) {
                    throw TriviaBattleException::insufficientEnergy($cost, $energy);
                }

                return $energy - $cost;
            },
        );

        return ['energy' => $result['energy'], 'spent' => $cost, 'replayed' => $result['replayed']];
    }

    /**
     * @param callable(int): int $apply nuevo saldo a partir del actual (puede lanzar)
     *
     * @return array{energy: int, gained: int, replayed: bool}
     */
    private function mutate(string $gameId, string $playerId, string $eventType, ?string $idempotencyKey, array $payload, callable $apply) : array
    {
        $pgsql = DB::connection('pgsql_trivia');

        return $pgsql->transaction(function() use ($pgsql, $gameId, $playerId, $eventType, $idempotencyKey, $payload, $apply) : array {
            // 1) Partida primero: serializa la asignación de `sequence`.
            $game = $pgsql->table('trivia_games')->where('id', $gameId)->lockForUpdate()->first(['id']);
            if (! $game) {
                throw TriviaBattleException::playerNotInBattle();
            }

            // 2) Jugador después.
            $state = $pgsql->table('trivia_battle_players')
                ->where('game_id', $gameId)
                ->where('player_id', $playerId)
                ->lockForUpdate()
                ->first();

            if (! $state) {
                throw TriviaBattleException::playerNotInBattle();
            }

            if ($idempotencyKey !== null) {
                $previous = $pgsql->table('trivia_game_events')
                    ->where('game_id', $gameId)
                    ->where('player_id', $playerId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first(['payload']);

                if ($previous) {
                    $stored = json_decode((string) $previous->payload, true) ?: [];

                    return [
                        'energy' => (int) ($stored['energy_after'] ?? $state->energy),
                        'gained' => (int) ($stored['gained'] ?? 0),
                        'replayed' => true,
                    ];
                }
            }

            $before = (int) $state->energy;
            $after = $apply($before);
            $sequence = (int) $pgsql->table('trivia_game_events')->where('game_id', $gameId)->max('sequence') + 1;

            try {
                // Savepoint: una violación del índice único (carrera improbable
                // por el bloqueo) no debe abortar la transacción entera.
                $pgsql->transaction(fn () => $pgsql->table('trivia_game_events')->insert([
                    'id' => BaseModel::generateSnowflakeId(),
                    'game_id' => $gameId,
                    'type' => $eventType,
                    'player_id' => $playerId,
                    'source' => 'server',
                    'idempotency_key' => $idempotencyKey,
                    'payload' => json_encode($payload + [
                        'energy_before' => $before,
                        'energy_after' => $after,
                        'gained' => max(0, $after - $before),
                    ]),
                    'sequence' => $sequence,
                    'occurred_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            } catch (QueryException $e) {
                if ((string) ($e->errorInfo[0] ?? '') === '23505') {
                    return ['energy' => $before, 'gained' => 0, 'replayed' => true];
                }

                throw $e;
            }

            $pgsql->table('trivia_battle_players')
                ->where('game_id', $gameId)
                ->where('player_id', $playerId)
                ->update([
                    'energy' => $after,
                    'version' => $state->version + 1,
                    'updated_at' => now(),
                ]);

            return ['energy' => $after, 'gained' => max(0, $after - $before), 'replayed' => false];
        });
    }
}
