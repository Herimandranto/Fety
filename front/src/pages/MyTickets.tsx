import { useState } from 'react'
import { Link } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { api, type Collection } from '../lib/api'
import { eventDate, money, shortDate } from '../lib/format'
import { ORDER_STATUS, ticketNumber, type Order, type Ticket } from '../lib/orders'
import { Badge, ErrorBox, Spinner } from '../components/ui'

export function MyTickets() {
  const [tab, setTab] = useState<'tickets' | 'orders'>('tickets')

  return (
    <div className="space-y-6">
      <h1 className="text-2xl font-bold text-fg">Mon espace</h1>
      <div className="flex gap-2 border-b border-line">
        {(['tickets', 'orders'] as const).map((t) => (
          <button
            key={t}
            onClick={() => setTab(t)}
            className={`-mb-px border-b-2 px-4 py-2 text-sm font-medium ${tab === t ? 'border-brand-600 text-brand-400' : 'border-transparent text-muted hover:text-fg-soft'}`}
          >
            {t === 'tickets' ? 'Billets' : 'Commandes'}
          </button>
        ))}
      </div>
      {tab === 'tickets' ? <Tickets /> : <Orders />}
    </div>
  )
}

function Tickets() {
  const { data, isPending, error } = useQuery({
    queryKey: ['me', 'tickets'],
    queryFn: () => api<Collection<Ticket>>('/api/me/tickets?itemsPerPage=100'),
  })

  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />
  if (data.member.length === 0) return <Empty text="Pas encore de billet." />

  return (
    <div className="grid gap-4 sm:grid-cols-2">
      {data.member.map((t) => (
        <div key={t.id} className={`card flex overflow-hidden ${t.status !== 'valid' ? 'opacity-60' : ''}`}>
          <div
            className="flex w-24 shrink-0 flex-col items-center justify-center border-r border-dashed border-line-strong bg-brand-500/10 p-3 text-center"
            style={t.categoryColor ? { boxShadow: `inset 4px 0 0 ${t.categoryColor}` } : undefined}
          >
            <span className="text-2xl font-bold text-brand-400">{shortDate(t.event.startsAt, t.event.timezone).split(' ')[0]}</span>
            <span className="text-xs uppercase text-brand-600">{shortDate(t.event.startsAt, t.event.timezone).split(' ')[1]}</span>
          </div>
          <div className="min-w-0 flex-1 space-y-1 p-4">
            <div className="flex items-start justify-between gap-2">
              <Link to={`/e/${t.event.slug}`} className="font-semibold text-fg hover:text-brand-400">
                {t.event.title}
              </Link>
              {t.status === 'used' && <Badge>Utilisé</Badge>}
              {t.status === 'cancelled' && <Badge tone="red">Annulé</Badge>}
            </div>
            <p className="flex flex-wrap items-center gap-x-2 text-sm text-fg-soft">
              <span className="font-semibold text-fg">{ticketNumber(t.number)}</span>
              <span className="flex items-center gap-1.5">
                {t.categoryColor && <span className="size-2.5 rounded-full" style={{ background: t.categoryColor }} />}
                {t.ticketTypeLabel}
              </span>
              <span className="text-muted">· {t.holderName}</span>
            </p>
            {t.seatLabel && <p className="text-sm font-medium text-brand-300">{t.seatLabel}</p>}
            <p className="truncate font-mono text-xs text-muted">{t.code}</p>
          </div>
        </div>
      ))}
    </div>
  )
}

function Orders() {
  const { data, isPending, error } = useQuery({
    queryKey: ['me', 'orders'],
    queryFn: () => api<Collection<Order>>('/api/me/orders?itemsPerPage=50'),
  })

  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />
  if (data.member.length === 0) return <Empty text="Aucune commande." />

  return (
    <div className="card divide-y divide-line">
      {data.member.map((o) => (
        <Link key={o.id} to={`/orders/${o.id}`} className="flex flex-wrap items-center justify-between gap-3 px-5 py-4 hover:bg-surface-2">
          <div>
            <p className="font-medium text-fg">{o.event.title}</p>
            <p className="text-sm text-muted first-letter:uppercase">
              {o.reference} · {eventDate(o.event.startsAt, o.event.timezone)}
            </p>
          </div>
          <div className="flex items-center gap-3">
            <span className="font-semibold">{money(o.totalCents, o.currency)}</span>
            <Badge tone={ORDER_STATUS[o.status].tone}>{ORDER_STATUS[o.status].label}</Badge>
          </div>
        </Link>
      ))}
    </div>
  )
}

function Empty({ text }: { text: string }) {
  return (
    <div className="py-12 text-center text-muted">
      {text}{' '}
      <Link to="/" className="font-medium text-brand-400 hover:underline">
        Voir les événements
      </Link>
    </div>
  )
}
