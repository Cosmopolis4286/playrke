<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Exceptions\Battle;

use App\Exceptions\Domain\DomainException;

/**
 * Excepciones de dominio de Trivia Battle (TriviaBattleResourceService).
 *
 * IMPORTANTE:
 * - El dominio expone mensajes humanos directos (no ERROR_CODES) porque
 *   son específicos de este flujo y no se repiten en otro dominio.
 */
final class TriviaBattleException extends DomainException
{
    public static function abilityOnCooldown(string $label, int $questionsLeft) : self
    {
        return new self("{$label} está en enfriamiento: podrás usarla en {$questionsLeft} pregunta(s).", 422);
    }

    public static function alreadyUsedAbility() : self
    {
        return new self('Ya usaste una habilidad en esta pregunta.', 409);
    }

    public static function finalQuestion() : self
    {
        return new self('No se pueden usar habilidades en la última pregunta.', 409);
    }

    public static function insufficientEnergy(int $required, int $available) : self
    {
        return new self("Energía insuficiente: necesitas {$required} y tienes {$available}.", 422);
    }

    public static function invalidAmount() : self
    {
        return new self('La cantidad de energía debe ser mayor que cero.', 422);
    }

    public static function invalidTarget() : self
    {
        return new self('Elige a un rival válido de esta partida.', 422);
    }

    public static function notActive() : self
    {
        return new self('Esta partida no admite habilidades.', 422);
    }

    public static function playerNotInBattle() : self
    {
        return new self('No participas en esta batalla.', 403);
    }

    public static function questionNotOpen() : self
    {
        return new self('La pregunta ya cerró o no es la activa.', 409);
    }

    public static function teammateTarget() : self
    {
        return new self('No puedes atacar a un compañero de equipo.', 422);
    }
}
