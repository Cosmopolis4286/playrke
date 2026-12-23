<?php

namespace App\Domains\Games\Bingo\Exceptions\Room;

use App\Exceptions\Domain\DomainException;

/**
 * Excepciones de dominio relacionadas al agregado Bingo Room
 * en el contexto Admin.
 *
 * Estas excepciones representan reglas de negocio violadas
 * o estados inválidos del comercio.
 *
 * IMPORTANTE:
 * - El dominio expone ERROR CODES, no mensajes humanos. Los métodos con
 *   datos dinámicos (ej. minCardsNotReached()) pasan placeholders vía el
 *   4º argumento de DomainException — Handler::resolveMessage() los
 *   inyecta en la traducción con sintaxis `:nombre` (ver lang/*\/errors.php).
 */
final class BingoRoomException extends DomainException
{
    /** No se pudo generar un código de acceso único (casi imposible). */
    public static function accessCodeUnavailable() : self
    {
        return new self('BINGO_ROOM_ACCESS_CODE_UNAVAILABLE', 503);
    }

    /**
     * El usuario no es el creador de la sala ni tiene rol admin/superadmin.
     */
    public static function activationForbidden() : self
    {
        return new self('BINGO_ROOM_ACTIVATION_FORBIDDEN', 403);
    }

    /**
     * La sala no está en un estado válido para ser activada manualmente.
     */
    public static function activationInvalidState() : self
    {
        return new self('BINGO_ROOM_ACTIVATION_INVALID_STATE', 409);
    }

    /**
     * Intento de activación manual sobre una sala con horario programado.
     */
    public static function activationNotAllowed() : self
    {
        return new self('BINGO_ROOM_ACTIVATION_NOT_ALLOWED', 422);
    }

    /**
     * La sala de bingo ya se encuentra eliminada.
     */
    public static function alreadyDeleted() : self
    {
        return new self('BINGO_ROOM_ALREADY_DELETED', 409);
    }

    /**
     * La compra solicitada excedería el tope de cartones configurado para la
     * sala (max_cards_to_start) — ver BingoRoomCardCapacityGuard.
     */
    public static function cardLimitExceeded(int $remaining, int $requested) : static
    {
        if ($remaining > 0) {
            return new self('BINGO_ROOM_CARD_LIMIT_PARTIAL', 409, replacements: [
                'remaining' => $remaining,
                'requested' => $requested,
            ]);
        }

        return new self('BINGO_ROOM_CARD_LIMIT_EXHAUSTED', 409);
    }

    /**
     * Fallo genérico en la creación de la sala de bingo.
     */
    public static function creationFailed() : self
    {
        return new self('BINGO_ROOM_CREATION_FAILED', 422);
    }

    /**
     * Intento de quitar de "monedas permitidas" una moneda que ya tiene
     * cartones vendidos en la sala (dejaría ventas existentes huérfanas).
     */
    public static function currencyRemovalWithSalesNotAllowed(string $currencyLabels) : self
    {
        return new self('BINGO_ROOM_CURRENCY_REMOVAL_WITH_SALES_NOT_ALLOWED', 409, replacements: [
            'currencies' => $currencyLabels,
        ]);
    }

    /**
     * Fallo genérico en la eliminación lógica de la sala de bingo.
     */
    public static function deleteFailed() : self
    {
        return new self('BINGO_ROOM_DELETE_FAILED', 422);
    }

    /**
     * Intento de eliminación física de una sala con historial de actividad
     * (jugadores, cartones vendidos o bote acumulado) — el hard delete
     * cascadea hacia tablas financieras (premios, pagos, comisiones,
     * reembolsos) y destruiría esa evidencia de forma irreversible.
     */
    public static function destroyNotAllowed() : self
    {
        return new self('BINGO_ROOM_DESTROY_NOT_ALLOWED', 409);
    }

