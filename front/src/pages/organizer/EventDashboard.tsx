import { useState, type FormEvent } from 'react'
import { Link, useParams } from 'react-router'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { api, ApiError } from '../../lib/api'
import { dateTime, eventDate, money, percent } from '../../lib/format'
import type { EventStats } from '../../lib/stats'
import { Badge, ErrorBox, Spinner } from '../../components/ui'
import { EVENT_STATUS } from './Organizer'
import { Stat } from './Stat'

// One hue for single-series charts; brand-600 keeps >= 3:1 against the white card.
const MARK = '#ea580c'
const AXIS = { fontSize: 12, fill: '#64748b' }

export function EventDashboard() {
  const { id = '' } = useParams()
  const { data, isPending, error } = useQuery({
    queryKey: ['organizer', 'event-stats', id],
    queryFn: () => api<EventStats>(`/api/organizer/events/${id}/stats`),
    // Attendance is live during the event (sales come from the server cache anyway).
    refetchInterval: 10_000,
  })

  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />

  const { summary } = data.sales
  const status = EVENT_STATUS[data.status]

  return (
    <div className="space-y-8">
      <div>
        <Link to="/organizer" className="text-sm text-slate-500 hover:text-brand-700">
          ← Espace organisateur
        </Link>
        <div className="mt-2 flex flex-wrap items-center gap-3">
          <h1 className="text-2xl font-bold text-ink">{data.title}</h1>
          <Badge tone={status.tone}>{status.label}</Badge>
        </div>
        <p className="text-sm text-slate-600 first-letter:uppercase">{eventDate(data.startsAt, data.timezone)}</p>
      </div>

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Stat label="CA net" value={money(summary.netCents, data.currency)} hint={`Panier moyen ${money(summary.averageOrderCents, data.currency)}`} />
        <Stat label="Billets vendus" value={`${summary.sold} / ${summary.capacity}`} hint={`${summary.held} en attente de paiement`} />
        <Stat label="Remplissage" value={percent(summary.fillRate)} hint={`${summary.available} place(s) disponible(s)`} />
        <Stat
          label="Remboursé"
          value={money(summary.refundedCents, data.currency)}
          hint={`${summary.orders.refunded} commande(s) · ${summary.orders.expired} expirée(s)`}
        />
      </div>

      <DailySales stats={data} />
      <TicketTypes stats={data} />
      <Attendance stats={data} />

      <p className="text-xs text-slate-400">Chiffres de ventes calculés le {dateTime(data.sales.computedAt)} (mis à jour à chaque commande).</p>
    </div>
  )
}

