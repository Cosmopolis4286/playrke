<?php

namespace App\Domains\Games\Bingo\Services\Card\Generate;

use App\Domains\Games\Bingo\Contracts\CommissionCalculationInterface;
use App\Domains\Games\Bingo\DTOs\Card\Generate\BingoCardGenerateContexDTO;
use App\Domains\Games\Bingo\Exceptions\Card\BingoCardGenerateException;
use App\Domains\Games\Bingo\Models\Card\CardPrice\BingoCardPrice;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\BingoRoomConfig;
use App\Domains\Games\Bingo\Services\Card\BingoCardPriceCalculator;
use App\Models\Roles\Commerce;
use App\Models\Roles\Seller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Lo que el punto de venta consulta antes de vender: países y monedas habilitadas, precio del cartón con comisiones,
 * salas vendibles y contexto de la vista. Extraído de BingoCardGenerateService, que conserva el cobro de la venta.
 */
class BingoSellerCatalogService
{
    public function __construct(
        private readonly \App\Services\Security\UserContextService $userContext,
        private readonly \App\Services\Roles\RoleUserService $roleUserService,
        private readonly \App\Services\Roles\RoleEntityResolver $roleEntityResolver,
        private readonly \App\Contracts\CountryRepositoryInterface $countries,
        private readonly \App\Contracts\CurrencyRepositoryInterface $currencies,
        private readonly \App\Contracts\Roles\Commerce\CommerceRepositoryInterface $commerceRepository,
        private readonly \App\Contracts\Roles\Commerce\CommerceCurrencyRepositoryInterface $commerceCurrencyRepository,
        private readonly \App\Contracts\Roles\Seller\SellerRepositoryInterface $sellerRepository,
        private readonly \App\Contracts\Roles\Seller\SellerCurrencyRepositoryInterface $sellerCurrencyRepository,
        private readonly \App\Contracts\Games\Common\ConnectionType\ConnectionTypeRepositoryInterface $connectionTypes,
        private readonly \App\Contracts\Games\Common\Room\RoomTypeRepositoryInterface $roomTypes,
        private readonly \App\Contracts\Games\Common\PrizePool\PrizePoolTypeRepositoryInterface $prizePoolTypes,
        private readonly BingoCardPriceCalculator $priceCalculator,
        private readonly \App\Services\ExchangeRate\ExchangeRateDomainService $exchangeRateDomain,
        private readonly \App\Contracts\Roles\Subsidiary\SubsidiaryRepositoryInterface $subsidiaryRepository,
        private readonly CommissionCalculationInterface $commissionCalculation,
    ) {
    }

    public function assertCountryAllowed(string $roomId, int|string $userId, string $countryId) : void
    {
        $allowed = collect($this->getAvailableCountries($roomId, (string) $userId)['countries'] ?? [])
            ->map(fn ($country) => (string) (is_array($country) ? $country['id'] : $country->id));

        if (! $allowed->contains($countryId)) {
            throw BingoCardGenerateException::currencyNotAvailable();
        }
    }

    public function findSellableRoom(string $roomId, int|string $creatorUserId) : BingoRoom
    {
        $room = BingoRoom::select('id', 'uuid_code', 'status_id', 'prize_pool', 'creator_user_id')
            ->with(['status:id,code', 'config:id,room_id,unix_date'])
            ->whereKey($roomId)
            ->whereHas('status', fn ($q) => $q->whereIn('code', ['ACTIVE', 'IN_PROGRESS']))
            ->sellableBy($this->sellableRoomOwners($creatorUserId))
            // DEMO: solo creador/admin la juegan, nunca la red de venta.
            ->notDemo()
            ->first();

        if (! $room) {
            throw BingoCardGenerateException::roomNotAvailable();
        }

        $unixDate = $room->config?->unix_date;

        if (! $this->isOpenForSellerSales($room->status?->code, $unixDate !== null ? (int) $unixDate : null)) {
            throw BingoCardGenerateException::salesClosed($this->sellerSalesCutoffMinutes());
        }

        return $room;
    }

