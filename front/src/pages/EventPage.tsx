import { Link, useParams } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { api, type Collection } from '../lib/api'
import { eventDate, money } from '../lib/format'
import { CATEGORIES, type EventDetail } from '../lib/types'
import { Badge, ErrorBox, Spinner } from '../components/ui'
import { TicketPicker } from '../components/TicketPicker'

export function EventPage() {
  const { slug = '' } = useParams()

  const { data: event, isPending, error } = useQuery({
    queryKey: ['event', slug],
    queryFn: async () => {
      const found = await api<Collection<{ id: string }>>(`/api/events?slug=${encodeURIComponent(slug)}`)
      const id = found.member[0]?.id
      return id ? api<EventDetail>(`/api/events/${id}`) : null
    },
  })

  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />
  if (!event) {
    return (
      <div className="py-16 text-center">
        <p className="text-slate-600">Cet événement n'existe pas ou n'est plus en vente.</p>
        <Link to="/" className="btn-ghost mt-4">
          Retour au catalogue
        </Link>
      </div>
    )
  }

  return (
    <article className="grid gap-8 lg:grid-cols-[1fr_380px]">
      <div className="space-y-6">
        {event.coverImageUrl && <img src={event.coverImageUrl} alt="" className="aspect-[1200/630] w-full rounded-2xl object-cover" />}
        <div className="space-y-3">
          <div className="flex gap-2">
            <Badge tone="brand">{CATEGORIES[event.category]}</Badge>
            {event.status === 'cancelled' && <Badge tone="red">Annulé</Badge>}
          </div>
          <h1 className="text-3xl font-bold text-ink">{event.title}</h1>
          <p className="text-slate-600">
            <span className="first-letter:uppercase">{eventDate(event.startsAt, event.timezone)}</span>
            <br />
            {event.venue.name}, {event.venue.address} — {event.venue.city}
          </p>
          <p className="text-sm text-slate-500">Organisé par {event.organizer.displayName}</p>
        </div>
        <div className="whitespace-pre-line leading-relaxed text-slate-700">{event.description}</div>
        {event.venue.latitude != null && event.venue.longitude != null && (
          <a
            className="text-sm font-medium text-brand-700 hover:underline"
            href={`https://www.openstreetmap.org/?mlat=${event.venue.latitude}&mlon=${event.venue.longitude}#map=17/${event.venue.latitude}/${event.venue.longitude}`}
            target="_blank"
            rel="noreferrer"
          >
            Voir la salle sur la carte ↗
          </a>
        )}
      </div>

      <aside className="lg:sticky lg:top-24 lg:self-start">
        <div className="card p-5">
          <h2 className="mb-4 text-lg font-semibold text-ink">Billets</h2>
          {event.status === 'published' ? (
            <TicketPicker event={event} />
          ) : (
            <p className="text-sm text-slate-600">
              {event.status === 'cancelled' ? `Événement annulé${event.cancellationReason ? ` : ${event.cancellationReason}` : '.'}` : 'Billetterie fermée.'}
            </p>
          )}
          {event.minPriceCents !== null && event.minPriceCents > 0 && (
            <p className="mt-4 text-xs text-slate-500">Prix TTC. Places à partir de {money(event.minPriceCents, event.currency)}.</p>
          )}
        </div>
      </aside>
    </article>
  )
}
