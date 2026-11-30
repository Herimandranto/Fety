import type { EventStatus } from './types'

export type EventStats = {
  id: string
  title: string
  status: EventStatus
  startsAt: string
  timezone: string
  currency: string
  sales: {
    summary: {
      capacity: number
      sold: number
      held: number
      available: number
      fillRate: number
      orders: Record<'pending' | 'paid' | 'cancelled' | 'expired' | 'refunded', number>
      grossCents: number
      refundedCents: number
      netCents: number
      discountCents: number
      averageOrderCents: number
    }
    ticketTypes: {
      id: string
      name: string
      priceCents: number
      quota: number
      sold: number
      held: number
      available: number
      fillRate: number
      revenueCents: number
    }[]
    salesByDay: { date: string; orders: number; tickets: number; revenueCents: number }[]
    computedAt: string
  }
  attendance: {
    ticketsIssued: number
    checkedIn: number
    notYetArrived: number
    checkInRate: number
    lastCheckInAt?: string | null
    checkInsBySlot: { startsAt: string; entries: number }[]
  }
}

export type OrganizerDashboard = {
  eventsByStatus: Record<EventStatus, number>
  ticketsSold: number
  revenue: { currency: string; paidOrders: number; netCents: number; refundedCents: number }[]
  upcomingEvents: { id: string; title: string; startsAt: string; capacity: number; sold: number; fillRate: number }[]
  computedAt: string
}