    /**
     * Obtener países disponibles para el usuario según su rol y la sala de bingo.
     *
     * Lógica de intersección:
     * 1. Monedas activas de la entidad del usuario (commerce o seller).
     * 2. Si el usuario es seller, además intersecta con las monedas activas
     *    de su manager (commerce padre), ya que el seller opera dentro del
     *    catálogo del commerce que lo gestiona.
     * 3. Monedas permitidas en la sala (campo JSON `allowed_currencies`
     *    en `bingo_rooms_config`).
     *
     * El resultado son los países cuya moneda queda en la intersección final.
     *
     * @param string $roomId ID de la sala de bingo
     * @param string $userId ID del usuario autenticado (puede ser commerce o seller)
     *
     * @return array{countries: \Illuminate\Database\Eloquent\Collection} Países disponibles con id, name e iso_code_2
     *
     * @throws BingoCardGenerateException Si el rol no tiene soporte de monedas
     */
    public function getAvailableCountries(string $roomId, string $userId) : array
    {
        // Determinar el prefijo de rol activo del usuario (ej. 'commerce', 'seller')
        $role = $this->roleUserService->getActiveUserRolePrefix($userId);

        // Monedas explícitamente permitidas en la sala (JSON nullable → fallback a [])
        $allowedCurrenciesRoom = BingoRoomConfig::where('room_id', $roomId)->value('allowed_currencies') ?? [];
        $allowedCurrenciesRoom = array_map('strval', $allowedCurrenciesRoom);

        // superadmin / admin: ven todos los países de las monedas permitidas en la sala
        if (in_array($role, ['superadmin', 'admin'], true)) {
            $countriesIdsAvailable = $this->currencies->getCountriesByCurrencies($allowedCurrenciesRoom);
            $countries = $this->countries->getByIds($countriesIdsAvailable, ['id', 'name', 'iso_code_2']);

            return ['countries' => $countries];
        }

        // Obtener el ID de la entidad (commerce_id, seller_id, etc.) asociada al usuario
        $entityId = $this->roleEntityResolver->resolveEntityId($userId, $role);

        // Monedas activas habilitadas para esta entidad según su rol
        $entityCurrencies = $this->resolveEntityCurrencies($entityId, $role);

        // Para sellers: también se requiere la intersección con las monedas
        // del commerce que los gestiona (manager_user_id → commerce).
        // Esto evita que un seller ofrezca monedas que su commerce no opera.
        $managerCurrencies = null;
        if ($role === 'seller') {
            // manager_user_id es el user_id del commerce padre del seller
            $managerUserId = $this->resolveCreatorOrManagerUserId();
            $managerRole = $this->roleUserService->getActiveUserRolePrefix($managerUserId);
            $managerEntityId = $this->roleEntityResolver->resolveEntityId($managerUserId, $managerRole);

            // Monedas activas del commerce manager
            $managerCurrencies = $this->resolveEntityCurrencies($managerEntityId, $managerRole);
        }

        // Construir los conjuntos a intersectar (todos como strings para evitar
        // comparaciones fallidas por tipo int vs string en los IDs)
        $sets = [
            array_map('strval', $entityCurrencies),
            $allowedCurrenciesRoom,
        ];

        if ($managerCurrencies !== null) {
            $sets[] = array_map('strval', $managerCurrencies);
        }

        // Monedas que pasan los tres filtros: entidad + sala [+ manager si es seller]
        $currenciesAllowedInTheRoom = array_values(array_intersect(...$sets));

        // Obtener los country_id de cada moneda resultante
        $countriesIdsAvailable = $this->currencies->getCountriesByCurrencies($currenciesAllowedInTheRoom);

        // Hidratar los modelos de país con los campos mínimos necesarios para la vista
        $countries = $this->countries->getByIds($countriesIdsAvailable, ['id', 'name', 'iso_code_2']);

        return ['countries' => $countries];
    }

