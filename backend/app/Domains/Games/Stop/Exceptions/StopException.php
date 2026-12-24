<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Exceptions;

use App\Exceptions\Domain\DomainException;

/**
 * Excepciones de dominio de Stop. Como en Trivia Battle, exponen mensajes
 * humanos directos (específicos de este flujo, no se repiten en otro dominio).
 */
final class StopException extends DomainException
{
    public static function accountTooNew() : self
    {
        return new self('Tu cuenta es demasiado nueva para votar palabras. Inténtalo más adelante.', 403);
    }

    public static function alreadyStopped() : self
    {
        return new self('Otro jugador ya pulsó ¡STOP! en esta ronda.', 409);
    }

    public static function cannotVote() : self
    {
        return new self('No puedes votar esa palabra: solo votan los jugadores que la vieron en una ronda ya cerrada, y no su autor.', 403);
    }

    public static function categoryNotInRound() : self
    {
        return new self('Esa categoría no pertenece a esta ronda.', 422);
    }

    public static function gameNotJoinable() : self
    {
        return new self('La partida ya empezó o terminó: no se puede entrar.', 409);
    }

    public static function gameNotPlaying() : self
    {
        return new self('La partida no está en juego.', 409);
    }

    public static function incompleteAnswers() : self
    {
        return new self('Completa todas las categorías antes de pulsar ¡STOP!.', 422);
    }

    public static function notEnoughCategories() : self
    {
        return new self('No hay suficientes categorías activas para armar la ronda.', 422);
    }

    public static function notEnoughPlayers(int $min) : self
    {
        return new self("Se necesitan al menos {$min} jugadores para empezar.", 422);
    }

    public static function notInGame() : self
    {
        return new self('No participas en esta partida.', 403);
    }

    public static function notYetClosable() : self
    {
        return new self('La ronda aún está en curso.', 409);
    }

    public static function roomFull() : self
    {
        return new self('La sala está llena.', 409);
    }

    public static function roundNotAccepting() : self
    {
        return new self('La ronda no admite más respuestas.', 409);
    }

    public static function voteLimitReached() : self
    {
        return new self('Has alcanzado el límite diario de votos.', 429);
    }

    public static function wordNotPending() : self
    {
        return new self('Esa palabra ya fue decidida.', 409);
    }
}
