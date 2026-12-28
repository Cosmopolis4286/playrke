<?php

namespace App\Domains\Games\Bingo\Services\Card\Generate;

use App\Domains\Games\Bingo\Events\BingoCardSold;
use App\Domains\Games\Bingo\Exceptions\Card\BingoCardGenerateException;
use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\CardPrice\BingoCardPrice;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Card\BingoCardPriceCalculator;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use App\Domains\Wallet\Services\WalletService;
use App\Models\Game;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Compra de cartones por el propio jugador (billetera): precio y opciones por sala, validaciones, cobro, cartones
 * especiales/personalizados y avisos. Extraído de BingoCardGenerateService, que conserva la venta del punto de venta.
 */
class BingoPlayerCardPurchaseService
{
    private const MAX_CUSTOM_CARD_SURCHARGE_PCT = 5.0;

    public function __construct(
        private readonly \App\Services\Security\UserContextService $userContext,
        private readonly \App\Contracts\CurrencyRepositoryInterface $currencies,
        private readonly BingoCardPriceCalculator $priceCalculator,
        private readonly \App\Domains\Wallet\Contracts\WalletRepositoryInterface $walletRepository,
        private readonly WalletService $walletService,
        private readonly \App\Domains\Games\Bingo\Services\Card\BingoCardGenerationService $cardGenerationService,
        private readonly \App\Services\ExchangeRate\CurrencyExchangeRateService $currencyExchangeRate,
        private readonly \App\Domains\Games\Bingo\Services\Room\BingoRoomCrudService $bingoRoomCrud,
        private readonly \App\Services\NotificationService $notificationService,
    ) {
    }

