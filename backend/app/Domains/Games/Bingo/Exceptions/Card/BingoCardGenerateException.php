<?php

namespace App\Domains\Games\Bingo\Exceptions\Card;

use App\Exceptions\Domain\DomainException;

/**
 * Excepciones de dominio del flujo de generación/compra de cartones de Bingo
 * (BingoCardGenerateService).
 *
 * IMPORTANTE:
 * - El dominio expone ERROR CODES, no mensajes humanos. El texto legible se
 *   resuelve en Handler::resolveMessage() (trans('errors.{code}') con
 *   fallback al propio código), y el HTTP status lo declara cada factory
 *   method (ver DomainException::$httpStatus) — antes vivía solo en
 *   Handler::resolveStatusCode(), un mapa centralizado que se desincronizaba
 *   silenciosamente de las clases reales.
 */
final class BingoCardGenerateException extends DomainException
{
    public static function cardGenerationFailed() : self
    {
        return new self('BINGO_CARD_GENERATION_FAILED', 422);
    }

    public static function commerceNotFound() : self
    {
        return new self('BINGO_CARD_COMMERCE_NOT_FOUND', 404);
    }

    /** Ninguna billetera del jugador está en una moneda que la sala acepte (o eligió una que no). */
    public static function currencyNotAllowedInRoom() : self
    {
        return new self('BINGO_CARD_CURRENCY_NOT_ALLOWED', 422);
    }

    public static function currencyNotAvailable() : self
    {
        return new self('BINGO_CARD_CURRENCY_NOT_AVAILABLE', 422);
    }

    public static function customCardMatrixInvalid(int $position, string $error) : self
    {
        return new self('BINGO_CARD_CUSTOM_MATRIX_INVALID', 422, replacements: [
            'position' => $position,
            'error' => $error,
        ]);
    }

    public static function customCardsExceedCount() : self
    {
        return new self('BINGO_CARD_CUSTOM_EXCEEDS_COUNT', 422);
    }

    public static function customCardsExceedEveryXLimit(int $maxAllowed) : self
    {
        return new self('BINGO_CARD_CUSTOM_EXCEED_EVERY_X_LIMIT', 422, replacements: [
            'max' => $maxAllowed,
        ]);
    }

    public static function customCardsNotAllowed() : self
    {
        return new self('BINGO_CARD_CUSTOM_NOT_ALLOWED', 403);
    }

    /**
     * El jugador envió la misma compra (sala, cantidad, cartones y billetera)
     * hace unos segundos — doble clic o reintento de red. Evita cobrarla dos
     * veces. 409.
     */
    public static function duplicatePurchase() : self
    {
        return new self('BINGO_CARD_DUPLICATE_PURCHASE', 409);
    }

    /**
     * El número de comprobante ya respalda otra venta (pendiente o aprobada)
     * de la misma red comercial — un mismo pago no puede cubrir dos ventas.
     */
    public static function duplicateReceipt() : self
    {
        return new self('BINGO_CARD_DUPLICATE_RECEIPT', 409);
    }

    /**
     * La misma venta idéntica (vendedor, sala, comprador, cantidad) llegó dos
     * veces en pocos segundos — doble clic o reintento de red. 409.
     */
    public static function duplicateSubmission() : self
    {
        return new self('BINGO_CARD_DUPLICATE_SUBMISSION', 409);
    }

    /** La misma clave de idempotencia llegó con una venta distinta (otros datos). 422. */
    public static function idempotencyKeyReused() : self
    {
        return new self('BINGO_CARD_IDEMPOTENCY_KEY_REUSED', 422);
    }

    /** La venta llegó sin tasa de cambio válida: no se puede convertir a USD. */
    public static function exchangeRateMissing() : self
    {
        return new self('BINGO_CARD_EXCHANGE_RATE_MISSING', 422);
    }

    /**
     * El Seller, su Subsidiary (si aplica) o su Commerce no están ACTIVE —
     * ver Seller::hasActiveHierarchy(). 409: no es "no encontrado" (404),
     * es un conflicto de estado de negocio válido pero no operable ahora.
     */
    public static function hierarchyNotActive() : self
    {
        return new self('BINGO_CARD_HIERARCHY_NOT_ACTIVE', 409);
    }

    public static function insufficientBalance(float $currentBalance, float $requiredAmount) : self
    {
        return new self('BINGO_CARD_INSUFFICIENT_BALANCE', 422, replacements: [
            'balance' => $currentBalance,
            'required' => $requiredAmount,
        ]);
    }

    public static function invalidExchangeRate() : self
    {
        return new self('BINGO_CARD_INVALID_EXCHANGE_RATE', 422);
    }

    public static function invalidManagerRole() : self
    {
        return new self('BINGO_CARD_INVALID_MANAGER_ROLE', 422);
    }

    public static function noActiveWallet() : self
    {
        return new self('BINGO_CARD_NO_ACTIVE_WALLET', 422);
    }

    /**
     * No se pudo registrar el pago de la venta (comprobante/registro). La
     * venta completa se revierte: sin registro de pago no hay revisión.
     */
    public static function paymentRecordFailed() : self
    {
        return new self('BINGO_CARD_PAYMENT_RECORD_FAILED', 422);
    }

