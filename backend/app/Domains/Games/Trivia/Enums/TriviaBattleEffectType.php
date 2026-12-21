<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Enums;

/**
 * Efectos que una habilidad de Trivia Battle deja sobre un jugador.
 */
enum TriviaBattleEffectType : string
{
    /** Efectos que una Purga puede eliminar. */
    public function isNegative() : bool
    {
        return match ($this) {
            self::SABOTAGE, self::TIME_DRAIN => true,
            default => false,
        };
    }
    /** Próxima respuesta correcta vale el doble (Apuesta). */
    case DOUBLE_POINTS = 'double_points';
    /** Opciones ocultas en la próxima pregunta (Pista). */
    case HINT = 'hint';
    /** Inmunidad tras recibir un ataque: no se puede volver a atacar. */
    case IMMUNITY = 'immunity';
    /** Penalización de puntos en la próxima respuesta correcta (Sabotaje). */
    case SABOTAGE = 'sabotage';
    /** Bloquea el próximo ataque recibido (Escudo). */
    case SHIELD = 'shield';
    /** Tiempo reducido en la próxima pregunta (Reloj). */
    case TIME_DRAIN = 'time_drain';
}
