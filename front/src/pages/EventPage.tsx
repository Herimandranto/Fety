import { useState, type ReactNode } from 'react'
import { Link, useParams } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { api, apiJson, type Collection } from '../lib/api'
import type { EventSeatMap } from '../lib/seating'
import { SeatPicker } from '../components/SeatPicker'
import { eventDate, fromPrice, money } from '../lib/format'
import { CATEGORIES, type EventDetail } from '../lib/types'
import { Badge, ErrorBox, Spinner } from '../components/ui'
import { TicketPicker, type PickedSeat } from '../components/TicketPicker'
import { MapPinIcon, TicketIcon } from '../components/icons'

export function EventPage() {
  const { slug = '' } = useParams()
  const [picked, setPicked] = useState<PickedSeat[]>([])

  const { data: event, isPending, error } = useQuery({
    queryKey: ['event', slug],
    queryFn: async () => {
      const found = await api<Collection<{ id: string }>>(`/api/events?slug=${encodeURIComponent(slug)}`)
      const id = found.member[0]?.id
      return id ? api<EventDetail>(`/api/events/${id}`) : null
    },
  })

  // Numbered seats: the plan, refreshed every 15 s so seats taken by others turn grey.
  const seated = !!event && event.status === 'published' && event.ticketTypes.some((t) => t.kind === 'seated')
  const seatMap = useQuery({
    queryKey: ['seat-map', event?.id],
    queryFn: () => apiJson<EventSeatMap>(`/api/events/${event!.id}/seat_map`),
    enabled: seated,
    refetchInterval: 15_000,
  })

  function toggleSeat(seat: PickedSeat) {
    setPicked((current) => (current.some((p) => p.eventSeatId === seat.eventSeatId) ? current.filter((p) => p.eventSeatId !== seat.eventSeatId) : [...current, seat]))
  }

  function onSeatsConflict() {
    setPicked([])
    void seatMap.refetch()
  }

  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />
  if (!event) {
    return (
      <div className="py-16 text-center">
        <p className="text-fg-soft">Cet événement n'existe pas ou n'est plus en vente.</p>
        <Link to="/" className="btn-ghost mt-4">
          Retour au catalogue
        </Link>
      </div>
    )
  }

  const mapUrl =
    event.venue.latitude != null && event.venue.longitude != null
      ? `https://www.openstreetmap.org/?mlat=${event.venue.latitude}&mlon=${event.venue.longitude}#map=17/${event.venue.latitude}/${event.venue.longitude}`
      : null

  return (
    <article className="space-y-10">
      {/* Banner: blurred cover as backdrop, sharp cover on the right. */}
      <header className="relative -mx-4 -mt-8 overflow-hidden sm:mx-0 sm:mt-0 sm:rounded-3xl">
        {event.coverImageUrl && (
          <img src={event.coverImageUrl} alt="" aria-hidden className="absolute inset-0 size-full scale-110 object-cover opacity-40 blur-2xl" />
        )}
        <div className="absolute inset-0 bg-gradient-to-t from-canvas via-canvas/60 to-transparent" />
        <div className="relative grid items-end gap-8 px-6 py-10 sm:px-10 md:grid-cols-[1fr_minmax(0,420px)]">
          <div className="space-y-4">
            <Link to="/" className="text-sm text-muted hover:text-white">
              ← Tous les événements
            </Link>
            <div className="flex gap-2">
              <Badge tone="brand">{CATEGORIES[event.category]}</Badge>
              {event.status === 'cancelled' && <Badge tone="red">Annulé</Badge>}
              {event.soldOut && <Badge tone="slate">Complet</Badge>}
            </div>
            <h1 className="text-4xl font-bold uppercase leading-[0.95] text-white sm:text-5xl">{event.title}</h1>
            <p className="text-lg font-medium text-brand-300 first-letter:uppercase">{eventDate(event.startsAt, event.timezone)}</p>
            <p className="text-fg-soft">
              {event.venue.name} — {event.venue.city}
            </p>
          </div>
          {event.coverImageUrl && (
            <img src={event.coverImageUrl} alt="" className="aspect-[4/3] w-full rounded-2xl object-cover shadow-2xl shadow-black/60 ring-1 ring-white/10" />
          )}
        </div>
      </header>

      <div className="grid gap-10 lg:grid-cols-[minmax(0,1fr)_380px]">
        <div className="min-w-0 space-y-8">
          {seated && (
            <section className="space-y-3">
              <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-xl font-bold text-fg">Choisissez vos places</h2>
                <span className="text-sm text-muted">{picked.length} place(s) sélectionnée(s)</span>
              </div>
              {seatMap.isPending ? <Spinner label="Chargement du plan…" /> : seatMap.error ? <ErrorBox error={seatMap.error} /> : <SeatPicker map={seatMap.data} picked={picked} onToggle={toggleSeat} />}
            </section>
          )}

          <section className="space-y-3">
            <h2 className="text-xl font-bold text-fg">À propos</h2>
            <div className="whitespace-pre-line leading-relaxed text-fg-soft">{event.description}</div>
          </section>

          <section className="grid gap-4 sm:grid-cols-2">
            <InfoTile icon={<MapPinIcon className="size-4 text-brand-400" />} title="Lieu">
              {event.venue.name}
              <br />
              {event.venue.address}, {event.venue.city}
              {mapUrl && (
                <a className="mt-2 block font-medium text-brand-400 hover:underline" href={mapUrl} target="_blank" rel="noreferrer">
                  Voir sur la carte ↗
                </a>
              )}
            </InfoTile>
            <InfoTile icon={<TicketIcon className="size-4 text-brand-400" />} title="Organisateur">
              {event.organizer.displayName}
              <br />
              Billets PDF avec QR code, envoyés par e-mail.
            </InfoTile>
          </section>
        </div>

        <aside className="lg:sticky lg:top-24 lg:self-start">
          <div className="card p-6 shadow-2xl shadow-black/40">
            <div className="mb-4 flex items-baseline justify-between gap-3">
              <h2 className="text-xl font-bold text-fg">Billets</h2>
              <span className="text-sm font-semibold text-brand-300">{fromPrice(event.minPriceCents, event.currency)}</span>
            </div>
            {event.status === 'published' ? (
              <TicketPicker
                event={event}
                seats={picked}
                onRemoveSeat={(id) => setPicked((current) => current.filter((p) => p.eventSeatId !== id))}
                onSeatsConflict={onSeatsConflict}
              />
            ) : (
              <p className="text-sm text-fg-soft">
                {event.status === 'cancelled' ? `Événement annulé${event.cancellationReason ? ` : ${event.cancellationReason}` : '.'}` : 'Billetterie fermée.'}
              </p>
            )}
            {event.minPriceCents !== null && event.minPriceCents > 0 && (
              <p className="mt-4 text-xs text-muted">Prix TTC. Places à partir de {money(event.minPriceCents, event.currency)}.</p>
            )}
          </div>
        </aside>
      </div>
    </article>
  )
}

function InfoTile({ icon, title, children }: { icon: ReactNode; title: string; children: ReactNode }) {
  return (
    <div className="card p-5 text-sm leading-relaxed text-fg-soft">
      <p className="mb-2 flex items-center gap-2 font-semibold text-fg">
        {icon} {title}
      </p>
      {children}
    </div>
  )
}
