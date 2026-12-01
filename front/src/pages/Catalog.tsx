import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { api, type Collection } from '../lib/api'
import { dayAndTime, fromPrice } from '../lib/format'
import { CATEGORIES, type Category, type EventSummary } from '../lib/types'
import { EventCard } from '../components/EventCard'
import { ErrorBox, Spinner } from '../components/ui'
import { SearchIcon } from '../components/icons'

const PER_PAGE = 9
const WEEK_MS = 7 * 24 * 3600 * 1000

export function Catalog() {
  // Filters live in the URL: shareable, and the back button works.
  const [params, setParams] = useSearchParams()
  const q = params.get('q') ?? ''
  const category = params.get('category') ?? ''
  const page = Number(params.get('page') ?? 1)
  const [search, setSearch] = useState(q)
  const browsing = !q && !category
  // End of "this week", rounded to the hour so the query key stays stable between renders.
  const [weekEnd] = useState(() => new Date(Math.ceil(Date.now() / 3_600_000) * 3_600_000 + WEEK_MS))

  // Debounced search: one request when the user stops typing, not one per key.
  useEffect(() => {
    const timer = setTimeout(() => update({ q: search }), 300)
    return () => clearTimeout(timer)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [search])

  function update(changes: Record<string, string>) {
    setParams((current) => {
      const next = new URLSearchParams(current)
      for (const [key, value] of Object.entries(changes)) value ? next.set(key, value) : next.delete(key)
      if (!('page' in changes)) next.delete('page')
      return next
    }, { replace: true })
  }

  const query = new URLSearchParams({ itemsPerPage: String(PER_PAGE), page: String(page) })
  if (q) query.set('q', q)
  if (category) query.set('category', category)
  // Without filters, this week's events are in the rail above: the grid shows what comes after.
  if (browsing) query.set('startsAt[gte]', weekEnd.toISOString())

  const { data, isPending, error, isPlaceholderData } = useQuery({
    queryKey: ['events', query.toString()],
    queryFn: () => api<Collection<EventSummary>>(`/api/events?${query}`),
    placeholderData: keepPreviousData,
  })

  // Unfiltered upcoming events feed the hero and the "this week" rail.
  const upcoming = useQuery({
    queryKey: ['events', 'upcoming'],
    queryFn: () => api<Collection<EventSummary>>('/api/events?itemsPerPage=12'),
  })
  const featured = pickFeatured(upcoming.data?.member ?? [])
  const thisWeek = (upcoming.data?.member ?? []).filter((e) => {
    const startsAt = new Date(e.startsAt)
    return startsAt.getTime() > Date.now() && startsAt < weekEnd
  })

  const pages = data ? Math.max(1, Math.ceil(data.totalItems / PER_PAGE)) : 1

  return (
    <div className="space-y-12">
      {featured ? <Hero event={featured} /> : <div className="-mt-8 mx-[calc(50%-50vw)] h-[28rem] animate-pulse bg-surface sm:h-[34rem] lg:h-[min(44rem,78vh)]" />}

      <section className="space-y-5">
        <div className="relative">
          <SearchIcon className="pointer-events-none absolute left-4 top-1/2 size-5 -translate-y-1/2 text-muted" />
          <input
            className="input rounded-full py-3.5 pl-12 text-base"
            type="search"
            placeholder="Artiste, événement, salle, ville…"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            aria-label="Rechercher"
          />
        </div>
        <div className="rail">
          <CategoryChip active={!category} onClick={() => update({ category: '' })}>
            Tout
          </CategoryChip>
          {(Object.keys(CATEGORIES) as Category[]).map((c) => (
            <CategoryChip key={c} active={category === c} onClick={() => update({ category: c })}>
              {CATEGORIES[c]}
            </CategoryChip>
          ))}
        </div>
      </section>

      {browsing && page === 1 && thisWeek.length > 0 && (
        <section className="space-y-4">
          <SectionTitle kicker="Ne ratez pas">Cette semaine</SectionTitle>
          <div className="rail -mx-4 px-4">
            {thisWeek.map((event) => (
              <EventCard key={event.id} event={event} className="w-72 shrink-0 snap-start" />
            ))}
          </div>
        </section>
      )}

      <section className="space-y-6">
        <div className="flex items-end justify-between gap-4">
          <SectionTitle kicker={category ? CATEGORIES[category as Category] : q ? `« ${q} »` : 'Agenda'}>
            {q || category ? 'Résultats' : thisWeek.length > 0 ? 'Prochainement' : 'Tous les événements'}
          </SectionTitle>
          {data && <p className="text-sm text-muted">{data.totalItems} événement(s)</p>}
        </div>

        {isPending ? (
          <Spinner />
        ) : error ? (
          <ErrorBox error={error} />
        ) : data.member.length === 0 ? (
          <div className="card py-16 text-center">
            <SearchIcon className="mx-auto size-8 text-muted" />
            <p className="mt-3 text-fg-soft">Aucun événement ne correspond à votre recherche.</p>
          </div>
        ) : (
          <>
            <div className={`grid gap-x-6 gap-y-10 sm:grid-cols-2 lg:grid-cols-3 ${isPlaceholderData ? 'opacity-60' : ''}`}>
              {data.member.map((event) => (
                <EventCard key={event.id} event={event} />
              ))}
            </div>
            {pages > 1 && (
              <div className="flex items-center justify-center gap-3 pt-4">
                <button className="btn-ghost" disabled={page <= 1} onClick={() => update({ page: String(page - 1) })}>
                  ← Précédent
                </button>
                <span className="text-sm text-muted">
                  Page {page} / {pages}
                </span>
                <button className="btn-ghost" disabled={page >= pages} onClick={() => update({ page: String(page + 1) })}>
                  Suivant →
                </button>
              </div>
            )}
          </>
        )}
      </section>
    </div>
  )
}

/** Headline event: the next festival or concert with a cover, else the next event with a cover. */
function pickFeatured(events: EventSummary[]): EventSummary | undefined {
  const withCover = events.filter((e) => e.coverImageUrl && !e.soldOut)
  return withCover.find((e) => e.category === 'festival' || e.category === 'concert') ?? withCover[0] ?? events[0]
}

function Hero({ event }: { event: EventSummary }) {
  return (
    // Full-bleed: breaks out of the centered <main> container, content stays aligned on it.
    <section className="relative -mt-8 mx-[calc(50%-50vw)] overflow-hidden">
      {event.coverImageUrl && <img src={event.coverImageUrl} alt="" className="absolute inset-0 size-full object-cover" />}
      <div className="absolute inset-0 bg-gradient-to-t from-canvas via-canvas/60 to-canvas/0" />
      <div className="absolute inset-0 bg-gradient-to-r from-canvas/85 via-canvas/20 to-transparent" />
      <div className="relative mx-auto flex min-h-[28rem] max-w-6xl flex-col justify-end gap-4 px-4 pb-12 pt-24 sm:min-h-[34rem] lg:min-h-[min(44rem,78vh)]">
        <span className="w-fit rounded-full bg-brand-500 px-3 py-1 text-xs font-bold uppercase tracking-wider text-white">À l'affiche</span>
        <h1 className="max-w-5xl text-balance text-4xl font-bold uppercase leading-[0.95] text-white sm:text-6xl lg:text-7xl">{event.title}</h1>
        <p className="text-base font-medium text-fg-soft sm:text-lg">
          <span className="inline-block first-letter:uppercase">{dayAndTime(event.startsAt, event.timezone)}</span> · {event.venue.name}, {event.venue.city}
        </p>
        <div className="mt-2 flex flex-wrap items-center gap-4">
          <Link to={`/e/${event.slug}`} className="btn-primary px-7 py-3 text-base">
            Réserver
          </Link>
          <span className="text-sm font-semibold text-white">{fromPrice(event.minPriceCents, event.currency)}</span>
        </div>
      </div>
    </section>
  )
}

function SectionTitle({ kicker, children }: { kicker: string; children: string }) {
  return (
    <div>
      <p className="text-xs font-bold uppercase tracking-widest text-brand-400">{kicker}</p>
      <h2 className="mt-1 text-2xl font-bold text-fg sm:text-3xl">{children}</h2>
    </div>
  )
}

function CategoryChip({ active, onClick, children }: { active: boolean; onClick: () => void; children: string }) {
  return (
    <button
      onClick={onClick}
      className={`shrink-0 rounded-full border px-4 py-2 text-sm font-medium transition ${
        active ? 'border-white bg-white text-black' : 'border-line-strong bg-surface text-fg-soft hover:border-fg-soft/50 hover:text-white'
      }`}
    >
      {children}
    </button>
  )
}
