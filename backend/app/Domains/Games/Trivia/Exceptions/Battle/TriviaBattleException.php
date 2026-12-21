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
    public static function insufficientEnergy(int $required, int $available) : self
    {
        return new self("Energía insuficiente: necesitas {$required} y tienes {$available}.", 422);
    }

    public static function invalidAmount() : self
    {
        return new self('La cantidad de energía debe ser mayor que cero.', 422);
    }

    public static function playerNotInBattle() : self
    {
        return new self('No participas en esta batalla.', 403);
    }
}