    /**
     * Notifica al comprador (canal privado `bingo.player.{userId}`) su nuevo total de
     * cartones en la sala, junto con el precio/moneda vigentes, para que el frontend
     * actualice sin recargar la página.
     */
    public function broadcastPlayerCardsUpdated(string $roomId, int|string $userId, float $cardPrice, string $currencySymbol) : void
    {
        $totalCards = \App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser::where('room_id', $roomId)
            ->where('user_id', $userId)
            ->value('cards_purchased');

        if ($totalCards === null) {
            return;
        }

        // El frontend usa hashed_id en rooms[].id — el payload debe usar el mismo valor
        // para que la búsqueda findIndex(r => r.id === payload.room_id) encuentre la sala.
        $room = \App\Domains\Games\Bingo\Models\Room\BingoRoom::select('id')->find($roomId);
        $hashedRoomId = $room?->hashed_id ?? $roomId;

        try {
            broadcast(new \App\Domains\Games\Bingo\Events\BingoPlayerRoomCardsUpdated(
                userId: (string) $userId,
                roomId: $hashedRoomId,
                cardCount: (int) $totalCards,
                cardPrice: $cardPrice,
                currencySymbol: $currencySymbol,
            ));
        } catch (Throwable $e) {
            Log::warning('BingoPlayerRoomCardsUpdated: no se pudo emitir tras la compra', ['room_id' => $roomId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Recarga la sala con sus métricas frescas tras una compra de cartones y emite el
     * broadcast `BingoRoomUpdated` (canal público de la sala). Devuelve la sala fresca
     * para que el caller pueda usar su prize_pool actualizado en la respuesta HTTP.
     *
     * Se llama siempre fuera de la transacción de compra, para garantizar que el commit
     * ya ocurrió y los datos emitidos por WebSocket coinciden con lo persistido.
     */
    public function broadcastRoomUpdated(string $roomId, bool $toOthers = false) : ?BingoRoom
    {
        $fresh = BingoRoom::select('id', 'prize_pool', 'total_players', 'total_cards')
            ->with('config:id,room_id,card_price_usd')
            ->find($roomId);

        if (! $fresh) {
            Log::warning('BingoRoomUpdated: No se encontró la sala fresca tras la compra', ['room_id' => $roomId]);

            return null;
        }

        // hashed_id es el ID que el frontend usa en rooms[].id (listSellableRooms / game-rooms).
        // El canal y el payload deben usar el mismo valor para que patchRoom() encuentre la sala.
        $event = new \App\Domains\Games\Bingo\Events\BingoRoomUpdated(
            roomId: $fresh->hashed_id,
            prizePool: (float) $fresh->prize_pool,
            totalPlayers: (int) $fresh->total_players,
            cardPriceUsd: (float) ($fresh->config?->card_price_usd ?? 0),
            totalCards: (int) $fresh->total_cards,
            numericRoomId: (string) $fresh->id,
        );

        // Best-effort: la compra ya está cobrada y confirmada; si el tiempo real falla, el cliente igual recibe el
        // resultado por HTTP (antes el error se propagaba y el jugador veía un 500 tras haber pagado).
        try {
            $toOthers ? broadcast($event)->toOthers() : broadcast($event);
        } catch (Throwable $e) {
            Log::warning('BingoRoomUpdated: no se pudo emitir tras la compra', ['room_id' => $roomId, 'error' => $e->getMessage()]);
        }

        return $fresh;
    }

    /**
     * Cuenta cuántas de las `$matrices` (cartones personalizados) tienen su única
     * casilla libre en una posición distinta a la fija de la variante — es decir,
     * cuántas efectivamente movieron la libre (mover es opcional, aunque la sala
     * lo permita, el jugador puede dejarla en su sitio de siempre).
     *
     * @param array<int, array<string, array<int, int|null>>> $matrices
     */
    public function countMovedFreeSpaceCards(string $variant, array $matrices) : int
    {
        $columns = BingoVariant::columns($variant);
        $count = 0;

        foreach ($matrices as $matrix) {
            foreach ($columns as $col) {
                $freeRowInMatrix = array_search(null, $matrix[$col['label']] ?? [], true);
                if ($freeRowInMatrix === false) {
                    continue;
                }
                if ($col['freeRow'] !== $freeRowInMatrix) {
                    $count++;
                }

                break; // ya se encontró el único null del cartón
            }
        }

        return $count;
    }

    public function executePlayerBuy(string $roomId, int $cardCount, ?array $customMatrices, ?string $currencyId, ?float $expectedCardPrice, int $specialCount) : array
    {
        $userId = $this->userContext->resolveUserId();

        if (! $this->userContext->userHasRole('player')) {
            throw BingoCardGenerateException::unauthorized();
        }

        $room = BingoRoom::with('config')->findOrFail($roomId);

        // Acceso según el tipo de sala (privada verificada, VIP invitado, DEMO
        // cerrada…) — no alcanza con que la sala no aparezca en el listado.
        $this->bingoRoomCrud->assertPlayerCanAccessRoom($room);

        // Venta cerrada en cuanto la sala inicia (IN_PROGRESS o unix_date ya
        // pasada): un cartón comprado con el sorteo en curso jugaría con fichas
        // ya cantadas. Fail-fast antes de calcular precios; generateCards()
        // vuelve a verificarlo dentro de la transacción.
        if ($room->hasStarted()) {
            throw BingoCardGenerateException::salesClosedRoomStarted();
        }

        $variant = $room->config?->game_variant ?? BingoVariant::BINGO_75;

        $customCount = $customMatrices !== null ? count($customMatrices) : 0;
        $movedFreeSpaceCount = 0;

        if ($customCount > 0) {
            if (! $room->config?->allow_custom_card) {
                throw BingoCardGenerateException::customCardsNotAllowed();
            }

            if ($customCount > $cardCount) {
                throw BingoCardGenerateException::customCardsExceedCount();
            }

            if ($room->config->custom_card_mode === 'every_x') {
                $everyX = (int) ($room->config->custom_card_every_x ?? 0);
                $maxAllowed = $this->maxCustomCardsAllowed($everyX, $cardCount);
                if ($customCount > $maxAllowed) {
                    throw BingoCardGenerateException::customCardsExceedEveryXLimit($maxAllowed);
                }
            }

            $allowMoveFreeSpace = $room->config?->move_free_space_mode !== null
                && $variant === BingoVariant::BINGO_75;

            foreach ($customMatrices as $i => $matrix) {
                $error = BingoVariant::validateCustomMatrix($variant, $matrix, $allowMoveFreeSpace);
                if ($error !== null) {
                    throw BingoCardGenerateException::customCardMatrixInvalid($i + 1, $error);
                }
            }

            // Cuántos de los cartones personalizados efectivamente movieron la libre
            // (su único null está fuera de la posición fija de la variante). Solo estos
            // pagan el recargo de move_free_space_mode — mover la libre es opcional
            // incluso cuando la sala lo permite.
            if ($allowMoveFreeSpace) {
                $movedFreeSpaceCount = $this->countMovedFreeSpaceCards($variant, $customMatrices);
            }
        }

        if ($specialCount > 0) {
            if (! $room->config?->allow_special_card) {
                throw BingoCardGenerateException::specialCardsNotAllowed();
            }

            if ($specialCount > $cardCount) {
                throw BingoCardGenerateException::specialCardsExceedCount();
            }

            // Máximo por jugador en la sala (suma lo que ya compró).
            $maxSpecial = (int) ($room->config->max_special_cards ?? 0);
            $alreadySpecial = BingoCard::query()
                ->where('room_id', $roomId)
                ->where('creator_user_id', $userId)
                ->where('is_special', true)
                ->count();
            if ($maxSpecial > 0 && $alreadySpecial + $specialCount > $maxSpecial) {
                throw BingoCardGenerateException::specialCardsExceedLimit($maxSpecial);
            }
        }

        // Obtener precio para jugador, en la moneda con la que va a pagar
        $priceInfo = $this->getPlayerCardPrice($roomId, $userId, $currencyId);
        $basePrice = $priceInfo['card_price'];

        // Precio que el jugador vio al confirmar (opcional): si la tasa o el precio
        // cambiaron desde entonces no se le cobra un monto distinto sin avisarle.
        // Sin el dato (clientes antiguos) se cobra el precio vigente, como antes.
        if ($expectedCardPrice !== null && abs($expectedCardPrice - (float) $basePrice) > 0.005) {
            throw BingoCardGenerateException::priceChanged($expectedCardPrice, (float) $basePrice);
        }

        // Precio de cartones personalizados según la modalidad configurada en la sala
        // (custom_card_mode). Solo aplica a cartones con matrices enviadas (los sin
        // matriz se generan al azar → siempre precio base).
        $regularCount = $cardCount - $customCount;

        $customTotal = $customCount > 0
            ? $this->resolveCustomCardsTotal($room, $basePrice, $customCount, $movedFreeSpaceCount, $priceInfo['card_price_usd'])
            : 0.0;

        // Recargo del cartón especial: sobre el precio base de cada uno. Entra a
        // la venta (y por tanto a comisiones y pozo) como el resto del importe.
        $specialSurcharge = $specialCount > 0 && ! $room->isDemo()
            ? round(($this->specialCardUnitPrice((float) $basePrice) - $basePrice) * $specialCount, 4)
            : 0.0;

        $totalAmount = round($basePrice * $regularCount + $customTotal + $specialSurcharge, 4);

        // La misma billetera con la que se calculó el precio: antes se tomaba
        // la de mayor saldo nominal sin mirar la moneda, ni si la sala la
        // aceptaba.
        $playerWallet = $this->resolvePlayerWallet($room, $userId, $priceInfo['currency_id'])['wallet'];
        $currencyId = $playerWallet->currency_id;

        // Verificación optimista (fail-fast antes de generar cartones); la
        // verificación autoritativa ocurre dentro de recordCardPurchase() bajo
        // lockForUpdate(). Se considera bono + saldo real, ya que la compra
        // consume primero el bono.
        // Sala DEMO: no se toca la billetera (ni validación de saldo ni débito).
        $isDemo = $room->isDemo();

        if (! $isDemo && ! $playerWallet->hasSufficientPlayableBalance($totalAmount)) {
            $currentBalance = (float) $playerWallet->getPlayableBalance();

            throw BingoCardGenerateException::insufficientBalance($currentBalance, $totalAmount);
        }

        // Juego responsable: límites de gasto y autoexclusión del propio jugador.
        if (! $isDemo) {
            app(\App\Services\Games\ResponsibleGamingService::class)
                ->assertCanSpend((string) $userId, round($totalAmount / max($priceInfo['exchange_rate'], 0.0001), 3));
        }

        // Preparar array para cartonStore. El descuento de billetera no ocurre en
        // generateCards() — lo hace recordCardPurchase() abajo, con lock sobre la wallet.
        $cardOrder = [
            'roomId' => $roomId,
            'creator' => ['id' => $userId, 'type' => 'player'],
            'seller' => null,
            'seller_type' => 'USER',
            'currency' => $currencyId,
            'cardCount' => $cardCount,
            'cardPrice' => $basePrice,   // precio unitario base (el lote usa sale_amount para el total)
            'country' => null,
            'playerPhone' => '',
            'playerName' => '',
            'playerLastName' => '',
            'initials' => '',
            'cardPriceUsd' => $priceInfo['card_price_usd'],
            'saleAmountUsd' => round($totalAmount / max($priceInfo['exchange_rate'], 0.0001), 3),
            'exchangeRate' => $priceInfo['exchange_rate'],
            'playerUser' => null,
            'playerLink' => true,
            'gameVariant' => $room->config?->game_variant ?? BingoVariant::BINGO_75,
            'customCardNumbers' => $customMatrices,
            'specialCount' => $specialCount,
            // Detalle para métricas (se guarda en el lote): cantidades y recargos
            // en la moneda de la compra.
            'customCount' => $customCount,
            'movedFreeSpaceCount' => $movedFreeSpaceCount,
            'customSurchargeAmount' => $customCount > 0 ? round($customTotal - $basePrice * $customCount, 2) : 0.0,
            'specialSurchargeAmount' => round($specialSurcharge, 2),
            // Importe realmente cobrado: el lote lo guarda como sale_amount para que
            // un reembolso devuelva también recargos (personalizado/especial).
            'totalSaleAmount' => $totalAmount,
            // Pagado con la billetera del jugador (recordCardPurchase abajo): el
            // dinero está en el sistema, así que el RKE se acredita al vender y
            // la comisión del creador se le paga al cerrar la sala.
            'saleChannel' => $isDemo ? 'demo' : 'wallet',
        ];

        // Doble clic o reintento de red: la misma compra dentro de la ventana corta
        // se rechaza (cada una pasaría la validación de saldo y se cobraría dos
        // veces). Sala demo no cobra, no hace falta.
        $dedupeKey = null;
        if (! $isDemo) {
            $dedupeKey = 'bingo:player-dedupe:' . sha1(implode('|', [
                $userId, $roomId, $cardCount, $currencyId, json_encode($customMatrices), $specialCount,
            ]));

            if (! Cache::add($dedupeKey, 1, 5)) {
                throw BingoCardGenerateException::duplicatePurchase();
            }
        }

        // Generar cartones y debitar wallet en una sola transacción atómica.
        // Si recordCardPurchase falla, generateInTransaction se revierte y el jugador
        // no queda con cartones sin pago.
        $description = "Compra de {$cardCount} cartón(es) — Sala {$room->uuid_code}";
        $newBalance = null;

        try {
            DB::transaction(function() use ($cardOrder, $playerWallet, $totalAmount, $description, $isDemo, &$newBalance) {
                $generated = $this->cardGenerationService->generateInTransaction($cardOrder);
                if ($isDemo) {
                    $newBalance = (float) $playerWallet->getPlayableBalance();

                    return;
                }
                $purchase = $this->walletService->recordCardPurchase($playerWallet->id, $totalAmount, $description);
                $newBalance = (float) $purchase['wallet']->getPlayableBalance();

                // Propagar el desglose bono/real al lote recién creado para poder
                // reembolsar proporcionalmente si la sala se cancela (ver
                // WalletService::recordRefund() y BingoCardLotRefundJob). Se actualiza
                // POR ID del lote que devolvió la generación: buscar «el más reciente
                // del jugador» era ambiguo con dos compras en el mismo segundo.
                if ($purchase['bonus_spent'] > 0) {
                    \App\Domains\Games\Bingo\Models\Card\BingoCardLot::whereKey($generated['lot_id'])
                        ->update(['bonus_amount' => $purchase['bonus_spent']]);
                }
            });
        } catch (Throwable $e) {
            // La compra no se registró: el jugador puede reintentar de inmediato.
            if ($dedupeKey !== null) {
                Cache::forget($dedupeKey);
            }

            throw $e;
        }

        // Emitir evento de actualización de sala via WebSocket (fuera de la transacción)
        $fresh = $this->broadcastRoomUpdated($roomId, toOthers: true);

        // Notificar al jugador (canal privado) su nuevo total de cartones en esta sala,
        // junto con el precio y símbolo actualizados para que el frontend no requiera recarga.
        $this->broadcastPlayerCardsUpdated($roomId, $userId, (float) $priceInfo['card_price'], (string) $priceInfo['currency_symbol']);

        // Notificar la venta a dashboards de admin/superadmin y al dueño de la
        // sala (comercio o cliente API) — compra directa del jugador, sin vendedor.
        try {
            broadcast(new BingoCardSold(
                roomId: (string) $room->id,
                roomName: (string) $room->uuid_code,
                quantity: $cardCount,
                amountUsd: (float) $cardOrder['saleAmountUsd'],
                creatorUserId: $room->creator_user_id ? (string) $room->creator_user_id : null,
            ));
        } catch (Throwable $e) {
            Log::warning('BingoCardSold: no se pudo emitir la compra del jugador', ['room_id' => (string) $room->id, 'error' => $e->getMessage()]);
        }

        // Notificación persistente de la compra — no interrumpe la compra si
        // falla (misma política que el resto de side-effects post-transacción
        // en este método: broadcasts best-effort).
        try {
            $this->notificationService->createCardPurchaseNotification(
                userId: (string) $userId,
                roomUuidCode: (string) $room->uuid_code,
                cardCount: $cardCount,
                amount: $totalAmount,
                currencySymbol: (string) $priceInfo['currency_symbol'],
                roomId: (string) $room->id,
            );
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('No se pudo crear la notificación de compra de cartones', [
                'user_id' => $userId,
                'room_id' => $roomId,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'message' => 'Cartones generados exitosamente',
            'type' => 'success',
            'card_count' => $cardCount,
            'prize_pool' => $fresh?->prize_pool ?? $room->prize_pool,
            'currency' => $priceInfo['currency_symbol'],
            'exchange_rate' => $priceInfo['exchange_rate'],
            'wallet_balance' => $newBalance,
        ];
    }

    /**
     * Obtener el precio del cartón para un jugador usando su billetera configurada.
     *
     * Para jugadores, usa la moneda de su billetera activa y obtiene
     * el precio según la lógica existente de precios personalizados y tasas de cambio.
     *
     * @param string $roomId ID de la sala
     * @param int    $userId ID del usuario
     */
    public function getPlayerCardPrice(string $roomId, int $userId, ?string $currencyId = null) : array
    {
        // Eager-load config en la misma query — evita la segunda query lazy al acceder a card_price_usd.
        // room_type_id es necesario para el chequeo de acceso por tipo de sala.
        $room = BingoRoom::with('config:id,room_id,room_type_id,card_price_usd,game_variant,allowed_currencies,allow_custom_card,custom_card_price_pct,custom_card_mode,custom_card_every_x,move_free_space_mode,move_free_space_price_pct,allow_special_card,max_special_cards')
            ->find($roomId);

        if (! $room) {
            throw BingoCardGenerateException::roomNotAvailable();
        }

        // Sin acceso (VIP sin invitación, DEMO, privada sin verificar): no se
        // revela ni el precio.
        $this->bingoRoomCrud->assertPlayerCanAccessRoom($room);

        // Billetera con la que pagaría: la elegida por el jugador o, si no
        // eligió, una de las monedas que la sala acepta.
        ['wallet' => $playerWallet, 'options' => $walletOptions] = $this->resolvePlayerWallet($room, $userId, $currencyId);
        $currencyId = (string) $playerWallet->currency_id;

        // Obtener información de la moneda
        $currency = $this->currencies->find($currencyId, ['symbol']);
        $currencySymbol = $currency?->symbol ?? 'USD';

        // Obtener tasa de cambio para la moneda del jugador
        $exchangeRate = $this->currencyExchangeRate->getActiveRate($currencyId);

        // Buscar precio personalizado en bingo_card_prices (room + currency)
        // Para jugadores, no filtramos por creator_user_id para permitir precios globales
        $customPrice = BingoCardPrice::byRoom($roomId)
            ->byCurrency($currencyId)
            ->value('card_price');

        $isCustomPrice = $customPrice !== null;

        if ($isCustomPrice) {
            $cardPrice = $this->priceCalculator->calculate($customPrice, true, $exchangeRate);
        } else {
            // Usar precio base de la sala
            $roomCardPrice = $room?->config?->card_price_usd ?? 0.0;
            $cardPrice = $this->priceCalculator->calculate($roomCardPrice, false, $exchangeRate);
        }
        $cardPriceUsd = $this->toUsdAmount($cardPrice, $exchangeRate);

        // Sala DEMO: cartones gratis (sin dinero real). Con precio base 0 los
        // recargos por cartón personalizado / mover la libre también dan 0.
        if ($room->isDemo()) {
            $cardPrice = 0.0;
            $cardPriceUsd = 0.0;
        }

        $customCardMode = $room->config?->custom_card_mode;
        $customCardPricePct = match ($customCardMode) {
            'by_range' => $this->resolveSmartCustomCardPct($cardPriceUsd),
            default => $room->config?->custom_card_price_pct !== null ? (float) $room->config->custom_card_price_pct : null,
        };

        $isBingo75 = $room->config?->game_variant === BingoVariant::BINGO_75;
        $moveFreeSpaceMode = $isBingo75 ? $room->config?->move_free_space_mode : null;
        $moveFreeSpacePricePct = match ($moveFreeSpaceMode) {
            'by_range' => $this->resolveSmartCustomCardPct($cardPriceUsd),
            'paid' => $room->config?->move_free_space_price_pct !== null ? (float) $room->config->move_free_space_price_pct : null,
            default => null,
        };

        return [
            'card_price' => (float) $cardPrice,
            'card_price_usd' => (float) $cardPriceUsd,
            'currency_symbol' => (string) ($currencySymbol ?? 'USD'),
            'currency_id' => $currencyId,
            // Billeteras del jugador con las que se puede pagar en esta sala
            // (para que elija; el precio se pide de nuevo con ?currency_id=).
            'wallet_options' => $walletOptions,
            'exchange_rate' => $exchangeRate,
            'is_custom_price' => $isCustomPrice,
            'custom_card_mode' => $customCardMode,
            'custom_card_price_pct' => $customCardPricePct,
            'custom_card_every_x' => $room->config?->custom_card_every_x,
            'move_free_space_mode' => $moveFreeSpaceMode,
            'move_free_space_price_pct' => $moveFreeSpacePricePct,
            // Cartón especial (dorado): precio unitario = base + recargo de plataforma.
            'allow_special_card' => (bool) $room->config?->allow_special_card,
            'max_special_cards' => $room->config?->max_special_cards !== null ? (int) $room->config->max_special_cards : null,
            'special_card_price' => $this->specialCardUnitPrice((float) $cardPrice),
        ];
    }

    /**
     * Igual que getPlayerCardPrice() pero para varias salas a la vez.
     *
     * La billetera/moneda del jugador es la misma para todas las salas, así
     * que se resuelve una sola vez; salas y precios personalizados se traen
     * en dos queries con whereIn en lugar de N queries por sala (usado por
     * el lobby, que resuelve el precio de cada sala activa en un mismo request).
     *
     * @param string[] $roomIds
     *
     * @return array<string, array> Precio por sala, indexado por room_id. Las
     *                              salas sin billetera/tasa resolvible simplemente no aparecen en el resultado.
     */
    public function getPlayerCardPricesForRooms(array $roomIds, int $userId) : array
    {
        if (empty($roomIds)) {
            return [];
        }

        $wallets = $this->walletRepository->getActiveWalletsByUser((string) $userId, ['id', 'currency_id', 'balance', 'bonus_balance']);

        if ($wallets->isEmpty()) {
            return [];
        }

        $rooms = BingoRoom::with('config:id,room_id,card_price_usd,game_variant,allowed_currencies')
            ->whereIn('id', $roomIds)
            ->get()
            ->keyBy('id');

        $walletCurrencyIds = $wallets->pluck('currency_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
        $customPrices = BingoCardPrice::whereIn('room_id', $roomIds)
            ->whereIn('currency_id', $walletCurrencyIds)
            ->get(['room_id', 'currency_id', 'card_price'])
            ->keyBy(fn ($price) => $price->room_id . ':' . $price->currency_id);

        // Símbolo y tasa una vez por moneda (no por sala).
        $currencyInfo = [];
        $infoFor = function(string $currencyId) use (&$currencyInfo) : array {
            return $currencyInfo[$currencyId] ??= [
                'symbol' => $this->currencies->find($currencyId, ['symbol'])?->symbol ?? 'USD',
                'rate' => $this->currencyExchangeRate->getActiveRate($currencyId),
            ];
        };

        $results = [];

        foreach ($roomIds as $roomId) {
            $room = $rooms->get($roomId);

            if (! $room) {
                continue;
            }

            // Misma regla que resolvePlayerWallet(): la moneda que la sala acepta
            // con más saldo. Sin ninguna aceptada, la sala no muestra precio.
            $allowed = array_map('strval', (array) ($room->config?->allowed_currencies ?? []));
            $wallet = ($allowed === [] ? $wallets : $wallets->filter(fn ($w) => in_array((string) $w->currency_id, $allowed, true)))
                ->sortByDesc(fn ($w) => (float) $w->getPlayableBalance())
                ->first();

            if (! $wallet) {
                continue;
            }

            $currencyId = (string) $wallet->currency_id;
            ['symbol' => $currencySymbol, 'rate' => $exchangeRate] = $infoFor($currencyId);

            $customPrice = $customPrices->get($roomId . ':' . $currencyId)?->card_price;
            $isCustomPrice = $customPrice !== null;

            if ($isCustomPrice) {
                $cardPrice = $this->priceCalculator->calculate($customPrice, true, $exchangeRate);
            } else {
                $roomCardPrice = $room->config?->card_price_usd ?? 0.0;
                $cardPrice = $this->priceCalculator->calculate($roomCardPrice, false, $exchangeRate);
            }

            $results[$roomId] = [
                'card_price' => (float) $cardPrice,
                'card_price_usd' => (float) $this->toUsdAmount($cardPrice, $exchangeRate),
                'currency_symbol' => (string) $currencySymbol,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'is_custom_price' => $isCustomPrice,
            ];
        }

        return $results;
    }

    /**
     * Máximo de cartones personalizables permitidos en una compra de `$cardCount`
     * cartones cuando la sala usa custom_card_mode = 'every_x': por cada ciclo
     * de (X normales + 1 personalizable) solo el último cartón del ciclo puede
     * personalizarse. Ej. X=3 → de cada 4 cartones consecutivos, 1 personalizable
     * (posiciones 4, 8, 12...). La regla es por proceso de compra — no se basa
     * en el histórico acumulado del jugador en la sala.
     */
    public function maxCustomCardsAllowed(int $everyX, int $cardCount) : int
    {
        if ($everyX < 1) {
            return $cardCount;
        }

        return intdiv($cardCount, $everyX + 1);
    }

    /**
     * Compra de cartones para jugadores (flujo simplificado).
     *
     * @param string     $roomId         ID de la sala
     * @param int        $cardCount      Número de cartones
     * @param array|null $customMatrices Array de matrices, una por cartón. Si se envía,
     *                                   count($customMatrices) debe ser === $cardCount. Cada elemento es el mismo shape
     *                                   que BingoVariant::generateCardMatrix. Se valida cada matriz individualmente.
     */
    public function playerBuyFromGameRooms(string $roomId, int $cardCount, ?array $customMatrices = null, ?string $currencyId = null, ?float $expectedCardPrice = null, int $specialCount = 0) : array
    {
        try {
            // Un solo gasto a la vez por jugador: la comprobación del límite y el cobro no se pueden intercalar
            // con otra compra suya (de esta u otra sala, o de Trivia).
            return app(\App\Services\Games\ResponsibleGamingService::class)->withSpendingLock(
                (string) $this->userContext->resolveUserId(),
                fn () => $this->executePlayerBuy($roomId, $cardCount, $customMatrices, $currencyId, $expectedCardPrice, $specialCount),
                fn () => BingoCardGenerateException::purchaseInProgress(),
            );
        } catch (BingoCardGenerateException $e) {
            $this->recordPurchaseAttempt($e, $roomId, $cardCount, $customMatrices, $specialCount);

            throw $e;
        }
    }

    /**
     * Guarda la compra rechazada (venta perdida) con lo que se sepa del importe
     * y el saldo. Best-effort: nunca altera el error que ve el jugador.
     */
    public function recordPurchaseAttempt(BingoCardGenerateException $e, string $roomId, int $cardCount, ?array $customMatrices, int $specialCount) : void
    {
        try {
            $replacements = $e->replacements();
            \App\Domains\Games\Bingo\Models\Card\BingoPurchaseAttempt::create([
                'user_id' => $this->userContext->resolveUserId(),
                'room_id' => $roomId,
                'error_code' => substr($e->errorCode(), 0, 60),
                'card_count' => $cardCount,
                'custom_count' => $customMatrices !== null ? count($customMatrices) : 0,
                'special_count' => $specialCount,
                'required_amount' => $replacements['required'] ?? null,
                'wallet_balance' => $replacements['balance'] ?? null,
            ]);
        } catch (Throwable $inner) {
            \Illuminate\Support\Facades\Log::warning('No se pudo registrar el intento de compra', ['error' => $inner->getMessage()]);
        }
    }

    /**
     * Calcula el monto total a cobrar por los `$customCount` cartones personalizados
     * de esta compra, según la modalidad configurada en la sala (custom_card_mode):
     *
     * - 'paid' (o sin modo, retrocompatibilidad): recargo custom_card_price_pct (%)
     *   sobre el precio base, aplicado a todos los cartones personalizados.
     * - 'by_range': recargo % calculado automáticamente según el precio base del
     *   cartón en USD (ver resolveSmartCustomCardPct), sin que el admin configure
     *   un valor manual.
     * - 'free' / 'every_x': sin recargo — precio base por cartón. En 'every_x' el
     *   límite de cuántos cartones pueden personalizarse ya se validó antes de
     *   llegar aquí (ver maxCustomCardsAllowed).
     *
     * Los `$movedFreeSpaceCount` cartones (subconjunto de los personalizados que
     * además movieron la casilla libre) pagan, adicionalmente, el recargo de
     * move_free_space_mode — independiente y sumado al recargo de personalización.
     *
     * En todos los casos con recargo, cada % efectivo se acota individualmente a
     * MAX_CUSTOM_CARD_SURCHARGE_PCT como salvaguarda dura, independiente de lo
     * que tenga guardado la configuración de la sala.
     */
    public function resolveCustomCardsTotal(
        BingoRoom $room,
        float $basePrice,
        int $customCount,
        int $movedFreeSpaceCount = 0,
        ?float $cardPriceUsd = null,
    ) : float {
        $mode = $room->config?->custom_card_mode;

        $customPct = match (true) {
            $mode === 'free' || $mode === 'every_x' => 0.0,
            $mode === 'by_range' => $this->resolveSmartCustomCardPct($cardPriceUsd ?? $basePrice),
            default => (float) ($room->config?->custom_card_price_pct ?? 0),
        };
        $customPct = min($customPct, self::MAX_CUSTOM_CARD_SURCHARGE_PCT);

        $moveFreeSpaceMode = $room->config?->move_free_space_mode;
        $moveFreeSpacePct = match ($moveFreeSpaceMode) {
            'by_range' => $this->resolveSmartCustomCardPct($cardPriceUsd ?? $basePrice),
            'paid' => (float) ($room->config?->move_free_space_price_pct ?? 0),
            default => 0.0, // 'free' o null: sin recargo adicional
        };
        $moveFreeSpacePct = min($moveFreeSpacePct, self::MAX_CUSTOM_CARD_SURCHARGE_PCT);

        $regularCustomCount = $customCount - $movedFreeSpaceCount;

        $regularCustomPrice = $customPct > 0 ? round($basePrice * (1 + $customPct / 100), 4) : $basePrice;
        $movedFreeSpacePrice = round($basePrice * (1 + ($customPct + $moveFreeSpacePct) / 100), 4);

        return round($regularCustomPrice * $regularCustomCount + $movedFreeSpacePrice * $movedFreeSpaceCount, 4);
    }

    /**
     * Billetera con la que paga un jugador en una sala: la de la moneda
     * elegida ($currencyId) o, si no eligió, la de más saldo entre las que la
     * sala acepta (allowed_currencies; vacío = sin restricción, salas viejas).
     *
     * @return array{wallet: \App\Domains\Wallet\Models\Wallet, options: list<array{currency_id: string, iso_code: ?string, symbol: ?string, balance: float}>}
     *
     * @throws BingoCardGenerateException sin billetera activa, o ninguna en una moneda que la sala acepte
     */
    public function resolvePlayerWallet(BingoRoom $room, int|string $userId, ?string $currencyId = null) : array
    {
        $wallets = $this->walletRepository->getActiveWalletsByUser((string) $userId, ['id', 'currency_id', 'balance', 'bonus_balance']);
        if ($wallets->isEmpty()) {
            throw BingoCardGenerateException::noActiveWallet();
        }

        $allowed = array_map('strval', (array) ($room->config?->allowed_currencies ?? []));
        $eligible = $allowed === []
            ? $wallets
            : $wallets->filter(fn ($wallet) => in_array((string) $wallet->currency_id, $allowed, true))->values();

        if ($eligible->isEmpty()) {
            throw BingoCardGenerateException::currencyNotAllowedInRoom();
        }

        $wallet = $currencyId !== null && $currencyId !== ''
            ? $eligible->first(fn ($w) => (string) $w->currency_id === (string) $currencyId)
            : $eligible->sortByDesc(fn ($w) => (float) $w->getPlayableBalance())->first();

        if (! $wallet) {
            throw BingoCardGenerateException::currencyNotAllowedInRoom();
        }

        $options = $eligible->map(fn ($w) => [
            'currency_id' => (string) $w->currency_id,
            'iso_code' => $w->currency?->iso_code,
            'symbol' => $w->currency?->symbol,
            'balance' => (float) $w->getPlayableBalance(),
        ])->values()->all();

        return ['wallet' => $wallet, 'options' => $options];
    }

    /**
     * Modalidad 'by_range': determina el % de recargo automáticamente según el
     * precio base del cartón en USD (referencia estable entre monedas). A menor
     * precio del cartón, mayor es el % relativo permitido (dentro del techo de
     * 5%) porque un monto fijo pequeño representaría un porcentaje irrisorio;
     * a mayor precio, el % baja para no encarecer demasiado el cartón.
     */
    public function resolveSmartCustomCardPct(float $cardPriceUsd) : float
    {
        return match (true) {
            $cardPriceUsd <= 10.0 => 2.0,
            $cardPriceUsd <= 50.0 => 1.5,
            default => 1.0,
        };
    }

    /**
     * Precio unitario del cartón en moneda local: precio personalizado del
     * comercio (bingo_card_prices) o, si no hay, precio base USD de la sala ×
     * tasa. Usado por vista previa y cobro.
     *
     * @return array{card_price: float, is_custom_price: bool}
     */
    public function specialCardUnitPrice(float $basePrice) : float
    {
        $pct = max(0.0, (float) config('bingo.special_card_surcharge_pct', 25));

        return round($basePrice * (1 + $pct / 100), 4);
    }

    public function toUsdAmount(float $amount, float $exchangeRate) : float
    {
        if ($exchangeRate <= 0) {
            throw BingoCardGenerateException::invalidExchangeRate();
        }

        return round($amount / $exchangeRate, 3);
    }
}
