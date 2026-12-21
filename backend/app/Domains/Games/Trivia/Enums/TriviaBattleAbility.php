<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Enums;

/**
 * Habilidades de Trivia Battle (MVP). Costos y enfriamientos están aquí, en un
 * único lugar, para poder balancearlos sin tocar la lógica. El enfriamiento se
 * mide en preguntas, no en segundos, para que sea determinista.
 */
enum TriviaBattleAbility : string
{
    /** Porcentaje que Apuesta descuenta si la respuesta falla. */
    public const BET_FAIL_PENALTY_PERCENT = 10;
    /** Plazo mínimo (ms) que deja Reloj, por debajo del cual no se recorta. */
    public const MIN_TIME_LIMIT_MS = 6000;
    /** Porcentaje que Sabotaje descuenta de la respuesta correcta. */
    public const SABOTAGE_PERCENT = 30;

    /** Preguntas que dura un Escudo sin consumirse. */
    public const SHIELD_DURATION_QUESTIONS = 2;
    /** Milisegundos que resta Reloj; el aplicador respeta un mínimo de plazo. */
    public const TIME_DRAIN_MS = 4000;

    public function cooldownQuestions() : int
    {
        return match ($this) {
            self::TIME_DRAIN, self::SABOTAGE, self::PURGE => 2,
            self::SHIELD, self::BET, self::HINT => 3,
        };
    }

    public function cost() : int
    {
        return match ($this) {
            self::PURGE => 20,
            self::SHIELD, self::HINT => 25,
            self::TIME_DRAIN, self::BET => 30,
            self::SABOTAGE => 35,
        };
    }

    /** Efecto que deja la habilidad; null si no deja ninguno (Purga). */
    public function effectType() : ?TriviaBattleEffectType
    {
        return match ($this) {
            self::TIME_DRAIN => TriviaBattleEffectType::TIME_DRAIN,
            self::SABOTAGE => TriviaBattleEffectType::SABOTAGE,
            self::SHIELD => TriviaBattleEffectType::SHIELD,
            self::BET => TriviaBattleEffectType::DOUBLE_POINTS,
            self::HINT => TriviaBattleEffectType::HINT,
            self::PURGE => null,
        };
    }

    public function isAttack() : bool
    {
        return $this === self::TIME_DRAIN || $this === self::SABOTAGE;
    }

    public function label() : string
    {
        return match ($this) {
            self::TIME_DRAIN => 'Reloj',
            self::SABOTAGE => 'Sabotaje',
            self::SHIELD => 'Escudo',
            self::PURGE => 'Purga',
            self::BET => 'Apuesta',
            self::HINT => 'Pista',
        };
    }

    /** Solo los ataques necesitan un objetivo (el rival). */
    public function requiresTarget() : bool
    {
        return $this->isAttack();
    }
    /** Apuesta: la próxima respuesta correcta vale el doble. */
    case BET = 'bet';
    /** Pista: oculta dos opciones incorrectas en la próxima pregunta. */
    case HINT = 'hint';
    /** Purga: elimina los efectos negativos activos. */
    case PURGE = 'purge';
    /** Sabotaje: la próxima respuesta correcta del rival vale menos. */
    case SABOTAGE = 'sabotage';
    /** Escudo: bloquea el próximo ataque recibido. */
    case SHIELD = 'shield';
    /** Reloj: el rival tiene menos tiempo en su próxima pregunta. */
    case TIME_DRAIN = 'time_drain';
}
