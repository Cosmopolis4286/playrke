import { ref, computed } from 'vue'
import Swal from 'sweetalert2'
import { SWAL_DARK } from '@js/utils/swal'
import backendClient from '@/js/plugins/axios'
import { showToast } from '@/js/utils/toastNotify'
import { getBingoVariantDef } from '@/js/modules/games/bingo/utils/bingoVariants'
import { useGameRoomRoles } from '@js/composables/games/bingo/room/game-rooms/useGameRoomRoles'
import type {
  BingoAvailableCountry,
  BingoCardPriceResponse,
  BingoCardPurchaseResponse,
  BingoWalletOption,
  PurchaseModalStep
} from '@/js/types/games/bingo/card/purchase-modal/bingo-purchase-modal'
import type { BingoGameRoom } from '@/js/types/games/bingo/room/game-rooms/bingo-game-room'

type CardMatrix = Record<string, (number | null)[]>

/** Matriz vacía (todo null, salvo que no exista casilla libre) para una variante dada. */
function emptyMatrix(variant?: string | null): CardMatrix {
  const def = getBingoVariantDef(variant)
  const matrix: CardMatrix = {}
  for (const col of def.columns) {
    matrix[col.label] = Array(def.numRows).fill(null)
  }
  return matrix
}

/** Estado de la modalidad de cartón personalizado, resuelto por el backend en /player-card-price. */
interface CustomCardState {
    mode: 'paid' | 'by_range' | 'every_x' | 'free' | null
    pricePct: number
    everyX: number | null
    /** Modalidad de "mover casilla libre" (recargo independiente, sumado a pricePct). */
    moveFreeSpaceMode: 'paid' | 'by_range' | 'free' | null
    moveFreeSpacePricePct: number
    /** Cartón especial (dorado): si la sala lo vende, tope por jugador y precio unitario. */
    allowSpecial: boolean
    maxSpecial: number
    specialPrice: number
}

const EMPTY_CUSTOM_CARD_STATE: CustomCardState = {
  mode: null, pricePct: 0, everyX: null, moveFreeSpaceMode: null, moveFreeSpacePricePct: 0,
  allowSpecial: false, maxSpecial: 0, specialPrice: 0
}

// Caché en módulo: sobrevive navegación dentro de la SPA pero se limpia al recargar
const _priceCache = new Map<string, { price: number; symbol: string; ts: number; customCard: CustomCardState; currencyId: string | null; walletOptions: BingoWalletOption[] }>()
const _inflight = new Map<string, Promise<BingoCardPriceResponse>>()
const CACHE_TTL_MS = 60_000 // 1 minuto

function _cachedPrice(roomId: string) {
  const entry = _priceCache.get(roomId)
  if (!entry) return null
  if (Date.now() - entry.ts > CACHE_TTL_MS) { _priceCache.delete(roomId); return null }
  return entry
}

function _extractCustomCardState(data: BingoCardPriceResponse): CustomCardState {
  return {
    mode: data.custom_card_mode ?? null,
    pricePct: Number(data.custom_card_price_pct ?? 0),
    everyX: data.custom_card_every_x ?? null,
    moveFreeSpaceMode: data.move_free_space_mode ?? null,
    moveFreeSpacePricePct: Number(data.move_free_space_price_pct ?? 0),
    allowSpecial: Boolean(data.allow_special_card),
    maxSpecial: Number(data.max_special_cards ?? 0),
    specialPrice: Number(data.special_card_price ?? 0)
  }
}

/**
 * Clave de ruta para todos los endpoints que usan HasHashedRouteKey (Hashids):
 *  - /bingo-card/{room}/*
 *  - /bingo/game-rooms/{room}/*  (player-card-price, buy, player-buy)
 *
 * room.encrypted es el hashed_id que el backend espera en el route model binding.
 * Fallback a room.id solo como último recurso (p.ej. si el prop no llegó).
 */
function _bingoCardKey(room: BingoGameRoom): string {
  return room.encrypted ?? room.id
}

/**
 * Petición HTTP deduplicada: si ya hay una en vuelo para el mismo room
 * reutiliza la misma Promise en lugar de lanzar una segunda.
 *
 * Usa room.id como clave de caché (estable entre rerenders) pero _bingoCardKey(room)
 * como segmento de URL (hashed_id que el route model binding de Laravel espera).
 */
/** Clave de caché del precio: sala + moneda (null = la que elija el backend). */
function _priceKey(roomId: string, currencyId: string | null): string {
  return currencyId ? `${roomId}:${currencyId}` : roomId
}

