import { Link } from 'react-router'
import { dayAndTime, fromPrice } from '../lib/format'
import { CATEGORIES, type EventSummary } from '../lib/types'

/** Fewer seats than this left in total: show "Dernières places". */
const FEW_LEFT = 50

export function remainingSeats(event: EventSummary): number {
  return event.ticketTypes.reduce((sum, t) => sum + (t.available ? t.remaining : 0), 0)
}

export function EventCard({ event, className = '' }: { event: EventSummary; className?: string }) {
  const left = remainingSeats(event)

  return (
    <Link to={`/e/${event.slug}`} className={`group flex flex-col gap-3 ${className}`}>
      <div className="relative aspect-[4/3] overflow-hidden rounded-2xl bg-surface-2 ring-1 ring-white/5">
        {event.coverImageUrl ? (
          <img
            src={event.coverImageUrl}
            alt=""
            loading="lazy"
            className="size-full object-cover transition duration-500 group-hover:scale-105"
          />
        ) : (
          <div className="size-full bg-gradient-to-br from-brand-600/40 via-surface-2 to-accent/30" />
        )}
        <div className="absolute inset-0 bg-gradient-to-t from-black/60 via-transparent to-transparent" />
        <span className="absolute left-3 top-3 rounded-full bg-black/60 px-2.5 py-1 text-xs font-semibold text-white backdrop-blur">
          {CATEGORIES[event.category]}
        </span>
        {event.soldOut ? (
          <span className="absolute right-3 top-3 rounded-full bg-white px-2.5 py-1 text-xs font-bold text-black">Complet</span>
        ) : (
          left > 0 &&
          left <= FEW_LEFT && (
            <span className="absolute right-3 top-3 rounded-full bg-brand-500 px-2.5 py-1 text-xs font-bold text-white">Dernières places</span>
          )
        )}
      </div>
      <div className="space-y-1 px-0.5">
        <p className="text-xs font-semibold uppercase tracking-wide text-brand-400">{dayAndTime(event.startsAt, event.timezone)}</p>
        <h3 className="line-clamp-2 text-lg font-bold leading-snug text-fg transition group-hover:text-brand-300">{event.title}</h3>
        <p className="text-sm text-muted">
          {event.venue.name} · {event.venue.city}
        </p>
        <p className="pt-1 text-sm font-semibold text-fg">{fromPrice(event.minPriceCents, event.currency)}</p>
      </div>
    </Link>
  )
}
