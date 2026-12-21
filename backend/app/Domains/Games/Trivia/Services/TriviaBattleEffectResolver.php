<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Enums\TriviaBattleAbility;
use App\Domains\Games\Trivia\Enums\TriviaBattleEffectType;

/**
 * Resuelve de forma determinista las habilidades lanzadas durante la pregunta N
 * y calcula los efectos con los que cada jugador abre la pregunta N+1.
 *
 * Es una función pura: no lee ni escribe en Redis ni PostgreSQL, y no mira
 * relojes. El resultado depende solo de la entrada, así que dos ataques y una
 * defensa simultáneos dan siempre el mismo resultado sin importar el orden en
 * que lleguen las solicitudes: lo único que ordena es `sequence`, asignado por
 * el servidor.
 *
 * Orden de resolución (fases fijas, dentro de cada fase por `sequence`):
 *  1. Purga   — elimina los efectos negativos que el jugador ya tenía.
 *  2. Escudo  — el jugador queda protegido.
 *  3. Ataques — Reloj y Sabotaje, por orden de llegada. Cada jugador absorbe
 *               como máximo un ataque por pregunta; un golpe que entra le da
 *               inmunidad la pregunta siguiente. Un Escudo bloquea el ataque y
 *               se consume.
 *  4. Estratégicas — Apuesta y Pista (solo sobre uno mismo).
 *
 * La validación de energía, enfriamiento, fase de la pregunta y pertenencia a
 * la partida es de la capa que registra la acción, no de aquí.
 */
final class TriviaBattleEffectResolver
{
    public const OUTCOME_APPLIED = 'applied';
    public const OUTCOME_BLOCKED_BY_IMMUNITY = 'blocked_by_immunity';
    public const OUTCOME_BLOCKED_BY_SHIELD = 'blocked_by_shield';
    public const OUTCOME_CLEANSED = 'cleansed';
    public const OUTCOME_INVALID_TARGET = 'invalid_target';
    public const OUTCOME_NOTHING_TO_CLEANSE = 'nothing_to_cleanse';
    public const OUTCOME_REDUNDANT = 'redundant';

    /**
     * @param int                                                                                         $questionIndex pregunta N en la que se lanzaron las habilidades
     * @param array<string, list<array{type: string, from: int, until: int, source: string, value: int}>> $playerEffects efectos vigentes por jugador (los de todos los jugadores de la partida)
     * @param list<array{sequence: int, actor: string, ability: TriviaBattleAbility, target: ?string}>    $actions       habilidades aceptadas durante la pregunta N
     *
     * @return array{
     *     outcomes: array<int, string>,
     *     effects: array<string, list<array{type: string, from: int, until: int, source: string, value: int}>>
     * }
     */
    public static function resolve(int $questionIndex, array $playerEffects, array $actions) : array
    {
        $next = $questionIndex + 1;

        // Estado de partida: solo lo que sigue vigente al abrir N+1.
        $effects = [];
        foreach ($playerEffects as $playerId => $list) {
            $effects[(string) $playerId] = array_values(array_filter(
                $list,
                fn (array $effect) => $effect['until'] >= $next,
            ));
        }

        usort($actions, fn (array $a, array $b) => $a['sequence'] <=> $b['sequence']);

        $outcomes = [];
        $hitThisRound = []; // jugadores que ya absorbieron un ataque en esta pregunta
        $shielded = [];      // jugadores que ya lanzaron Escudo en esta pregunta

        foreach (self::phases() as $phase) {
            foreach ($actions as $action) {
                if (! in_array($action['ability'], $phase, true)) {
                    continue;
                }

                $actor = (string) $action['actor'];
                if (! array_key_exists($actor, $effects)) {
                    $outcomes[$action['sequence']] = self::OUTCOME_INVALID_TARGET;

                    continue;
                }

                $outcomes[$action['sequence']] = match (true) {
                    $action['ability'] === TriviaBattleAbility::PURGE => self::purge($effects, $actor),
                    $action['ability'] === TriviaBattleAbility::SHIELD => self::shield($effects, $actor, $next, $shielded),
                    $action['ability']->isAttack() => self::attack($effects, $actor, $action['target'] ?? null, $action['ability'], $next, $hitThisRound),
                    default => self::selfBuff($effects, $actor, $action['ability'], $next),
                };
            }
        }

        return ['outcomes' => $outcomes, 'effects' => $effects];
    }