    public static function expiredRoomStatusLocked() : self
    {
        return new self('BINGO_ROOM_EXPIRED_STATUS_LOCKED', 409);
    }

    /**
     * Con cartones ya vendidos no se puede cambiar lo que el jugador "compró":
     * bote, rondas y premios, seriales, variante ni precio del cartón.
     *
     * @param string[] $fields etiquetas legibles de los campos que se intentó cambiar
     */
    public static function fieldsLockedBySales(array $fields) : self
    {
        return new self('BINGO_ROOM_FIELDS_LOCKED_BY_SALES', 409, replacements: [
            'fields' => implode(', ', $fields),
        ]);
    }

    public static function invalidGameMode() : self
    {
        return new self('BINGO_ROOM_INVALID_GAME_MODE', 422);
    }

    public static function invalidPrizePoolType() : self
    {
        return new self('BINGO_ROOM_INVALID_PRIZE_POOL_TYPE', 422);
    }

    public static function invalidRoomType() : self
    {
        return new self('BINGO_ROOM_INVALID_ROOM_TYPE', 422);
    }

    /**
     * Intento de cambiar el estado de una sala de bingo eliminada.
     */
    public static function invalidStatusChange() : self
    {
        return new self('BINGO_ROOM_INVALID_STATUS_CHANGE', 409);
    }

    /** Ese jugador o teléfono ya está en la lista de invitados. */
    public static function invitationAlreadyExists() : self
    {
        return new self('BINGO_ROOM_INVITATION_ALREADY_EXISTS', 409);
    }

    /** El teléfono no tiene suficientes dígitos para identificar al invitado. */
    public static function invitationInvalidPhone() : self
    {
        return new self('BINGO_ROOM_INVITATION_INVALID_PHONE', 422);
    }

    /** La lista de invitados solo aplica a salas VIP. */
    public static function invitationsOnlyForVip() : self
    {
        return new self('BINGO_ROOM_INVITATIONS_ONLY_VIP', 422);
    }

    /** No existe un jugador registrado con ese usuario o email. */
    public static function invitedPlayerNotFound() : self
    {
        return new self('BINGO_ROOM_INVITED_PLAYER_NOT_FOUND', 404);
    }

    /**
     * La sala tiene configurada una cantidad mínima de cartones a vender
     * y aún no se ha alcanzado, por lo que el sorteo no puede iniciar.
     */
    public static function minCardsNotReached(int $required, int $current) : self
    {
        return new self('BINGO_ROOM_MIN_CARDS_NOT_REACHED', 422, replacements: [
            'required' => $required,
            'current' => $current,
        ]);
    }

    public static function minPlayersNotReached(int $required, int $current) : self
    {
        return new self('BINGO_ROOM_MIN_PLAYERS_NOT_REACHED', 422, replacements: [
            'required' => $required,
            'current' => $current,
        ]);
    }

    /**
     * El comercio no existe o no pertenece al contexto actual.
     */
    public static function notFound() : self
    {
        return new self('BINGO_ROOM_NOT_FOUND', 404);
    }

    /** Demasiados intentos fallidos de código/contraseña (por jugador o por sala). */
    public static function privateAccessLocked() : self
    {
        return new self('BINGO_ROOM_PRIVATE_ACCESS_LOCKED', 429);
    }

    /** Sala privada sin código o sin contraseña: nadie podría entrar. */
    public static function privateRoomMissingCredentials() : self
    {
        return new self('BINGO_ROOM_PRIVATE_MISSING_CREDENTIALS', 409);
    }

    /**
     * Intento de comprar/generar cartones en una sala privada sin haber
     * verificado antes el código de acceso y la contraseña.
     */
    public static function privateRoomNotVerified() : self
    {
        return new self('BINGO_ROOM_PRIVATE_NOT_VERIFIED', 403);
    }

    public static function roomFull() : static
    {
        return new static('BINGO_ROOM_FULL', 409);
    }

