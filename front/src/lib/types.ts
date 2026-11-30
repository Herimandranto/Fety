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

export type TicketType = {
  id: string
  name: string
  description?: string | null
  priceCents: number
  maxPerOrder?: number
  remaining: number
  available: boolean
}

export type Venue = {
  name: string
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
