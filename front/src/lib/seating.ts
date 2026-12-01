/** Seat plans, as served by GET /api/venues/{id}/plan and GET /api/events/{id}/seat_map (plain JSON). */

export type PlanSeat = {
  /** Physical seat id (organizer / admin editors). */
  id: string
  number: number
  active: boolean
  /** Event seat map only: */
  eventSeatId?: string | null
  ticketTypeId?: string | null
  taken?: boolean
}

export type PlanRow = { label: string; index: number; seats: PlanSeat[] }

export type PlanSection = {
  id: string
  name: string
  position: number
  originX: number
  originY: number
  firstRow: string
  rowCount: number
  seatsPerRow: number
  rows: PlanRow[]
}

export type PlanVenue = { id: string; name: string; stageLabel: string | null; capacity: number }

export type VenuePlan = { venue: PlanVenue; sections: PlanSection[] }

export type SeatMapTicketType = {
  id: string
  name: string
  priceCents: number
  color: string | null
  maxPerOrder: number
  remaining: number
  available: boolean
}

export type EventSeatMap = VenuePlan & { currency: string; ticketTypes: SeatMapTicketType[] }

/** "Parterre · Rang C · Siège 12", same label as the API prints on tickets. */
export function seatLabel(section: PlanSection, row: PlanRow, seat: PlanSeat): string {
  return `${section.name} · Rang ${row.label} · Siège ${seat.number}`
}