    public static function roomHasPlayers() : self
    {
        return new self('BINGO_ROOM_HAS_PLAYERS', 409);
    }

    /**
     * Intento de editar una sala cuyo sorteo ya inició o terminó
     * (IN_PROGRESS, FINISHED, CANCELLED) — a partir de ahí puede haber
     * premios entregados que se perderían al reconstruir las rondas.
     */
    /**
     * Sala restringida (VIP sin invitación, DEMO) — se responde como "no
     * encontrada" para no revelar que la sala existe.
     */
    public static function roomNotAccessible() : self
    {
        return new self('BINGO_ROOM_NOT_ACCESSIBLE', 404);
    }

    public static function roomNotEditableStatus() : self
    {
        return new self('BINGO_ROOM_NOT_EDITABLE_STATUS', 409);
    }

    /**
     * La fecha/hora indicada para programar el inicio no es válida (pasada o muy próxima).
     */
    public static function scheduleStartInvalidDate() : self
    {
        return new self('BINGO_ROOM_SCHEDULE_START_INVALID_DATE', 422);
    }

    /**
     * Fallo genérico en la actualización de la sala de bingo.
     */
    public static function updateFailed() : self
    {
        return new self('BINGO_ROOM_UPDATE_FAILED', 422);
    }

    /** Anular sorteo: ya hay premios registrados; se resuelven uno a uno en "Premios por resolver". */
    public static function voidDrawHasPrizes() : self
    {
        return new self('BINGO_ROOM_VOID_DRAW_HAS_PRIZES', 409);
    }

    /** Anular sorteo: la sala no tiene un sorteo iniciado (para eso está "cancelar"). */
    public static function voidDrawNotStarted() : self
    {
        return new self('BINGO_ROOM_VOID_DRAW_NOT_STARTED', 409);
    }

    /** Presentador: la sala no es en vivo (draw_pacing != HOST). */
    public static function notHostPaced() : self
    {
        return new self('BINGO_ROOM_NOT_HOST_PACED', 409);
    }

    /** Presentador: solo el anfitrión de la sala (o un admin) puede dirigir el sorteo. */
    public static function notPresenter() : self
    {
        return new self('BINGO_ROOM_NOT_PRESENTER', 403);
    }

    /** Presentador: el sorteo está en pausa; hay que reanudarlo antes de pedir bolas. */
    public static function presenterPaused() : self
    {
        return new self('BINGO_ROOM_PRESENTER_PAUSED', 409);
    }

    /** Presentador: la sala no está activa/en curso (terminada, cancelada o aún sin abrir). */
    public static function presenterRoomNotLive() : self
    {
        return new self('BINGO_ROOM_PRESENTER_ROOM_NOT_LIVE', 409);
    }

    /** Presentador: la bola está fuera del rango de la variante de la sala. */
    public static function presenterInvalidBall() : self
    {
        return new self('BINGO_ROOM_PRESENTER_INVALID_BALL', 422);
    }

    /** Presentador: esa bola ya salió en esta ronda. */
    public static function presenterBallAlreadyDrawn() : self
    {
        return new self('BINGO_ROOM_PRESENTER_BALL_ALREADY_DRAWN', 409);
    }

    /** Presentador: ya hay una bola pendiente de emitirse; espera a que salga. */
    public static function presenterBallPending() : self
    {
        return new self('BINGO_ROOM_PRESENTER_BALL_PENDING', 409);
    }

    /** Presentador: no hay una bola que deshacer o ya hay un ganador en la ronda. */
    public static function presenterNothingToUndo() : self
    {
        return new self('BINGO_ROOM_PRESENTER_NOTHING_TO_UNDO', 409);
    }

    /** Presentador: la transmisión debe ser un enlace de YouTube, Twitch o Vimeo. */
    public static function presenterInvalidStream() : self
    {
        return new self('BINGO_ROOM_PRESENTER_INVALID_STREAM', 422);
    }
}
