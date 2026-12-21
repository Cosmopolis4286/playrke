/** Estructura mínima que el backend serializa en toFrontendFormat(). */
export interface BingoCard {
  id: string
  serialNumber: string
  cardMatrix: Record<string, (number | null)[]>
  /** Cartón especial (dorado): comprado con recargo; solo presentación, no cambia las probabilidades. */
  isSpecial?: boolean
}

export type CartonFilter = 'all' | 'hot' | 'win'
