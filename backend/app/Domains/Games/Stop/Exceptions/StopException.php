<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Exceptions;

use App\Exceptions\Domain\DomainException;

/**
 * Excepciones de dominio de Stop. El mensaje es un ERROR_CODE que se traduce en
 * lang/{locale}/errors.php (es y en); lo verifica `check:domain-error-translations`.
 */
final class StopException extends DomainException
{
    public static function accountTooNew() : self
    {
        return new self('STOP_ACCOUNT_TOO_NEW', 403);
    }

    public static function alreadyInGame() : self
    {
        return new self('STOP_ALREADY_IN_GAME', 409);
    }

    public static function alreadyStopped() : self
    {
        return new self('STOP_ALREADY_STOPPED', 409);
    }

    public static function cannotInviteSelf() : self
    {
        return new self('STOP_CANNOT_INVITE_SELF', 422);
    }

    public static function cannotRemoveHost() : self
    {
        return new self('STOP_CANNOT_REMOVE_HOST', 422);
    }

    public static function cannotReport() : self
    {
        return new self('STOP_CANNOT_REPORT', 422);
    }

    public static function cannotVote() : self
    {
        return new self('STOP_CANNOT_VOTE', 403);
    }

    public static function categoryNotInRound() : self
    {
        return new self('STOP_CATEGORY_NOT_IN_ROUND', 422);
    }

    public static function gameNotJoinable() : self
    {
        return new self('STOP_GAME_NOT_JOINABLE', 409);
    }

    public static function gameNotPlaying() : self
    {
        return new self('STOP_GAME_NOT_PLAYING', 409);
    }

    public static function hostAccountTooNew() : self
    {
        return new self('STOP_HOST_ACCOUNT_TOO_NEW', 403);
    }

    public static function hostEmailUnverified() : self
    {
        return new self('STOP_HOST_EMAIL_UNVERIFIED', 403);
    }

    public static function incompleteAnswers() : self
    {
        return new self('STOP_INCOMPLETE_ANSWERS', 422);
    }

    public static function invalidAnswers() : self
    {
        return new self('STOP_INVALID_ANSWERS', 422);
    }

    public static function invalidCategorySelection() : self
    {
        return new self('STOP_INVALID_CATEGORY_SELECTION', 422);
    }

    public static function invitationDeclined() : self
    {
        return new self('STOP_INVITATION_DECLINED', 409);
    }

    public static function invitationNotFound() : self
    {
        return new self('STOP_INVITATION_NOT_FOUND', 404);
    }

    public static function inviteeNotFound() : self
    {
        return new self('STOP_INVITEE_NOT_FOUND', 404);
    }

    public static function kickNotAvailable() : self
    {
        return new self('STOP_KICK_NOT_AVAILABLE', 409);
    }

    public static function notEnoughCategories() : self
    {
        return new self('STOP_NOT_ENOUGH_CATEGORIES', 422);
    }

    public static function notEnoughPlayers(int $min) : self
    {
        return new self('STOP_NOT_ENOUGH_PLAYERS', 422, null, ['min' => $min]);
    }

    public static function notHost() : self
    {
        return new self('STOP_NOT_HOST', 403);
    }

    /** No es el anfitrión: 403 si juega en la partida; 404 si es un extraño (ver notInGame). */
    public static function notHostFor(bool $isPlayer) : self
    {
        return $isPlayer ? self::notHost() : self::notInGame();
    }

    /**
     * Quien no participa recibe 404, igual que si la partida no existiera: un 403 confirmaría que el id existe (las salas
     * privadas no se pueden sondear por id).
     */
    public static function notInGame() : self
    {
        return new self('STOP_NOT_IN_GAME', 404);
    }

    public static function notYetClosable() : self
    {
        return new self('STOP_NOT_YET_CLOSABLE', 409);
    }

    public static function playerLeft() : self
    {
        return new self('STOP_PLAYER_LEFT', 403);
    }

    public static function rematchNotAvailable() : self
    {
        return new self('STOP_REMATCH_NOT_AVAILABLE', 409);
    }

    public static function removedFromRoom() : self
    {
        return new self('STOP_REMOVED_FROM_ROOM', 403);
    }

    public static function roomAlreadyClosed() : self
    {
        return new self('STOP_ROOM_ALREADY_CLOSED', 409);
    }

    public static function roomCreationNotAllowed() : self
    {
        return new self('STOP_ROOM_CREATION_NOT_ALLOWED', 403);
    }

    public static function roomFull() : self
    {
        return new self('STOP_ROOM_FULL', 409);
    }

    public static function roomNotFound() : self
    {
        return new self('STOP_ROOM_NOT_FOUND', 404);
    }

    public static function roundNotAccepting() : self
    {
        return new self('STOP_ROUND_NOT_ACCEPTING', 409);
    }

    public static function stopTooEarly(int $seconds) : self
    {
        return new self('STOP_TOO_EARLY', 422, null, ['seconds' => $seconds]);
    }

    public static function titleNotAllowed() : self
    {
        return new self('STOP_TITLE_NOT_ALLOWED', 422);
    }

    public static function tooManyInvitations() : self
    {
        return new self('STOP_TOO_MANY_INVITATIONS', 429);
    }

    public static function tooManyInvitationsToday() : self
    {
        return new self('STOP_TOO_MANY_INVITATIONS_TODAY', 429);
    }

    public static function tooManyOpenRooms() : self
    {
        return new self('STOP_TOO_MANY_OPEN_ROOMS', 429);
    }

    public static function tooManyReports() : self
    {
        return new self('STOP_TOO_MANY_REPORTS', 429);
    }

    public static function tooManyRoomsToday() : self
    {
        return new self('STOP_TOO_MANY_ROOMS_TODAY', 429);
    }

    public static function voteLimitReached() : self
    {
        return new self('STOP_VOTE_LIMIT_REACHED', 429);
    }

    public static function wordNotPending() : self
    {
        return new self('STOP_WORD_NOT_PENDING', 409);
    }
}
