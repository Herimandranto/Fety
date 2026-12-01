export type OrderStatus = 'pending' | 'paid' | 'cancelled' | 'expired' | 'refunded'

export type OrderEvent = {
  id: string
  title: string
  slug: string
  startsAt: string
  endsAt: string
  timezone: string
  coverImageUrl: string | null
}

export type Order = {
  id: string
  reference: string
  event: OrderEvent
  status: OrderStatus
  items: { id: string; label: string; quantity: number; unitPriceCents: number; lineTotalCents: number; seatLabels?: string[] }[]
  subtotalCents: number
  discountCents: number
  totalCents: number
  currency: string
  expiresAt: string
  paidAt: string | null
  orderedAt: string
}

export type Ticket = {
  id: string
  event: OrderEvent
  code: string
  holderName: string | null
  status: 'valid' | 'used' | 'cancelled'
  issuedAt: string
  ticketTypeLabel: string
  orderReference: string
  /** Sequential within the event, whatever the category. */
  number: number
  categoryName?: string
  categoryColor?: string
  /** Numbered seat; absent for general admission. */
  seatLabel?: string
}

/** "N° 000154" */
export const ticketNumber = (n: number) => `N° ${String(n).padStart(6, '0')}`

export const ORDER_STATUS: Record<OrderStatus, { label: string; tone: 'amber' | 'green' | 'slate' | 'red' }> = {
  pending: { label: 'En attente de paiement', tone: 'amber' },
  paid: { label: 'Payée', tone: 'green' },
  cancelled: { label: 'Annulée', tone: 'slate' },
  expired: { label: 'Expirée', tone: 'slate' },
  refunded: { label: 'Remboursée', tone: 'red' },
}