    /**
     * El precio del cartón cambió entre la vista previa del vendedor y el
     * envío (tasa o precio personalizado actualizado). 409: el vendedor debe
     * revisar el nuevo monto antes de cobrar — nunca se registra una venta a
     * un precio distinto del que vio.
     */
    public static function priceChanged(float $expected, float $current) : self
    {
        return new self('BINGO_CARD_PRICE_CHANGED', 409, replacements: [
            'expected' => number_format($expected, 2, ',', '.'),
            'current' => number_format($current, 2, ',', '.'),
        ]);
    }

    /**
     * Las comisiones configuradas (RKE + sala + red + jackpot) suman más que la
     * venta: el bote de premios quedaría en negativo. Se rechaza la venta en vez
     * de registrar un bote sin sentido.
     */
    public static function prizePoolWouldBeNegative() : self
    {
        return new self('BINGO_PRIZE_POOL_NEGATIVE', 422);
    }

    /**
     * Otra compra o inscripción del mismo jugador se está procesando y no terminó a tiempo. Se puede reintentar. 409.
     */
    public static function purchaseInProgress() : self
    {
        return new self('BINGO_CARD_PURCHASE_IN_PROGRESS', 409);
    }

    public static function roomNotAvailable() : self
    {
        return new self('BINGO_CARD_ROOM_NOT_AVAILABLE', 404);
    }

    /**
     * Venta del vendedor fuera de plazo: la sala empieza en menos de
     * $minutes minutos (o no está ACTIVE). Su pago nace PENDING y los
     * cartones no juegan hasta que el comercio lo apruebe, así que vender
     * sobre la hora deja al comprador pagando por una partida que no juega.
     */
    public static function salesClosed(int $minutes) : self
    {
        return new self('BINGO_CARD_SALES_CLOSED', 409, replacements: ['minutes' => $minutes]);
    }

    /**
     * La sala ya inició (status IN_PROGRESS/FINISHED o su unix_date ya pasó —
     * ver BingoRoom::hasStarted()): la venta está cerrada para todos los
     * canales, incluida la compra con billetera del jugador. Un cartón comprado
     * con el sorteo en curso jugaría con fichas ya cantadas.
     */
    public static function salesClosedRoomStarted() : self
    {
        return new self('BINGO_CARD_SALES_CLOSED_ROOM_STARTED', 409);
    }

    /** El jugador está autoexcluido hasta `$until` (Y-m-d). 403. */
    public static function selfExcluded(string $until) : self
    {
        return new self('BINGO_SELF_EXCLUDED', 403, replacements: ['until' => $until]);
    }

    /**
     * Otra venta del mismo vendedor se está registrando y no terminó a tiempo
     * (lock de exposición). Se puede reintentar. 409.
     */
    public static function sellerBusy() : self
    {
        return new self('BINGO_CARD_SELLER_BUSY', 409);
    }

    /**
     * El vendedor acumula demasiado dinero de ventas aún sin revisar por el
     * comercio (config bingo.seller_max_unreviewed_usd). 409.
     */
    public static function sellerExposureExceeded() : self
    {
        return new self('BINGO_CARD_SELLER_EXPOSURE_EXCEEDED', 409);
    }

    public static function sellerNotFound() : self
    {
        return new self('BINGO_CARD_SELLER_NOT_FOUND', 404);
    }

    /** Pidió más cartones especiales que cartones totales. 422. */
    public static function specialCardsExceedCount() : self
    {
        return new self('BINGO_CARD_SPECIAL_EXCEED_COUNT', 422);
    }

    /** Superaría el máximo de cartones especiales por jugador en la sala. 422. */
    public static function specialCardsExceedLimit(int $max) : self
    {
        return new self('BINGO_CARD_SPECIAL_EXCEED_LIMIT', 422, replacements: ['max' => $max]);
    }

    /** La sala no vende cartones especiales. 403. */
    public static function specialCardsNotAllowed() : self
    {
        return new self('BINGO_CARD_SPECIAL_NOT_ALLOWED', 403);
    }

    /** La compra superaría el límite de gasto que el propio jugador se puso. 422. */
    public static function spendingLimitExceeded(string $period, float $limit, float $spent) : self
    {
        return new self('BINGO_SPENDING_LIMIT_EXCEEDED', 422, replacements: [
            'period' => $period,
            'limit' => number_format($limit, 2, '.', ''),
            'spent' => number_format($spent, 2, '.', ''),
        ]);
    }

    public static function unauthorized() : self
    {
        return new self('BINGO_CARD_UNAUTHORIZED', 403);
    }

    public static function unauthorizedRole(string $role) : self
    {
        return new self('BINGO_CARD_UNAUTHORIZED_ROLE', 403);
    }

    public static function unsupportedCommerceRole(string $role) : self
    {
        return new self('BINGO_CARD_UNSUPPORTED_COMMERCE_ROLE', 422);
    }

    public static function unsupportedCommissionRole(string $role) : self
    {
        return new self('BINGO_CARD_UNSUPPORTED_COMMISSION_ROLE', 422);
    }

    public static function unsupportedCurrencyRole(string $role) : self
    {
        return new self('BINGO_CARD_UNSUPPORTED_CURRENCY_ROLE', 422);
    }

    /** Sala VIP: el teléfono del comprador no está en la lista de invitados. */
    public static function vipBuyerNotInvited() : self
    {
        return new self('BINGO_CARD_VIP_BUYER_NOT_INVITED', 403);
    }
}
