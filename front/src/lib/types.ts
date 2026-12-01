export type Role = 'ROLE_USER' | 'ROLE_ORGANIZER' | 'ROLE_ADMIN'

export type User = {
  id: string
  email: string
  firstName: string
  lastName: string
  organizationName: string | null
  roles: Role[]
}

export type Category = 'concert' | 'festival' | 'theatre' | 'sport' | 'conference' | 'workshop' | 'other'

export const CATEGORIES: Record<Category, string> = {
  concert: 'Concert',
  festival: 'Festival',
  theatre: 'Théâtre',
  sport: 'Sport',
  conference: 'Conférence',
  workshop: 'Atelier',
  other: 'Autre',
}

/** Reusable ticket category of an organizer (VIP, Or, Fan zone…). */
export type TicketCategory = {
  '@id'?: string
  id: string
  name: string
  color: string
  description?: string | null
  position?: number
  archived?: boolean
}

/** seated: buyers pick numbered seats on the plan · general: a quantity (fan zone, standing). */
export type TicketKind = 'seated' | 'general'

export type TicketType = {
  '@id'?: string
  id: string
  name: string
  kind: TicketKind
  category?: Pick<TicketCategory, 'id' | 'name' | 'color'>
  description?: string | null
  priceCents: number
  maxPerOrder?: number
  salesStartAt?: string | null
  salesEndAt?: string | null
  remaining: number
  available: boolean
  /** Back-office only (event:owner). */
  quota?: number
  sold?: number
}

export type Venue = {
  '@id'?: string
  id?: string
  name: string
  capacity?: number
  /** Numbered seats on the plan; 0 = general admission only. */
  seatCount?: number
  stageLabel?: string | null
  address?: string
  city: string
  country: string
  latitude?: number | null
  longitude?: number | null
}

export type EventStatus = 'draft' | 'published' | 'cancelled' | 'completed'

export type EventSummary = {
  id: string
  title: string
  slug: string
  category: Category
  startsAt: string
  endsAt: string
  timezone: string
  currency: string
  coverImageUrl: string | null
  status: EventStatus
  venue: Venue
  organizer: { displayName: string }
  ticketTypes: TicketType[]
  minPriceCents: number | null
  soldOut: boolean
}

export type EventDetail = EventSummary & {
  description: string
  publishedAt: string | null
  cancellationReason?: string | null
}
