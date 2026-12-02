import { Link, NavLink, Route, Routes } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { api, type Collection } from '../../lib/api'
import { money, percent, shortDate } from '../../lib/format'
import { useSettings } from '../../lib/settings'
import type { OrganizerDashboard } from '../../lib/stats'
import type { EventStatus, EventSummary } from '../../lib/types'
import { Badge, ErrorBox, Spinner } from '../../components/ui'
import { Categories } from './Categories'
import { EventDashboard } from './EventDashboard'
import { EventEditor } from './EventEditor'
import { Stat } from './Stat'

export const EVENT_STATUS: Record<EventStatus, { label: string; tone: 'slate' | 'green' | 'red' | 'amber' }> = {
  draft: { label: 'Brouillon', tone: 'amber' },
  published: { label: 'Publié', tone: 'green' },
  cancelled: { label: 'Annulé', tone: 'red' },
  completed: { label: 'Terminé', tone: 'slate' },
}

const subNavClass = ({ isActive }: { isActive: boolean }) =>
  `rounded-full px-3.5 py-1.5 text-sm font-medium transition ${isActive ? 'bg-white text-black' : 'text-fg-soft hover:text-white'}`

export default function Organizer() {
  return (
    <div className="space-y-6">
      <nav className="rail">
        <NavLink to="/organizer" end className={subNavClass}>
          Tableau de bord
        </NavLink>
        <NavLink to="/organizer/categories" className={subNavClass}>
          Catégories de billets
        </NavLink>
        <NavLink to="/organizer/events/new" className={subNavClass}>
          + Nouvel événement
        </NavLink>
      </nav>
      <Routes>
        <Route index element={<Home />} />
        <Route path="categories" element={<Categories />} />
        <Route path="events/new" element={<EventEditor />} />
        <Route path="events/:id/edit" element={<EventEditor />} />
        <Route path="events/:id" element={<EventDashboard />} />
      </Routes>
    </div>
  )
}

function Home() {
  return (
    <div className="space-y-8">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-2xl font-bold text-fg">Espace organisateur</h1>
        <Link to="/organizer/events/new" className="btn-primary">
          Nouvel événement
        </Link>
      </div>
      <Overview />
      <EventList />
    </div>
  )
}

function Overview() {
  const { data, isPending, error } = useQuery({
    queryKey: ['organizer', 'overview'],
    queryFn: () => api<OrganizerDashboard>('/api/organizer/stats'),
  })
  const settings = useSettings()

  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />

  // Platform currency first; events sold before a currency change show below.
  const eur = data.revenue.find((r) => r.currency === settings.data?.currency) ?? data.revenue[0]
  const live = data.eventsByStatus.published

  return (
    <section className="space-y-4">
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Stat label="Chiffre d'affaires net" value={eur ? money(eur.netCents, eur.currency) : '—'} hint={eur ? `${eur.paidOrders} commande(s) payée(s)` : undefined} />
        <Stat label="Billets vendus" value={String(data.ticketsSold)} />
        <Stat label="Événements en vente" value={String(live)} hint={`${data.eventsByStatus.draft} brouillon(s)`} />
        <Stat label="Remboursé" value={eur ? money(eur.refundedCents, eur.currency) : '—'} />
      </div>
      {data.revenue.length > 1 && (
        <p className="text-xs text-muted">
          Autres devises : {data.revenue.filter((r) => r !== eur).map((r) => money(r.netCents, r.currency)).join(' · ')}
        </p>
      )}
      {data.upcomingEvents.length > 0 && (
        <div className="card p-5">
          <h2 className="mb-4 font-semibold text-fg">Prochains événements</h2>
          <ul className="space-y-4">
            {data.upcomingEvents.map((e) => (
              <li key={e.id}>
                <Link to={`events/${e.id}`} className="group block">
                  <div className="flex justify-between text-sm">
                    <span className="font-medium text-fg group-hover:text-brand-400">
                      {shortDate(e.startsAt)} · {e.title}
                    </span>
                    <span className="text-muted">
                      {e.sold} / {e.capacity} · {percent(e.fillRate)}
                    </span>
                  </div>
                  <div className="mt-1.5 h-2 overflow-hidden rounded-full bg-surface-2">
                    <div className="h-full rounded-full bg-brand-500" style={{ width: `${Math.max(e.fillRate * 100, 1)}%` }} />
                  </div>
                </Link>
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  )
}

type OwnedEvent = Omit<EventSummary, 'ticketTypes'> & { totalSold: number; ticketTypes: (EventSummary['ticketTypes'][number] & { quota: number })[] }

function EventList() {
  const { data, isPending, error } = useQuery({
    queryKey: ['organizer', 'events'],
    queryFn: () => api<Collection<OwnedEvent>>('/api/organizer/events?itemsPerPage=50'),
  })

  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />

  return (
    <section className="card overflow-hidden">
      <h2 className="border-b border-line px-5 py-4 font-semibold text-fg">Mes événements</h2>
      <div className="overflow-x-auto">
        <table className="w-full text-left text-sm">
          <thead className="bg-surface-2 text-xs uppercase text-muted">
            <tr>
              <th className="px-5 py-2">Événement</th>
              <th className="px-5 py-2">Date</th>
              <th className="px-5 py-2">Statut</th>
              <th className="px-5 py-2 text-right">Vendus</th>
              <th className="px-5 py-2" />
            </tr>
          </thead>
          <tbody className="divide-y divide-line">
            {data.member.map((e) => {
              const capacity = e.ticketTypes.reduce((sum, t) => sum + t.quota, 0)
              return (
                <tr key={e.id} className="hover:bg-surface-2">
                  <td className="px-5 py-3">
                    <NavLink to={`events/${e.id}`} className="font-medium text-fg hover:text-brand-400">
                      {e.title}
                    </NavLink>
                    <p className="text-xs text-muted">{e.venue.city}</p>
                  </td>
                  <td className="whitespace-nowrap px-5 py-3">{shortDate(e.startsAt, e.timezone)}</td>
                  <td className="px-5 py-3">
                    <Badge tone={EVENT_STATUS[e.status].tone}>{EVENT_STATUS[e.status].label}</Badge>
                  </td>
                  <td className="whitespace-nowrap px-5 py-3 text-right tabular-nums">
                    {e.totalSold} / {capacity}
                  </td>
                  <td className="whitespace-nowrap px-5 py-3 text-right text-xs font-medium">
                    <Link to={`events/${e.id}/edit`} className="text-brand-400 hover:underline">
                      Gérer
                    </Link>
                    <Link to={`events/${e.id}`} className="ml-3 text-fg-soft hover:underline">
                      Stats
                    </Link>
                  </td>
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>
    </section>
  )
}
