import { useEffect, useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, download } from '../lib/api'
import { eventDate, money } from '../lib/format'
import { ORDER_STATUS, type Order } from '../lib/orders'
import { Badge, ErrorBox, Spinner } from '../components/ui'

export function OrderPage() {
  const { id = '' } = useParams()
  const [params] = useSearchParams()
  const queryClient = useQueryClient()
  const returnedFromPayment = params.get('payment') === 'success'

  const { data: order, isPending, error } = useQuery({
    queryKey: ['me', 'order', id],
    queryFn: () => api<Order>(`/api/orders/${id}`),
    // Payment is confirmed by the worker (webhook -> queue): poll until it lands.
    refetchInterval: (q) => (returnedFromPayment && q.state.data?.status === 'pending' ? 1500 : false),
  })

  const refresh = (updated: Order) => {
    queryClient.setQueryData(['me', 'order', id], updated)
    queryClient.invalidateQueries({ queryKey: ['me'] })
  }

  const checkout = useMutation({
    mutationFn: () => api<{ url: string }>(`/api/orders/${id}/checkout`, { method: 'POST' }),
    onSuccess: ({ url }) => {
      // Stripe (or the demo page) lives on another URL: full navigation.
      window.location.assign(url)
    },
  })
  const cancel = useMutation({ mutationFn: () => api<Order>(`/api/orders/${id}/cancel`, { method: 'POST' }), onSuccess: refresh })
  const pdf = useMutation({ mutationFn: (o: Order) => download(`/api/orders/${o.id}/tickets.pdf`, `billets-${o.reference}.pdf`) })

  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />

  const status = ORDER_STATUS[order.status]

  return (
    <div className="mx-auto max-w-2xl space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <p className="text-sm text-muted">Commande {order.reference}</p>
          <h1 className="text-2xl font-bold text-fg">{order.event.title}</h1>
          <p className="text-sm text-fg-soft first-letter:uppercase">{eventDate(order.event.startsAt, order.event.timezone)}</p>
        </div>
        <Badge tone={status.tone}>{status.label}</Badge>
      </div>

      {order.status === 'pending' && returnedFromPayment && (
        <div className="flex items-center gap-3 rounded-lg border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-sm text-amber-400">
          <span className="size-4 animate-spin rounded-full border-2 border-amber-500/30 border-t-amber-700" />
          Paiement reçu, confirmation en cours…
        </div>
      )}
      {order.status === 'paid' && returnedFromPayment && (
        <div className="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-400">
          Merci ! Vos billets viennent d'être envoyés par e-mail.
        </div>
      )}

      <div className="card divide-y divide-line">
        {order.items.map((item) => (
          <div key={item.id} className="flex justify-between px-5 py-3 text-sm">
            <span>
              {item.quantity} × {item.label}
              {item.seatLabels && item.seatLabels.length > 0 && <span className="mt-0.5 block text-xs text-muted">{item.seatLabels.join(' · ')}</span>}
            </span>
            <span className="font-medium">{money(item.lineTotalCents, order.currency)}</span>
          </div>
        ))}
        {order.discountCents > 0 && (
          <div className="flex justify-between px-5 py-3 text-sm text-emerald-400">
            <span>Réduction</span>
            <span>− {money(order.discountCents, order.currency)}</span>
          </div>
        )}
        <div className="flex justify-between px-5 py-4 font-semibold text-fg">
          <span>Total</span>
          <span>{money(order.totalCents, order.currency)}</span>
        </div>
      </div>

      {order.status === 'pending' && !returnedFromPayment && (
        <div className="space-y-3">
          <Countdown until={order.expiresAt} onExpired={() => queryClient.invalidateQueries({ queryKey: ['me', 'order', id] })} />
          <div className="flex flex-wrap gap-3">
            <button className="btn-primary flex-1 py-3" disabled={checkout.isPending} onClick={() => checkout.mutate()}>
              {checkout.isPending ? 'Redirection…' : `Payer ${money(order.totalCents, order.currency)}`}
            </button>
            <button className="btn-ghost" disabled={cancel.isPending} onClick={() => cancel.mutate()}>
              Annuler la commande
            </button>
          </div>
          {params.get('payment') === 'cancelled' && <p className="text-sm text-fg-soft">Paiement abandonné : vos places restent bloquées jusqu'à l'expiration.</p>}
          {(checkout.error ?? cancel.error) && <ErrorBox error={checkout.error ?? cancel.error} />}
        </div>
      )}

      {order.status === 'paid' && (
        <div className="flex flex-wrap gap-3">
          <button className="btn-primary" disabled={pdf.isPending} onClick={() => pdf.mutate(order)}>
            {pdf.isPending ? 'Génération…' : 'Télécharger les billets (PDF)'}
          </button>
          <Link to="/me/tickets" className="btn-ghost">
            Mes billets
          </Link>
        </div>
      )}
      {pdf.error && <ErrorBox error={pdf.error} />}

      {(order.status === 'expired' || order.status === 'cancelled') && (
        <Link to={`/e/${order.event.slug}`} className="btn-ghost">
          Refaire une réservation
        </Link>
      )}
    </div>
  )
}

function Countdown({ until, onExpired }: { until: string; onExpired: () => void }) {
  const [now, setNow] = useState(Date.now())
  const left = Math.max(0, new Date(until).getTime() - now)

  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(timer)
  }, [])

  useEffect(() => {
    // The scheduler expires the order server-side (every minute): refetch a bit later.
    if (left === 0) {
      const timer = setTimeout(onExpired, 5000)
      return () => clearTimeout(timer)
    }
  }, [left === 0]) // eslint-disable-line react-hooks/exhaustive-deps

  const minutes = Math.floor(left / 60000)
  const seconds = Math.floor((left % 60000) / 1000)

  return (
    <p className={`text-sm ${left < 120000 ? 'text-red-400' : 'text-fg-soft'}`}>
      {left > 0 ? (
        <>
          Places réservées encore <strong className="tabular-nums">{minutes}:{String(seconds).padStart(2, '0')}</strong>
        </>
      ) : (
        'Délai de paiement dépassé : les places vont être remises en vente.'
      )}
    </p>
  )
}
