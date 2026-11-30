import { Link } from 'react-router'
import { money, shortDate } from '../lib/format'
import { CATEGORIES, type EventSummary } from '../lib/types'
import { Badge } from './ui'

export function EventCard({ event }: { event: EventSummary }) {
  return (
    <Link to={`/e/${event.slug}`} className="card group flex flex-col overflow-hidden transition hover:-translate-y-0.5 hover:shadow-md">
      <div className="relative aspect-[1200/630] bg-slate-200">
        {event.coverImageUrl && (
          <img src={event.coverImageUrl} alt="" loading="lazy" className="size-full object-cover transition group-hover:scale-[1.02]" />
        )}
        <div className="absolute left-3 top-3 rounded-lg bg-white/95 px-2.5 py-1 text-center shadow">
          <div className="text-xs font-semibold uppercase text-brand-600">{shortDate(event.startsAt, event.timezone).split(' ')[1]}</div>
          <div className="text-lg font-bold leading-none text-ink">{shortDate(event.startsAt, event.timezone).split(' ')[0]}</div>
        </div>
      </div>
      <div className="flex flex-1 flex-col gap-2 p-4">
        <div className="flex items-center gap-2">
          <Badge tone="brand">{CATEGORIES[event.category]}</Badge>
          {event.soldOut && <Badge tone="red">Complet</Badge>}
        </div>
        <h3 className="font-semibold text-ink group-hover:text-brand-700">{event.title}</h3>
        <p className="text-sm text-slate-500">
          {event.venue.name} · {event.venue.city}
        </p>
        <p className="mt-auto pt-2 text-sm font-semibold text-ink">
          {event.minPriceCents === null ? '—' : event.minPriceCents === 0 ? 'Gratuit' : `dès ${money(event.minPriceCents, event.currency)}`}
        </p>
      </div>
    </Link>
  )
}