    /**
     * Obtiene el precio de un cartón para una sala y país específicos.
     *
     * Lógica:
     * 1. Resuelve el rol y la entidad del usuario autenticado.
     * 2. Deriva el commerce responsable (propio si es commerce, del manager si es seller).
     * 3. Obtiene la moneda del país y la tasa de cambio del commerce.
     * 4. Busca precio personalizado en bingo_card_prices; si no existe, usa precio base USD × tasa.
     * 5. Retorna comisión de la entidad autenticada (commerce.commission o seller.commission).
     *
     * @param string $roomId    ID real de la sala de bingo (decodificado por route model binding)
     * @param string $userId    ID del usuario autenticado
     * @param string $countryId ID del país seleccionado (Snowflake como string)
     *
     * @return array{
     *     card_price: float,
     *     currency_symbol: string,
     *     exchange_rate: float,
     *     exchange_rate_source: string,
     *     is_custom_price: bool,
     *     seller_commission: float
     * }
     *
     * @throws BingoCardGenerateException si la moneda, el commerce o la tasa no se encuentran
     */
    public function getCardPrice(string $roomId, string $userId, string $countryId) : array
    {
        // 1. Rol y entidad del usuario autenticado
        $role = $this->roleUserService->getActiveUserRolePrefix($userId);

        // superadmin / admin: precio base de la sala en USD (sin entidad ni tasa)
        if (in_array($role, ['superadmin', 'admin'], true)) {
            $currencySymbol = $this->currencies->getValueByCountry($countryId, 'symbol');
            $room = BingoRoom::select('id')->with('config:id,room_id,card_price_usd')->find($roomId);
            $cardPrice = $room?->config?->card_price_usd ?? 0;

            return [
                'card_price' => (float) $cardPrice,
                'currency_symbol' => (string) ($currencySymbol ?? 'USD'),
                'exchange_rate' => 1.0,
                'exchange_rate_source' => 'usd',
                'is_custom_price' => false,
                'seller_commission' => 0.0,
            ];
        }

        // 2. Commerce responsable y user_id de su creador (para filtrar bingo_card_prices)
        [$commerceId, $creatorUserId] = $this->resolveCommerceContext($userId, $role);

        // 3. Sala vendible por este comercio y moneda habilitada — mismas
        //    validaciones que generate(), para que la vista previa nunca
        //    muestre un precio de algo que luego no se podrá vender.
        $this->findSellableRoom($roomId, $creatorUserId);
        $this->assertCountryAllowed($roomId, $userId, $countryId);

        $currencyId = $this->currencies->getValueByCountry($countryId, 'id');
        $currencySymbol = $this->currencies->getValueByCountry($countryId, 'symbol');

        if (! $currencyId) {
            throw BingoCardGenerateException::currencyNotAvailable();
        }

        // 4-5. Tasa y precio — MISMOS helpers que generate().
        $exchangeRate = $this->saleExchangeRate($currencyId, $creatorUserId);
        $price = $this->resolveUnitCardPrice($roomId, $currencyId, $creatorUserId, $exchangeRate);

        // 6. Comisión: para el vendedor, la tasa EFECTIVA que se aplicará en
        //    la venta (especial de la sala o base, + bono progresivo).
        $commission = $role === 'seller'
            ? $this->commissionCalculation->sellerCommissionRate(
                (string) $this->sellerRepository->getValueByUserId($userId, 'id'),
                $roomId,
            )
            : $this->resolveEntityCommission($userId, $role);

        return [
            'card_price' => $price['card_price'],
            'currency_symbol' => (string) ($currencySymbol ?? ''),
            'exchange_rate' => $exchangeRate,
            // De dónde sale la tasa: para que el punto de venta muestre
            // "1 USD = X (tasa propia / oficial)" — ver saleExchangeRateSource().
            'exchange_rate_source' => $this->saleExchangeRateSource($currencyId, $creatorUserId),
            'is_custom_price' => $price['is_custom_price'],
            'seller_commission' => $commission,
        ];
    }

    public function isOpenForSellerSales(?string $statusCode, ?int $unixDate) : bool
    {
        if ($statusCode !== 'ACTIVE') {
            return false;
        }

        $closeAt = $this->sellerSalesCloseAt($unixDate);

        return $closeAt === null || now()->timestamp < $closeAt;
    }

