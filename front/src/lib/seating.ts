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
  /** Block color (#rrggbb): background tint and label on the plan. */
  color: string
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

/** Suggested block colors (admin), readable on the dark plan. */
export const SECTION_PALETTE = ['#7c3aed', '#0891b2', '#d97706', '#16a34a', '#db2777', '#2563eb', '#dc2626', '#64748b']

type Box = Pick<PlanSection, 'originX' | 'originY' | 'rowCount' | 'seatsPerRow'>

/**
 * Grid cells a block takes, same rule as the API: its seats, the row-label
 * column on the left and the name line above (exclusive upper bounds).
 */
export function footprint(s: Box) {
  return { x1: s.originX - 1, y1: s.originY, x2: s.originX + s.seatsPerRow, y2: s.originY + s.rowCount + 1 }
}

export function overlaps(a: Box, b: Box): boolean {
  const p = footprint(a)
  const q = footprint(b)
  return p.x1 < q.x2 && q.x1 < p.x2 && p.y1 < q.y2 && q.y1 < p.y2
}

/** Free spots for a new block: right of the plan (top-aligned) or below it (left-aligned). */
export function freeSpots(sections: Box[]): { right: { originX: number; originY: number }; below: { originX: number; originY: number } } {
  if (sections.length === 0) return { right: { originX: 0, originY: 0 }, below: { originX: 0, originY: 0 } }
  const right = Math.max(...sections.map((s) => footprint(s).x2))
  const bottom = Math.max(...sections.map((s) => footprint(s).y2))
  return { right: { originX: right + 1, originY: 0 }, below: { originX: 0, originY: bottom + 1 } }
}
