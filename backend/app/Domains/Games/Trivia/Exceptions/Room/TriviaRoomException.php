<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Exceptions\Room;

use App\Exceptions\Domain\DomainException;

/**
 * Excepciones de dominio relacionadas a la sala de Trivia
 * (RoomService, JoinRoomAction, StartGameAction).
 *
 * Cubren la unión de jugadores, capacidad, equipos, cobro de la tarifa de
 * entrada y las validaciones previas a iniciar el juego.
 *
 * IMPORTANTE:
 * - El dominio expone mensajes humanos directos (no ERROR_CODES) porque
 *   son específicos de este flujo y no se repiten en otro dominio.
 */
final class TriviaRoomException extends DomainException
{
    /**
     * Trivia Battle está desactivado en este entorno.
     */
    public static function battleDisabled() : self
    {
        return new self('Trivia Battle no está disponible todavía.', 422);
    }

    /**
     * Saldo insuficiente en la wallet elegida para cubrir la tarifa de
     * entrada de la sala.
     */
    /**
     * Trivia Battle aún no admite cuota de entrada ni premios en dinero.
     */
    public static function battleMustBeFree() : self
    {
        return new self('Las salas Battle son gratuitas: no pueden tener cuota de entrada, premio ni aporte de sponsor.', 422);
    }

    /** La partida ya está en curso (o empezó justo ahora): la sala no se puede cerrar. 409. */
    public static function closeWhilePlaying() : self
    {
        return new self('No se puede cerrar una sala mientras la partida está en curso. Espera a que finalice.', 409);
    }

    /**
     * Solo se puede modificar la configuración de una sala mientras está
     * en estado 'waiting' — evita reconstruir una partida ya iniciada.
     */
    /**
     * Hay jugadores inscritos y la edición cambiaría lo que aceptaron al pagar.
     *
     * @param string[] $changed
     */
    public static function economyLockedWithPlayers(int $enrolled, array $changed) : self
    {
        return new self(sprintf(
            'Ya hay %d jugador(es) inscrito(s): no se puede cambiar %s. Para cambiarlo, cierra la sala (se reembolsa a todos) y crea otra.',
            $enrolled,
            implode(', ', $changed),
        ), 409);
    }

    /**
     * El anfitrión de una sala no puede jugarla: organiza el concurso y podría quedarse con el premio.
     */
    public static function hostCannotPlay() : self
    {
        return new self('El anfitrión de la sala no puede participar como jugador.', 403);
    }

    public static function insufficientBalance(string $symbol, float $chargeAmount) : self
    {
        return new self("Saldo insuficiente. Se requieren {$symbol} {$chargeAmount}.", 422);
    }

    /**
     * Al crear una sala: pide más preguntas de las que hay activas en el banco.
     */
    public static function insufficientQuestions(int $available, int $required) : self
    {
        return new self("El banco tiene {$available} pregunta(s) activa(s) y la sala pide {$required}. Agrega preguntas o baja la cantidad.", 422);
    }

    public static function invalidAccessCode() : self
    {
        return new self('Código de sala no válido.', 403);
    }

    public static function invalidNickname() : self
    {
        return new self('El nickname debe tener entre 2 y 30 caracteres', 422);
    }

    /** Otra inscripción o compra del mismo jugador se está procesando; puede reintentar en unos segundos. */
    public static function joinInProgress() : self
    {
        return new self('Tienes otra compra o inscripción en proceso. Espera unos segundos y vuelve a intentarlo.', 409);
    }

    public static function maxPlayersBelowEnrolled(int $enrolled) : self
    {
        return new self("El máximo de jugadores no puede ser menor que los {$enrolled} ya inscritos.", 422);
    }

    /**
     * El jugador no tiene ninguna wallet activa para pagar la entrada de
     * una sala sin moneda específica configurada (requiere conversión).
     */
    public static function noActiveWallet() : self
    {
        return new self('No tienes una billetera activa para pagar la entrada de esta sala.', 422);
    }

