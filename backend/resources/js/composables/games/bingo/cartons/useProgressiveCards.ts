import { computed, ref, type ComputedRef, type Ref } from 'vue'

/** Cartones que se dibujan de entrada; un vendedor con cientos de cartones no debe montarlos todos de golpe. */
export const CARDS_PAGE_SIZE = 60

export interface ProgressiveCards<T> {
  /** Cartones a dibujar: los primeros `pageSize` y, siempre, los prioritarios (ganadores) que queden fuera. */
  visible: ComputedRef<T[]>
  /** Cuántos cartones siguen ocultos. */
  hiddenCount: ComputedRef<number>
  expanded: Ref<boolean>
  revealAll: () => void
}

/**
 * Dibujo progresivo de la lista de cartones: sin esto cada ficha cantada re-evaluaba y re-pintaba todos
 * los cartones del jugador. Los cartones prioritarios (ganadores) nunca se ocultan, aunque estén lejos.
 * El orden original se conserva.
 */
export function useProgressiveCards<T>(
  cards: () => T[],
  isPriority: (card: T) => boolean,
  pageSize: number = CARDS_PAGE_SIZE
): ProgressiveCards<T> {
  const expanded = ref(false)

  const visible = computed(() => {
    const all = cards()
    if (expanded.value || all.length <= pageSize) return all
    return all.filter((card, index) => index < pageSize || isPriority(card))
  })

  const hiddenCount = computed(() => Math.max(0, cards().length - visible.value.length))

  function revealAll() {
    expanded.value = true
  }

  return { visible, hiddenCount, expanded, revealAll }
}