    private static function attack(array &$effects, string $actor, ?string $target, TriviaBattleAbility $ability, int $next, array &$hitThisRound) : string
    {
        if ($target === null || $target === $actor || ! array_key_exists($target, $effects)) {
            return self::OUTCOME_INVALID_TARGET;
        }

        // Un jugador absorbe como máximo un ataque por pregunta.
        if (isset($hitThisRound[$target])) {
            return self::OUTCOME_REDUNDANT;
        }

        if (self::has($effects[$target], TriviaBattleEffectType::IMMUNITY)) {
            return self::OUTCOME_BLOCKED_BY_IMMUNITY;
        }

        if (self::has($effects[$target], TriviaBattleEffectType::SHIELD)) {
            $effects[$target] = self::without($effects[$target], TriviaBattleEffectType::SHIELD);
            $hitThisRound[$target] = true;

            return self::OUTCOME_BLOCKED_BY_SHIELD;
        }

        $hitThisRound[$target] = true;
        $effects[$target][] = self::effect($ability->effectType(), $next, $next, $actor, self::magnitude($ability));
        // Inmunidad la pregunta siguiente a la del golpe: evita el acoso encadenado.
        $effects[$target][] = self::effect(TriviaBattleEffectType::IMMUNITY, $next + 1, $next + 1, $actor);

        return self::OUTCOME_APPLIED;
    }

    /** @return array{type: string, from: int, until: int, source: string, value: int} */
    private static function effect(TriviaBattleEffectType $type, int $from, int $until, string $source, int $value = 0) : array
    {
        return ['type' => $type->value, 'from' => $from, 'until' => $until, 'source' => $source, 'value' => $value];
    }

    private static function has(array $list, TriviaBattleEffectType $type) : bool
    {
        foreach ($list as $effect) {
            if ($effect['type'] === $type->value) {
                return true;
            }
        }

        return false;
    }

    private static function magnitude(TriviaBattleAbility $ability) : int
    {
        return match ($ability) {
            TriviaBattleAbility::TIME_DRAIN => TriviaBattleAbility::TIME_DRAIN_MS,
            TriviaBattleAbility::SABOTAGE => TriviaBattleAbility::SABOTAGE_PERCENT,
            default => 0,
        };
    }

    /**
     * @return list<list<TriviaBattleAbility>>
     */
    private static function phases() : array
    {
        return [
            [TriviaBattleAbility::PURGE],
            [TriviaBattleAbility::SHIELD],
            [TriviaBattleAbility::TIME_DRAIN, TriviaBattleAbility::SABOTAGE],
            [TriviaBattleAbility::BET, TriviaBattleAbility::HINT],
        ];
    }

    private static function purge(array &$effects, string $actor) : string
    {
        $before = count($effects[$actor]);
        $effects[$actor] = array_values(array_filter(
            $effects[$actor],
            fn (array $effect) => ! TriviaBattleEffectType::from($effect['type'])->isNegative(),
        ));

        return count($effects[$actor]) < $before ? self::OUTCOME_CLEANSED : self::OUTCOME_NOTHING_TO_CLEANSE;
    }

    private static function selfBuff(array &$effects, string $actor, TriviaBattleAbility $ability, int $next) : string
    {
        $type = $ability->effectType();

        if (self::has($effects[$actor], $type)) {
            return self::OUTCOME_REDUNDANT;
        }

        $effects[$actor][] = self::effect($type, $next, $next, $actor);

        return self::OUTCOME_APPLIED;
    }

    private static function shield(array &$effects, string $actor, int $next, array &$shielded) : string
    {
        if (isset($shielded[$actor]) || self::has($effects[$actor], TriviaBattleEffectType::SHIELD)) {
            return self::OUTCOME_REDUNDANT;
        }

        $shielded[$actor] = true;
        $effects[$actor][] = self::effect(TriviaBattleEffectType::SHIELD, $next, $next + TriviaBattleAbility::SHIELD_DURATION_QUESTIONS - 1, $actor);

        return self::OUTCOME_APPLIED;
    }

    private static function without(array $list, TriviaBattleEffectType $type) : array
    {
        return array_values(array_filter($list, fn (array $effect) => $effect['type'] !== $type->value));
    }
}