function _fetchPlayerCardPriceHttp(room: BingoGameRoom, currencyId: string | null = null): Promise<BingoCardPriceResponse> {
  const cacheKey = _priceKey(room.id, currencyId)
  if (_inflight.has(cacheKey)) return _inflight.get(cacheKey)!
  const routeKey = _bingoCardKey(room)
  const req = backendClient
    .get<BingoCardPriceResponse>(`/bingo/game-rooms/${routeKey}/player-card-price`, {
      params: currencyId ? { currency_id: currencyId } : {}
    })
    .then(r => r.data)
    .finally(() => _inflight.delete(cacheKey))
  _inflight.set(cacheKey, req)
  return req
}

export function useGameRoomPurchaseModal() {
  // OPT-03: reutilizar useGameRoomRoles en lugar de duplicar la lógica de isPlayer
  const { isPlayer } = useGameRoomRoles()

  // ── Visibilidad ──────────────────────────────────────────────────────────
  const isOpen = ref(false)
  const step = ref<PurchaseModalStep>('loading')

  // ── Sala seleccionada ────────────────────────────────────────────────────
  const selectedRoom = ref<BingoGameRoom | null>(null)

  // ── Países disponibles ───────────────────────────────────────────────────
  const countries = ref<BingoAvailableCountry[]>([])
  const loadingCountries = ref(false)
  const selectedCountry = ref<BingoAvailableCountry | null>(null)

  // ── Precio del cartón ────────────────────────────────────────────────────
  const cardPrice = ref(0)
  const currencySymbol = ref('USD')
  const loadingPrice = ref(false)

  // ── Billetera con la que paga (moneda) ───────────────────────────────────
  // El backend devuelve las billeteras del jugador en monedas que la sala
  // acepta; con más de una, el jugador elige (antes se cobraba de la de más
  // saldo nominal, sin mirar la moneda).
  const walletOptions = ref<BingoWalletOption[]>([])
  const selectedCurrencyId = ref<string | null>(null)

  // ── Estado de cartón personalizado (resuelto por el backend) ─────────────
  const customCardState = ref<CustomCardState>({ ...EMPTY_CUSTOM_CARD_STATE })

  // ── Cantidad ─────────────────────────────────────────────────────────────
  const cardCount = ref(1)
  const MIN_CARDS = 1
  const MAX_CARDS = 40

  // ── Personalización de cartones ──────────────────────────────────────────
  const customizeCard = ref(false)
  // Array de matrices, una por cartón (índice 0..cardCount-1).
  const customCardNumbers = ref<CardMatrix[]>([])
  // Por cartón: true si el usuario tocó ≥1 casilla manualmente (no solo autocompletar).
  const manualEditsPerCard = ref<boolean[]>([])
  // Índice del cartón que se está editando actualmente en el picker.
  const activeCardIndex = ref(0)

  const canCustomize = computed(
    () => isPlayer.value && selectedRoom.value?.config?.allow_custom_card === true
  )

  // True mientras la sala está seleccionada pero su config aún no llegó (lazy prop de Inertia).
  const configLoading = computed(
    () => !!selectedRoom.value && !selectedRoom.value.config?.game_variant
  )

  // Recargo % configurado en la sala (0 si no aplica; solo relevante en modo 'paid').
  const customPricePct = computed(() => customCardState.value.pricePct)

  /**
     * Máximo de cartones personalizables permitidos en esta compra cuando el modo
     * es 'every_x': por cada ciclo de (X normales + 1 personalizable) solo el
     * último cartón del ciclo puede personalizarse. Ej. X=3 con 10 cartones →
     * de cada 4 consecutivos, 1 personalizable (posiciones 4, 8) → máximo 2.
     * En 'paid'/'free' no hay límite (más allá de cardCount).
     */
  const maxCustomCardsAllowed = computed(() => {
    if (customCardState.value.mode !== 'every_x') return cardCount.value
    const everyX = customCardState.value.everyX ?? 0
    if (everyX < 1) return cardCount.value
    return Math.floor(cardCount.value / (everyX + 1))
  })

  // Solo las matrices que el usuario editó manualmente — las demás van como null (aleatorio).
  const effectiveCustomMatrices = computed<(CardMatrix | null)[]>(() => {
    if (!customizeCard.value) return []
    return customCardNumbers.value.map((m, i) => manualEditsPerCard.value[i] ? m : null)
  })

  // Cuántos cartones son realmente personalizados (editados manualmente).
  const manualCardCount = computed(
    () => effectiveCustomMatrices.value.filter(m => m !== null).length
  )

  // True si el jugador personalizó más cartones de los permitidos por el modo 'every_x'.
  const exceedsCustomCardLimit = computed(
    () => customCardState.value.mode === 'every_x' && manualCardCount.value > maxCustomCardsAllowed.value
  )

  // Precio unitario base.
  const basePricePerCard = computed(() => cardPrice.value)

  // Precio unitario de cartón personalizado: recargo aplica en modo 'paid' (manual)
  // y 'by_range' (calculado automáticamente por el backend en customPricePct).
  const customPricePerCard = computed(() => {
    const hasSurcharge = customCardState.value.mode === 'paid' || customCardState.value.mode === 'by_range'
    if (!hasSurcharge || customPricePct.value <= 0) return cardPrice.value
    return parseFloat((cardPrice.value * (1 + customPricePct.value / 100)).toFixed(4))
  })

  // Si true, el jugador puede mover la casilla LIBRE a cualquier celda de su
  // cartón personalizado (solo tiene sentido en BINGO_75, única variante con libre).
  const allowMoveFreeSpace = computed(
    () => canCustomize.value && customCardState.value.moveFreeSpaceMode !== null
  )

  // % de recargo por mover la libre (0 si no aplica o modo 'free'). Se suma al
  // recargo de personalización — el cálculo real y definitivo, por cartón
  // individual (solo paga quien efectivamente movió la libre), lo hace el backend.
  const moveFreeSpacePricePct = computed(() => customCardState.value.moveFreeSpacePricePct)

  // Precio unitario si, además de personalizar, el jugador mueve la libre:
  // suma ambos recargos (personalización + mover libre), informativo en la UI.
  const customPricePerCardWithMovedFreeSpace = computed(() => {
    if (!allowMoveFreeSpace.value) return customPricePerCard.value
    const hasCustomSurcharge = customCardState.value.mode === 'paid' || customCardState.value.mode === 'by_range'
    const totalPct = (hasCustomSurcharge ? customPricePct.value : 0) + moveFreeSpacePricePct.value
    if (totalPct <= 0) return cardPrice.value
    return parseFloat((cardPrice.value * (1 + totalPct / 100)).toFixed(4))
  })

  // Total calculado según distribución manual/aleatorio.
  const totalAmountWithCustom = computed(() => {
    if (!customizeCard.value || manualCardCount.value === 0) {
      return parseFloat((cardCount.value * basePricePerCard.value).toFixed(2))
    }
    const regularCost = (cardCount.value - manualCardCount.value) * basePricePerCard.value
    const customCost  = manualCardCount.value * customPricePerCard.value
    return parseFloat((regularCost + customCost).toFixed(2))
  })

  function _buildEmptyMatrices(n: number, variant?: string | null): CardMatrix[] {
    return Array.from({ length: n }, () => emptyMatrix(variant))
  }

  // ── Estado de compra ─────────────────────────────────────────────────────
  const purchasing = ref(false)
  // Intento de compra en curso (ver purchase): su clave se conserva si la respuesta nunca llegó.
  let purchaseAttempt: { signature: string; key: string } | null = null

  // ── Computed ─────────────────────────────────────────────────────────────

  // Cartones especiales (dorados): cuántos, acotado por la compra y el tope de la sala.
  const specialCount = ref(0)
  const allowSpecial = computed(() => customCardState.value.allowSpecial && customCardState.value.specialPrice > 0)
  const maxSpecialAllowed = computed(() => {
    if (!allowSpecial.value) return 0
    const cap = customCardState.value.maxSpecial > 0 ? customCardState.value.maxSpecial : cardCount.value
    return Math.min(cap, cardCount.value)
  })
  const specialUnitPrice = computed(() => customCardState.value.specialPrice)
  const effectiveSpecialCount = computed(() => Math.min(specialCount.value, maxSpecialAllowed.value))

  function setSpecialCount(value: number): void {
    specialCount.value = Math.max(0, Math.min(maxSpecialAllowed.value, Math.floor(value) || 0))
  }

  // totalAmount: cálculo con personalizados + recargo de los especiales.
  const totalAmount = computed(() => {
    const surcharge = effectiveSpecialCount.value * Math.max(0, specialUnitPrice.value - cardPrice.value)
    return parseFloat((totalAmountWithCustom.value + surcharge).toFixed(2))
  })

  const canAdvance = computed(() => {
    if (isPlayer.value) return true
    if (step.value === 'country') return selectedCountry.value !== null && cardPrice.value > 0
    return true
  })

  // ── Fetch privados ───────────────────────────────────────────────────────

  async function _fetchCountries(room: BingoGameRoom): Promise<void> {
    try {
      loadingCountries.value = true
      const { data } = await backendClient.get<{ data: BingoAvailableCountry[] }>(
        `/bingo-card/${_bingoCardKey(room)}/available-countries`
      )
      countries.value = data.data ?? []
      step.value = 'country'
    } catch {
      showToast('Error al cargar los países disponibles', 'error')
      countries.value = []
    } finally {
      loadingCountries.value = false
    }
  }

  async function _fetchCardPrice(room: BingoGameRoom, countryId: string): Promise<void> {
    try {
      loadingPrice.value = true
      const { data } = await backendClient.get<BingoCardPriceResponse>(
        `/bingo-card/${_bingoCardKey(room)}/card-price`,
        { params: { country_id: countryId } }
      )
      cardPrice.value = data.card_price
      currencySymbol.value = data.currency_symbol
    } catch {
      showToast('Error al obtener el precio del cartón', 'error')
      cardPrice.value = 0
    } finally {
      loadingPrice.value = false
    }
  }

  async function _fetchPlayerCardPrice(room: BingoGameRoom, currencyId: string | null = null): Promise<void> {
    const cacheKey = _priceKey(room.id, currencyId)
    const cached = _cachedPrice(cacheKey)
    if (cached) {
      cardPrice.value = cached.price
      currencySymbol.value = cached.symbol
      customCardState.value = cached.customCard
      selectedCurrencyId.value = cached.currencyId
      walletOptions.value = cached.walletOptions
      step.value = 'confirm'
      return
    }

    try {
      loadingPrice.value = true
      const data = await _fetchPlayerCardPriceHttp(room, currencyId)
      cardPrice.value = data.card_price
      currencySymbol.value = data.currency_symbol
      customCardState.value = _extractCustomCardState(data)
      selectedCurrencyId.value = data.currency_id ?? null
      walletOptions.value = data.wallet_options ?? []
      step.value = 'confirm'
      _priceCache.set(cacheKey, {
        price: data.card_price,
        symbol: data.currency_symbol,
        ts: Date.now(),
        customCard: customCardState.value,
        currencyId: selectedCurrencyId.value,
        walletOptions: walletOptions.value
      })
    } catch {
      showToast('Error al obtener el precio del cartón', 'error')
      cardPrice.value = 0
    } finally {
      loadingPrice.value = false
    }
  }

  // ── API pública ───────────────────────────────────────────────────────────

  /** Cambia la billetera (moneda) con la que paga y recalcula el precio en esa moneda. */
  async function selectWallet(currencyId: string): Promise<void> {
    if (!selectedRoom.value || currencyId === selectedCurrencyId.value) return
    await _fetchPlayerCardPrice(selectedRoom.value, currencyId)
  }

  /**
     * Pre-carga el precio del cartón en segundo plano al pasar el cursor / abrir
     * el modal de info, para que cuando el usuario presione "Comprar" ya esté listo.
     */
  async function prefetch(room: BingoGameRoom): Promise<void> {
    if (!isPlayer.value) return
    if (_cachedPrice(room.id) || _inflight.has(room.id)) return
    try {
      const data = await _fetchPlayerCardPriceHttp(room)
      _priceCache.set(room.id, {
        price: data.card_price,
        symbol: data.currency_symbol,
        ts: Date.now(),
        customCard: _extractCustomCardState(data),
        currencyId: data.currency_id ?? null,
        walletOptions: data.wallet_options ?? []
      })
    } catch {
      // silencioso — es una optimización, no crítico
    }
  }

  /**
     * Abre el modal de compra. Si el precio ya está en caché (gracias a prefetch),
     * el paso 'loading' dura ~0ms.
     */
  async function open(room: BingoGameRoom): Promise<void> {
    // Comercios y vendedores no compran cartones para sí mismos: venden a
    // jugadores externos desde el punto de venta (backend: no hay endpoint).
    if (!isPlayer.value) {
      showToast('Para vender cartones a un jugador usá "Generar Cartón".', 'info')
      return
    }

    selectedRoom.value = room
    selectedCountry.value = null
    cardCount.value = 1
    specialCount.value = 0
    customizeCard.value = false
    activeCardIndex.value = 0
    customCardNumbers.value = _buildEmptyMatrices(1, room.config?.game_variant)
    manualEditsPerCard.value = [false]
    customCardState.value = { ...EMPTY_CUSTOM_CARD_STATE }

    if (isPlayer.value) {
      // Precio en caché → paso inmediato; si no → fetch único
      const cached = _cachedPrice(room.id)
      if (cached) {
        cardPrice.value = cached.price
        currencySymbol.value = cached.symbol
        customCardState.value = cached.customCard
        selectedCurrencyId.value = cached.currencyId
        walletOptions.value = cached.walletOptions
        step.value = 'confirm'
        isOpen.value = true
      } else {
        cardPrice.value = 0
        step.value = 'loading'
        isOpen.value = true
        await _fetchPlayerCardPrice(room)
      }
    } else {
      cardPrice.value = 0
      step.value = 'loading'
      isOpen.value = true
      await _fetchCountries(room)
    }
  }

  function close(): void {
    isOpen.value = false
    step.value = 'loading'
    selectedRoom.value = null
    selectedCountry.value = null
    countries.value = []
    customizeCard.value = false
    customCardNumbers.value = []
    manualEditsPerCard.value = []
    activeCardIndex.value = 0
  }

  function toggleCustomize(): void {
    if (!canCustomize.value) return
    customizeCard.value = !customizeCard.value
    activeCardIndex.value = 0
    if (selectedRoom.value) {
      customCardNumbers.value = _buildEmptyMatrices(cardCount.value, selectedRoom.value.config?.game_variant)
    }
    manualEditsPerCard.value = Array(cardCount.value).fill(false)
  }

  /**
     * Si el cartón personalizado quedó incompleto, pregunta al usuario si desea
     * autocompletar las casillas faltantes o cancelar para seguir editando.
     * Devuelve true si la compra puede continuar (completo o ya autocompletado).
     */
  async function confirmIncompleteCustomCard(
    missingCount: number,
    autoFill: () => void
  ): Promise<boolean> {
    if (!customizeCard.value || missingCount === 0) return true

    const result = await Swal.fire({
      title: 'Cartón incompleto',
      text: `Faltan ${missingCount} casilla${missingCount === 1 ? '' : 's'} por elegir. ¿Deseas autocompletarlas al azar o seguir editando?`,
      icon: 'warning',
      showCancelButton: true,
      confirmButtonText: 'Autocompletar',
      cancelButtonText: 'Seguir editando',
      confirmButtonColor: '#2af598',
      cancelButtonColor: '#6c757d',
      ...SWAL_DARK
    })

    if (!result.isConfirmed) return false

    autoFill()
    return true
  }

  async function selectCountry(country: BingoAvailableCountry): Promise<void> {
    selectedCountry.value = country
    if (!selectedRoom.value) return
    await _fetchCardPrice(selectedRoom.value, country.id)
  }

  function nextStep(): void {
    if (step.value === 'country') step.value = 'confirm'
  }

  function prevStep(): void {
    if (step.value === 'confirm') step.value = 'country'
  }

  function _resizeMatrices(n: number): void {
    if (!customizeCard.value) return
    const variant = selectedRoom.value?.config?.game_variant
    const current = customCardNumbers.value
    const edits   = manualEditsPerCard.value
    if (n > current.length) {
      customCardNumbers.value  = [...current, ..._buildEmptyMatrices(n - current.length, variant)]
      manualEditsPerCard.value = [...edits, ...Array(n - edits.length).fill(false)]
    } else {
      customCardNumbers.value  = current.slice(0, n)
      manualEditsPerCard.value = edits.slice(0, n)
    }
    if (activeCardIndex.value >= n) activeCardIndex.value = n - 1
  }

  function increment(): void {
    if (cardCount.value < MAX_CARDS) { cardCount.value++; _resizeMatrices(cardCount.value) }
  }

  function decrement(): void {
    if (cardCount.value > MIN_CARDS) { cardCount.value--; _resizeMatrices(cardCount.value) }
  }

  function setCardCount(value: number): void {
    cardCount.value = Math.min(MAX_CARDS, Math.max(MIN_CARDS, Math.floor(value) || MIN_CARDS))
    _resizeMatrices(cardCount.value)
  }

  async function purchase(
    onSuccess?: (result: { prizePool: number; cardCount: number }) => void
  ): Promise<void> {
    if (purchasing.value || !selectedRoom.value) return

    if (!isPlayer.value && !selectedCountry.value) {
      showToast('Debes seleccionar un país', 'error')
      return
    }

    if (exceedsCustomCardLimit.value) {
      showToast(
        `Con ${cardCount.value} cartón(es) solo puedes personalizar ${maxCustomCardsAllowed.value}.`,
        'error'
      )
      return
    }

    // Invalidar caché antes del intento — el precio puede cambiar
    // independientemente del resultado (compra parcial, error de stock, etc.)
    const cacheKey = selectedRoom.value.id
    const routeKey = _bingoCardKey(selectedRoom.value)
    _priceCache.delete(cacheKey)
    if (selectedCurrencyId.value) _priceCache.delete(_priceKey(cacheKey, selectedCurrencyId.value))

    try {
      purchasing.value = true

      // Solo jugadores compran desde las salas (ver useGameRoomRoles.canBuy):
      // el endpoint de compra de comercio/vendedor ya no existe.
      const endpoint = `/bingo/game-rooms/${routeKey}/player-buy`

      // Solo enviar matrices con edición manual real (null = cartón aleatorio, no se envía)
      const matricesToSend = effectiveCustomMatrices.value.filter((m): m is CardMatrix => m !== null)

      const payload = isPlayer.value
        ? {
          card_count: cardCount.value,
          // Precio unitario que el jugador está viendo: si cambió, el servidor responde 409
          expected_card_price: cardPrice.value,
          ...(effectiveSpecialCount.value > 0 ? { special_count: effectiveSpecialCount.value } : {}),
          ...(selectedCurrencyId.value ? { currency_id: selectedCurrencyId.value } : {}),
          ...(canCustomize.value && customizeCard.value && matricesToSend.length > 0
            ? { custom_numbers: matricesToSend }
            : {})
        }
        : { card_count: cardCount.value, country_id: selectedCountry.value!.id }


      // Clave de idempotencia por intento: si la respuesta se pierde (corte de red) y el jugador reintenta la misma
      // compra, el servidor devuelve el resultado del primer intento en vez de cobrar otra vez.
      const signature = JSON.stringify([endpoint, payload])
      if (!purchaseAttempt || purchaseAttempt.signature !== signature) {
        purchaseAttempt = { signature, key: crypto.randomUUID() }
      }

      const { data } = await backendClient.post<BingoCardPurchaseResponse>(endpoint, payload, {
        headers: { 'Idempotency-Key': purchaseAttempt.key }
      })
      purchaseAttempt = null

      showToast(data.message, data.type)

      if (data.type === 'success') {
        onSuccess?.({ prizePool: data.prize_pool ?? 0, cardCount: data.card_count ?? cardCount.value })
        close()
      }
    } catch (err: any) {
      // Con respuesta del servidor el intento terminó (error de negocio): un reintento es una compra nueva.
      // Sin respuesta (red) se conserva la clave: reintentar es seguro.
      if (err?.response) purchaseAttempt = null
      showToast(err?.response?.data?.message ?? 'Error al generar los cartones', 'error')

      // 409 (precio cambiado o compra repetida): recargar el precio vigente para que
      // el jugador vea el monto actual y pueda confirmar de nuevo en vez de repetir el error.
      if (isPlayer.value && err?.response?.status === 409 && selectedRoom.value) {
        await _fetchPlayerCardPrice(selectedRoom.value, selectedCurrencyId.value)
      }
    } finally {
      purchasing.value = false
    }
  }

  return {
    isOpen,
    step,
    selectedRoom,
    countries,
    loadingCountries,
    selectedCountry,
    cardPrice,
    currencySymbol,
    loadingPrice,
    walletOptions,
    selectedCurrencyId,
    selectWallet,
    cardCount,
    purchasing,
    totalAmount,
    allowSpecial,
    maxSpecialAllowed,
    specialUnitPrice,
    effectiveSpecialCount,
    setSpecialCount,
    canAdvance,
    isPlayer,
    customizeCard,
    customCardNumbers,
    manualEditsPerCard,
    activeCardIndex,
    canCustomize,
    configLoading,
    customCardState,
    customPricePct,
    maxCustomCardsAllowed,
    allowMoveFreeSpace,
    moveFreeSpacePricePct,
    customPricePerCardWithMovedFreeSpace,
    exceedsCustomCardLimit,
    manualCardCount,
    basePricePerCard,
    customPricePerCard,
    effectiveCustomMatrices,
    toggleCustomize,
    confirmIncompleteCustomCard,
    open,
    prefetch,
    close,
    selectCountry,
    nextStep,
    prevStep,
    increment,
    decrement,
    setCardCount,
    purchase
  }
}
