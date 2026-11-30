import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { api, type Collection } from '../lib/api'
import { CATEGORIES, type Category, type EventSummary } from '../lib/types'
import { EventCard } from '../components/EventCard'
import { ErrorBox, Spinner } from '../components/ui'

const PER_PAGE = 9

export function Catalog() {
  // Filters live in the URL: shareable, and the back button works.
  const [params, setParams] = useSearchParams()
  const q = params.get('q') ?? ''
  const category = params.get('category') ?? ''
  const page = Number(params.get('page') ?? 1)
  const [search, setSearch] = useState(q)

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

  const { data, isPending, error, isPlaceholderData } = useQuery({
    queryKey: ['events', query.toString()],
    queryFn: () => api<Collection<EventSummary>>(`/api/events?${query}`),
    placeholderData: keepPreviousData,
  })

  const pages = data ? Math.max(1, Math.ceil(data.totalItems / PER_PAGE)) : 1

  return (
    <div className="space-y-8">
      <section className="rounded-3xl bg-ink px-6 py-10 text-white sm:px-10">
        <h1 className="text-3xl font-bold sm:text-4xl">Concerts, festivals, spectacles…</h1>
        <p className="mt-2 text-slate-300">Réservez en quelques clics, recevez vos billets PDF avec QR code par e-mail.</p>
        <input
          className="input mt-6 max-w-xl text-slate-800"
          type="search"
          placeholder="Rechercher un événement, une salle, une ville…"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          aria-label="Rechercher"
        />
      </section>

      <div className="flex flex-wrap gap-2">
        <CategoryChip active={!category} onClick={() => update({ category: '' })}>
          Tout
        </CategoryChip>
        {(Object.keys(CATEGORIES) as Category[]).map((c) => (
          <CategoryChip key={c} active={category === c} onClick={() => update({ category: c })}>
            {CATEGORIES[c]}
          </CategoryChip>
        ))}
      </div>

      {isPending ? (
        <Spinner />
      ) : error ? (
        <ErrorBox error={error} />
      ) : data.member.length === 0 ? (
        <p className="py-16 text-center text-slate-500">Aucun événement ne correspond à votre recherche.</p>
      ) : (
        <>
          <p className="text-sm text-slate-500">{data.totalItems} événement(s)</p>
          <div className={`grid gap-6 sm:grid-cols-2 lg:grid-cols-3 ${isPlaceholderData ? 'opacity-60' : ''}`}>
            {data.member.map((event) => (
              <EventCard key={event.id} event={event} />
            ))}
          </div>
          {pages > 1 && (
            <div className="flex items-center justify-center gap-3">
              <button className="btn-ghost" disabled={page <= 1} onClick={() => update({ page: String(page - 1) })}>
                ← Précédent
              </button>
              <span className="text-sm text-slate-600">
                Page {page} / {pages}
              </span>
              <button className="btn-ghost" disabled={page >= pages} onClick={() => update({ page: String(page + 1) })}>
                Suivant →
              </button>
            </div>
          )}
        </>
      )}
    </div>
  )
}

function CategoryChip({ active, onClick, children }: { active: boolean; onClick: () => void; children: string }) {
  return (
    <button
      onClick={onClick}
      className={`rounded-full border px-4 py-1.5 text-sm font-medium transition ${
        active ? 'border-brand-600 bg-brand-600 text-white' : 'border-slate-300 bg-white text-slate-700 hover:border-brand-500'
      }`}
    >
      {children}
    </button>
  )
}