    public function listSellableRooms(string $date) : array
    {
        $creatorUserId = $this->resolveCreatorOrManagerUserId();
        $owners = $this->sellableRoomOwners($creatorUserId);
        $isToday = $date === now()->toDateString();

        return BingoRoom::query()
            ->active()
            ->sellableBy($owners)
            ->notDemo()
            ->join('bingo_rooms_config', 'bingo_rooms_config.room_id', '=', 'bingo_rooms.id')
            ->leftJoin('room_types', 'room_types.id', '=', 'bingo_rooms_config.room_type_id')
            ->where(function($q) use ($date, $isToday) {
                $q->whereOnDay('bingo_rooms_config.date', $date);

                if ($isToday) {
                    $q->orWhere(fn ($m) => $m
                        ->whereNull('bingo_rooms_config.date')
                        ->where('bingo_rooms_config.start_mode', 'MANUAL'));
                }
            })
            ->orderBy('bingo_rooms_config.time')
            ->get([
                'bingo_rooms.id',
                'bingo_rooms.uuid_code',
                'bingo_rooms.prize_pool',
                'bingo_rooms.total_players',
                'bingo_rooms.total_cards',
                'bingo_rooms.creator_user_id',
                'bingo_rooms_config.date',
                'bingo_rooms_config.time',
                'bingo_rooms_config.unix_date',
                'bingo_rooms_config.start_mode',
                'bingo_rooms_config.card_price_usd',
                'bingo_rooms_config.max_players',
                'bingo_rooms_config.room_type_id',
                'bingo_rooms_config.connection_type_id',
                'bingo_rooms_config.prize_pool_type_id',
                'room_types.code as room_type_code',
            ])
            ->map(function(BingoRoom $room) use ($owners) {
                $unixDate = $room->getAttribute('unix_date') !== null ? (int) $room->getAttribute('unix_date') : null;
                $closeAt = $this->sellerSalesCloseAt($unixDate);

                return $this->sellableRoomPayload($room, $owners) + [
                    // VIP: el vendedor solo puede venderle a teléfonos de la lista de invitados.
                    'is_vip' => $room->getAttribute('room_type_code') === 'VIP',
                    'is_manual' => $unixDate === null,
                    'starts_at' => $unixDate ? Carbon::createFromTimestamp($unixDate)->toISOString() : null,
                    'sales_close_at' => $closeAt ? Carbon::createFromTimestamp($closeAt)->toISOString() : null,
                    'sales_open' => $this->isOpenForSellerSales('ACTIVE', $unixDate),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Resuelve el commerce_id y el creator_user_id (user_id del commerce) según el rol.
     *
     * - commerce: el propio commerce; creator_user_id = $userId.
     * - seller:   el commerce real del vendedor, resuelto vía
     *   Seller::resolveCommerce() — directo (manager_user_id → Commerce) o a
     *   través de una agencia intermedia (subsidiary_id → Subsidiary →
     *   Commerce). creator_user_id = user_id del Commerce resuelto, NUNCA
     *   manager_user_id crudo: resolveCommerce() es la fuente de verdad de la
     *   jerarquía (subsidiary_id prevalece sobre manager_user_id).
     *
     * @param string $userId ID del usuario autenticado
     * @param string $role   rol activo ('commerce' | 'seller')
     *
     * @return array{0: string, 1: string} [commerce_id, creator_user_id]
     *
     * @throws BingoCardGenerateException si el commerce no existe
     */
    public function resolveCommerceContext(string $userId, string $role) : array
    {
        return match ($role) {
            'commerce' => (function() use ($userId) : array {
                $commerceModel = Commerce::where('user_id', $userId)->first(['id', 'user_id', 'status']);

                if (! $commerceModel) {
                    throw BingoCardGenerateException::commerceNotFound();
                }

                // Un commerce BLOCKED/INACTIVE no debe poder comprar/vender
                // para sí mismo — mismo criterio que la rama 'seller' aplica
                // vía Seller::hasActiveHierarchy() más abajo.
                if ($commerceModel->status !== 'ACTIVE') {
                    throw BingoCardGenerateException::hierarchyNotActive();
                }

                return [$commerceModel->id, $userId];
            })(),
            'seller' => (function() use ($userId) : array {
                $seller = Seller::where('user_id', $userId)->first(['id', 'manager_user_id', 'subsidiary_id', 'status']);

                if (! $seller || ! $seller->hasActiveHierarchy()) {
                    throw BingoCardGenerateException::hierarchyNotActive();
                }

                $commerce = $seller->resolveCommerce();

                if (! $commerce) {
                    throw BingoCardGenerateException::commerceNotFound();
                }

                return [$commerce->id, $commerce->user_id];
            })(),
            default => throw BingoCardGenerateException::unsupportedCommerceRole($role),
        };
    }

    /**
     * Resuelve el creator_user_id/manager_user_id según rol activo.
     */
    public function resolveCreatorOrManagerUserId() : int
    {
        $userId = $this->userContext->resolveUserId();
        $role = $this->roleUserService->getActiveUserRolePrefix($userId);

        return match ($role) {
            'commerce', 'customer' => $userId,
            // Commerce real vía resolveCommerce() (fuente de verdad de la
            // jerarquía, cubre sellers directos y de agencia).
            'seller' => (int) (Seller::where('user_id', $userId)
                ->first(['id', 'manager_user_id', 'subsidiary_id'])
                ?->resolveCommerce()
                ?->user_id
                ?? throw BingoCardGenerateException::commerceNotFound()),
            default => throw BingoCardGenerateException::invalidManagerRole(),
        };
    }

    /**
     * Resuelve la comisión de la entidad autenticada según su rol.
     *
     * Cada entidad (commerce, seller) almacena su propia comisión en la columna
     * `commission` de su tabla correspondiente.
     *
     * @param string $userId ID del usuario autenticado
     * @param string $role   rol activo ('commerce' | 'seller')
     *
     * @return float Porcentaje de comisión (ej: 5.00 = 5%).
     *
     * @throws BingoCardGenerateException si el rol no tiene soporte de comisión
     */
    public function resolveEntityCommission(string $userId, string $role) : float
    {
        $commission = match ($role) {
            'commerce' => $this->commerceRepository->getValueByUserId($userId, 'commission'),
            'seller' => $this->sellerRepository->getValueByUserId($userId, 'commission'),
            'superadmin', 'admin' => 0,
            default => throw BingoCardGenerateException::unsupportedCommissionRole($role),
        };

        return (float) ($commission ?? 0);
    }

    /**
     * Resuelve las monedas activas disponibles para una entidad según su rol.
     *
     * Centraliza el despacho a los repositorios correctos para no duplicar
     * el bloque match en `getAvailableCountries` (usado tanto para la entidad
     * propia como para el manager del seller).
     *
     * @param string $entityId ID de la entidad (commerce_id o seller_id)
     * @param string $role     Prefijo de rol ('commerce' | 'seller')
     *
     * @return array<int, string> Array de IDs de monedas activas
     *
     * @throws BingoCardGenerateException Si el rol no tiene soporte de monedas implementado
     */
    public function resolveEntityCurrencies(string $entityId, string $role) : array
    {
        return match ($role) {
            // getAvailableCurrenciesIds filtra por status = 'ACTIVE' internamente
            'commerce' => $this->commerceCurrencyRepository->getAvailableCurrenciesIds($entityId),
            // segundo parámetro true = solo relaciones activas (status = 1)
            'seller' => $this->sellerCurrencyRepository->getAvailableCurrencies($entityId, true),
            // Subsidiary no tiene tabla de monedas propia — opera con las
            // monedas de su Commerce padre (la agencia hereda el catálogo
            // de la comercializadora que la administra).
            'subsidiary' => $this->resolveSubsidiaryCurrencies($entityId),
            default => throw BingoCardGenerateException::unsupportedCurrencyRole($role),
        };
    }

    /**
     * Determina si el usuario puede vender cartones desde esta vista.
     *
     * Equivale al `$status == 1` de la vista Blade legacy: se evalúa al cargar
     * la página para mostrar el aviso de inmediato, en lugar de que el vendedor
     * llene el formulario y solo reciba el 409 (hierarchyNotActive) al consultar
     * el precio o al generar. Mismo criterio que generate(): Seller ACTIVE +
     * agencia/comercio padre ACTIVE (Seller::hasActiveHierarchy()).
     *
     * @return array{0: bool, 1: string|null} [canSell, blockedMessage]
     */
    public function resolveSellAvailability(int $userId) : array
    {
        if ($this->roleUserService->getActiveUserRolePrefix($userId) !== 'seller') {
            // BingoCardGenerateRequest::authorize() solo admite 'seller'.
            return [false, 'Solo los vendedores pueden generar cartones.'];
        }

        $seller = Seller::where('user_id', $userId)->first(['id', 'manager_user_id', 'subsidiary_id', 'status']);

        if (! $seller || ! $seller->hasActiveHierarchy()) {
            return [false, '¡No puedes vender cartones, contacta a tu gestor!'];
        }

        return [true, null];
    }

    /**
     * Monedas activas del Commerce padre de una Subsidiary. Devuelve array
     * vacío (sin lanzar excepción) si la Subsidiary no tiene commerce_id —
     * el intersect() de arriba simplemente no dejará pasar ninguna moneda,
     * lo cual es el comportamiento correcto para una agencia mal configurada.
     */
    public function resolveSubsidiaryCurrencies(string $subsidiaryId) : array
    {
        $commerceId = $this->subsidiaryRepository->getValueById($subsidiaryId, 'commerce_id');

        if (! $commerceId) {
            return [];
        }

        return $this->commerceCurrencyRepository->getAvailableCurrenciesIds($commerceId);
    }

    public function resolveUnitCardPrice(string $roomId, int|string $currencyId, int|string $creatorUserId, float $exchangeRate) : array
    {
        $customPrice = BingoCardPrice::byRoom($roomId)
            ->byCurrency($currencyId)
            ->where('creator_user_id', $creatorUserId)
            ->value('card_price');

        if ($customPrice !== null) {
            return [
                'card_price' => (float) $this->priceCalculator->calculate($customPrice, true, $exchangeRate),
                'is_custom_price' => true,
            ];
        }

        $roomCardPrice = BingoRoomConfig::where('room_id', $roomId)->value('card_price_usd') ?? 0;

        return [
            'card_price' => (float) $this->priceCalculator->calculate($roomCardPrice, false, $exchangeRate),
            'is_custom_price' => false,
        ];
    }

    public function saleExchangeRate(int|string $currencyId, int|string $rateOwnerUserId) : float
    {
        return round(
            $this->exchangeRateDomain->getExchangeRateByCurrency((int) $currencyId, (int) $rateOwnerUserId),
            2,
        );
    }

    /**
     * Tasa de cambio de una venta: la del COMERCIO dueño del negocio (su tasa
     * propia si la tiene, si no la oficial — ver ExchangeRateDomainService),
     * redondeada a 2 decimales.
     *
     * Única fuente de la tasa para vista previa y cobro. Antes la vista
     * previa del vendedor la resolvía con el user_id del VENDEDOR (que nunca
     * tiene tasa propia → siempre la oficial) y sin redondear, mientras
     * generate() usaba la del comercio redondeada: si el comercio tenía tasa
     * propia, el precio que veía el vendedor no era el que se registraba.
     */
    /**
     * 'usd' (moneda base, sin conversión), 'own' (tasa propia del dueño de la
     * sala) u 'official' (la de la plataforma) — mismo criterio que saleExchangeRate().
     */
    public function saleExchangeRateSource(int|string $currencyId, int|string $rateOwnerUserId) : string
    {
        if ((string) $currencyId === (string) \App\Models\Currency::usdId()) {
            return 'usd';
        }

        return $this->exchangeRateDomain->ownRate($currencyId, $rateOwnerUserId) !== null ? 'own' : 'official';
    }

    /**
     * Sala en la que este comercio (y su red) puede vender, propia del
     * comercio o PUBLIC. Una sala inexistente o ajena responde "no disponible"
     * (404) sin distinguir ambos casos, para no revelar salas de otros.
     *
     * Plazo de venta del vendedor: solo ACTIVE y hasta
     * sellerSalesCutoffMinutes() antes del inicio. Su pago nace PENDING y los
     * cartones no juegan hasta que el comercio aprueba el comprobante: vender
     * con el sorteo encima (o ya en curso, IN_PROGRESS) dejaba al comprador
     * pagando por una partida que no llegaba a jugar. La compra del jugador
     * con billetera (playerBuyFromGameRooms) no pasa por
     * aquí: su pago es inmediato, pero también cierra en cuanto la sala
     * inicia (BingoRoom::hasStarted()).
     */
    /**
     * Dueños cuyas salas (PRIVATE incluidas) puede vender el usuario
     * autenticado: su comercializadora y, si es vendedor de agencia, también
     * su agencia — las agencias no crean salas por defecto, pero una con
     * permiso individual games.bingo.manage sí, y sus vendedores deben poder
     * venderlas.
     *
     * @return string[]
     */
    public function sellableRoomOwners(int|string $commerceUserId) : array
    {
        $seller = Seller::where('user_id', Auth::id())->first(['id', 'manager_user_id', 'subsidiary_id']);

        return array_values(array_unique(array_merge([(string) $commerceUserId], $seller?->roomOwnerUserIds() ?? [])));
    }

    /**
     * @param string[] $owners dueños "propios" (comercializadora y, si aplica, agencia del vendedor)
     *
     * @return array<string, mixed>
     */
    public function sellableRoomPayload(BingoRoom $room, array $owners) : array
    {
        return [
            'id' => $room->hashed_id,
            'uuid_code' => $room->uuid_code,
            'prize_pool' => (float) $room->prize_pool,
            'total_players' => (int) $room->total_players,
            'total_cards' => (int) $room->total_cards,
            'is_own' => in_array((string) $room->creator_user_id, $owners, true),
            'date' => $room->getAttribute('date'),
            'time' => $room->getAttribute('time'),
            'card_price_usd' => (float) $room->getAttribute('card_price_usd'),
            'max_players' => $room->getAttribute('max_players') !== null ? (int) $room->getAttribute('max_players') : null,
            'room_type_id' => $room->getAttribute('room_type_id') !== null ? (string) $room->getAttribute('room_type_id') : null,
            'connection_type_id' => $room->getAttribute('connection_type_id') !== null ? (string) $room->getAttribute('connection_type_id') : null,
            'prize_pool_type_id' => $room->getAttribute('prize_pool_type_id') !== null ? (string) $room->getAttribute('prize_pool_type_id') : null,
        ];
    }

    /**
     * Momento (unix UTC) en que cierra la venta del vendedor; null en salas
     * de inicio manual (sin horario): se venden mientras sigan ACTIVE.
     */
    public function sellerSalesCloseAt(?int $unixDate) : ?int
    {
        return $unixDate ? $unixDate - $this->sellerSalesCutoffMinutes() * 60 : null;
    }

    /** Minutos antes del inicio en que cierra la venta del vendedor (parámetro de la app). */
    public function sellerSalesCutoffMinutes() : int
    {
        return max(0, (int) config('app.bingo_seller_sales_cutoff_minutes', 5));
    }

    public function viewContext(int $userId) : BingoCardGenerateContexDTO
    {
        [$canSell, $blockedMessage] = $this->resolveSellAvailability($userId);

        return new BingoCardGenerateContexDTO(
            gameModes: $this->connectionTypes->getActiveConnectionTypes(),
            roomTypes: $this->roomTypes->getActiveTypes(),
            prizePoolTypes: $this->prizePoolTypes->getActiveTypes(),
            canSell: $canSell,
            blockedMessage: $blockedMessage,
        );
    }
}