function DailySales({ stats }: { stats: EventStats }) {
  // One measure at a time (never two y-axes): the toggle switches the series.
  const [measure, setMeasure] = useState<'tickets' | 'revenue'>('tickets')
  const rows = stats.sales.salesByDay.map((d) => ({
    ...d,
    label: new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short' }).format(new Date(`${d.date}T12:00:00`)),
    value: measure === 'tickets' ? d.tickets : d.revenueCents / 100,
  }))
  const format = (v: number) => (measure === 'tickets' ? `${v} billet(s)` : money(v * 100, stats.currency))

  return (
    <section className="card p-5">
      <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h2 className="font-semibold text-ink">{measure === 'tickets' ? 'Billets vendus par jour' : "Chiffre d'affaires par jour"}</h2>
        <div className="flex rounded-lg bg-slate-100 p-1 text-sm">
          {(['tickets', 'revenue'] as const).map((m) => (
            <button key={m} onClick={() => setMeasure(m)} className={`rounded-md px-3 py-1 font-medium ${measure === m ? 'bg-white text-ink shadow' : 'text-slate-500'}`}>
              {m === 'tickets' ? 'Billets' : 'CA'}
            </button>
          ))}
        </div>
      </div>
      {rows.length === 0 ? (
        <p className="py-10 text-center text-sm text-slate-500">Aucune vente pour l'instant.</p>
      ) : (
        <>
          <div className="h-64">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={rows} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
                <CartesianGrid vertical={false} stroke="#e2e8f0" />
                <XAxis dataKey="label" tick={AXIS} tickLine={false} axisLine={{ stroke: '#cbd5e1' }} />
                <YAxis tick={AXIS} tickLine={false} axisLine={false} allowDecimals={false} width={56} />
                <Tooltip cursor={{ fill: '#f1f5f9' }} formatter={(v) => [format(Number(v)), measure === 'tickets' ? 'Billets' : 'CA']} />
                <Bar dataKey="value" fill={MARK} radius={[4, 4, 0, 0]} maxBarSize={36} />
              </BarChart>
            </ResponsiveContainer>
          </div>
          <details className="mt-3 text-sm">
            <summary className="cursor-pointer text-slate-500">Voir le tableau</summary>
            <table className="mt-2 w-full text-left">
              <thead className="text-xs uppercase text-slate-500">
                <tr>
                  <th className="py-1">Jour</th>
                  <th className="py-1 text-right">Commandes</th>
                  <th className="py-1 text-right">Billets</th>
                  <th className="py-1 text-right">CA</th>
                </tr>
              </thead>
              <tbody className="tabular-nums">
                {stats.sales.salesByDay.map((d) => (
                  <tr key={d.date} className="border-t border-slate-100">
                    <td className="py-1">{d.date}</td>
                    <td className="py-1 text-right">{d.orders}</td>
                    <td className="py-1 text-right">{d.tickets}</td>
                    <td className="py-1 text-right">{money(d.revenueCents, stats.currency)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </details>
        </>
      )}
    </section>
  )
}

function TicketTypes({ stats }: { stats: EventStats }) {
  return (
    <section className="card overflow-hidden">
      <h2 className="border-b border-slate-100 px-5 py-4 font-semibold text-ink">Par type de billet</h2>
      <div className="overflow-x-auto">
        <table className="w-full text-left text-sm">
          <thead className="bg-slate-50 text-xs uppercase text-slate-500">
            <tr>
              <th className="px-5 py-2">Type</th>
              <th className="px-5 py-2 text-right">Prix</th>
              <th className="w-1/3 px-5 py-2">Remplissage</th>
              <th className="px-5 py-2 text-right">CA</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100 tabular-nums">
            {stats.sales.ticketTypes.map((t) => (
              <tr key={t.id}>
                <td className="px-5 py-3 font-medium text-ink">{t.name}</td>
                <td className="px-5 py-3 text-right">{t.priceCents === 0 ? 'Gratuit' : money(t.priceCents, stats.currency)}</td>
                <td className="px-5 py-3">
                  {/* Sold (solid) then held (lighter) on the same track; text gives exact numbers. */}
                  <div className="flex h-2 gap-0.5 overflow-hidden rounded-full bg-slate-100" title={`${t.sold} vendus, ${t.held} en attente, ${t.available} disponibles`}>
                    <div className="rounded-full bg-brand-600" style={{ width: `${(t.sold / Math.max(t.quota, 1)) * 100}%` }} />
                    <div className="rounded-full bg-brand-100" style={{ width: `${(t.held / Math.max(t.quota, 1)) * 100}%` }} />
                  </div>
                  <p className="mt-1 text-xs text-slate-500">
                    {t.sold} / {t.quota} · {percent(t.fillRate)}
                    {t.held > 0 && ` · ${t.held} en attente`}
                  </p>
                </td>
                <td className="px-5 py-3 text-right">{money(t.revenueCents, stats.currency)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  )
}

function Attendance({ stats }: { stats: EventStats }) {
  const { attendance } = stats
  const slots = attendance.checkInsBySlot.map((s) => ({
    ...s,
    label: new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit', timeZone: stats.timezone }).format(new Date(s.startsAt)),
  }))

  return (
    <section className="grid gap-6 lg:grid-cols-[1fr_360px]">
      <div className="card p-5">
        <div className="mb-4 flex items-baseline justify-between">
          <h2 className="font-semibold text-ink">Entrées (par 15 min)</h2>
          <span className="text-sm text-slate-500">
            {attendance.checkedIn} / {attendance.ticketsIssued} · {percent(attendance.checkInRate)}
          </span>
        </div>
        {slots.length === 0 ? (
          <p className="py-10 text-center text-sm text-slate-500">Aucune entrée scannée.</p>
        ) : (
          <div className="h-48">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={slots} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
                <CartesianGrid vertical={false} stroke="#e2e8f0" />
                <XAxis dataKey="label" tick={AXIS} tickLine={false} axisLine={{ stroke: '#cbd5e1' }} />
                <YAxis tick={AXIS} tickLine={false} axisLine={false} allowDecimals={false} width={40} />
                <Tooltip cursor={{ fill: '#f1f5f9' }} formatter={(v) => [`${v} entrée(s)`, 'Entrées']} />
                <Bar dataKey="entries" fill={MARK} radius={[4, 4, 0, 0]} maxBarSize={28} />
              </BarChart>
            </ResponsiveContainer>
          </div>
        )}
        {attendance.lastCheckInAt && <p className="mt-2 text-xs text-slate-500">Dernière entrée : {dateTime(attendance.lastCheckInAt)}</p>}
      </div>
      <Scanner eventId={stats.id} />
    </section>
  )
}

type ScanResponse = { result: string; message: string; ticket: { holderName: string | null; ticketType: string; usedAt: string | null } | null }

/** Door control: type the code, or use a USB/Bluetooth scanner (it types + Enter). */
function Scanner({ eventId }: { eventId: string }) {
  const [code, setCode] = useState('')
  const queryClient = useQueryClient()

  const scan = useMutation({
    mutationFn: (value: string) => api<ScanResponse>(`/api/events/${eventId}/scan`, { method: 'POST', json: { code: value } }),
    onSettled: () => {
      setCode('')
      queryClient.invalidateQueries({ queryKey: ['organizer', 'event-stats', eventId] })
    },
  })

  function submit(e: FormEvent) {
    e.preventDefault()
    if (code.trim()) scan.mutate(code.trim())
  }

  // Refusals (409 / 422 / 404) carry the same JSON body as a success.
  const refused = scan.error instanceof ApiError ? scan.error : null
  const admitted = scan.data

  return (
    <div className="card space-y-4 p-5">
      <h2 className="font-semibold text-ink">Contrôle d'accès</h2>
      <form onSubmit={submit} className="flex gap-2">
        <input className="input font-mono uppercase" placeholder="Code du billet" value={code} onChange={(e) => setCode(e.target.value)} autoFocus aria-label="Code du billet" />
        <button className="btn-primary" disabled={scan.isPending}>
          Valider
        </button>
      </form>
      {admitted && (
        <div className="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-emerald-800" role="status">
          <p className="font-semibold">✓ {admitted.message}</p>
          {admitted.ticket && (
            <p className="text-sm">
              {admitted.ticket.holderName} · {admitted.ticket.ticketType}
            </p>
          )}
        </div>
      )}
      {refused && (
        <div className="rounded-lg border border-red-200 bg-red-50 p-4 text-red-700" role="alert">
          <p className="font-semibold">✕ {refused.message}</p>
        </div>
      )}
    </div>
  )
}