    public static function noPlayersRegistered() : self
    {
        return new self('No hay jugadores registrados en la sala.', 422);
    }

    public static function notEditableWhileActive() : self
    {
        return new self('No se puede modificar una sala activa', 409);
    }

    /**
     * No hay jugadores registrados en la sala al intentar iniciar el juego.
     */
    /**
     * La sala no alcanza el mínimo de jugadores para iniciar.
     */
    public static function notEnoughPlayers(int $required, int $current) : self
    {
        return new self("Se necesitan al menos {$required} jugadores para iniciar esta sala (hay {$current}).", 422);
    }

    /**
     * La sala ya no está en estado 'waiting' al intentar iniciar el juego
     * (ya inició, se canceló o se cerró).
     */
    public static function notInWaitingState(string $currentStatus) : self
    {
        return new self("La sala ya no está en espera (estado: {$currentStatus}).", 409);
    }

    /**
     * La sala no admite nuevas inscripciones en su estado actual
     * (ver RoomDTO::isJoinable()).
     */
    public static function notJoinable() : self
    {
        return new self('No se puede unir a esta sala', 409);
    }

    /**
     * El jugador no tiene una wallet activa en ninguna de las monedas
     * aceptadas por la tarifa de entrada configurada (fee_by_currency).
     */
    public static function noWalletForRequiredCurrency(string $symbols) : self
    {
        return new self("No tienes una billetera en la moneda requerida para esta sala ({$symbols}).", 422);
    }

    /**
     * La sala alcanzó su límite máximo de jugadores.
     */
    public static function roomFull() : self
    {
        return new self('La sala está llena', 409);
    }

    /**
     * El nickname no cumple la longitud mínima/máxima requerida.
     */
    public static function roomNotPrivate() : self
    {
        return new self('Solo las salas privadas tienen código de acceso.', 422);
    }

    /**
     * El jugador está autoexcluido: no puede inscribirse en salas de pago hasta `$until` (Y-m-d).
     */
    public static function selfExcluded(string $until, float $amountUsd = 0.0) : self
    {
        return new self(
            "Estás autoexcluido del juego hasta el {$until}. Puedes consultar tus límites en Juego responsable.",
            403,
            replacements: ['gaming' => ['reason' => 'self_excluded', 'period' => null, 'amount_usd' => $amountUsd]],
        );
    }

    /**
     * La inscripción superaría el límite de gasto que el propio jugador se puso.
     */
    public static function spendingLimitExceeded(string $period, float $limit, float $spent, float $amountUsd = 0.0) : self
    {
        $label = ['daily' => 'diario', 'weekly' => 'semanal', 'monthly' => 'mensual'][$period] ?? $period;

        return new self(sprintf(
            'Esta inscripción supera tu límite de gasto %s de $%s USD (llevas $%s USD en ese periodo). Ajusta tus límites en Juego responsable.',
            $label,
            number_format($limit, 2, '.', ''),
            number_format($spent, 2, '.', ''),
        ), 422, replacements: ['gaming' => ['reason' => 'limit_exceeded', 'period' => $period, 'amount_usd' => $amountUsd]]);
    }

    /**
     * Quien solicita iniciar el juego no es el anfitrión de la sala
     * (inicio manual — el inicio automático del sistema no pasa por aquí).
     */
    public static function startForbidden() : self
    {
        return new self('Solo el anfitrión puede iniciar el juego.', 403);
    }

    /**
     * El equipo indicado ya alcanzó su capacidad máxima de jugadores.
     */
    public static function teamFull() : self
    {
        return new self('El equipo seleccionado está lleno', 409);
    }

    /**
     * El equipo indicado no existe en la sala.
     */
    public static function teamNotFound() : self
    {
        return new self('El equipo seleccionado no existe en esta sala', 404);
    }

    public static function tooManyCodeAttempts(int $minutes) : self
    {
        return new self("Demasiados intentos con códigos inválidos. Inténtalo de nuevo en {$minutes} min.", 429);
    }
}
