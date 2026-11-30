import { useNavigate, useParams, useSearchParams } from 'react-router'
import { useMutation, useQuery } from '@tanstack/react-query'
import { api } from '../lib/api'
import { money } from '../lib/format'
import type { Order } from '../lib/orders'
import { ErrorBox, Spinner } from '../components/ui'

/**
 * Stand-in for Stripe Checkout (PAYMENT_PROVIDER=fake). "Pay" calls
 * /fake-payment, which feeds the SAME inbox as a real webhook: the order
 * becomes "paid" asynchronously, through the worker.
 */
export function FakeCheckout() {
  const { session = '' } = useParams()
  const [params] = useSearchParams()
  const orderId = params.get('order') ?? ''
  const navigate = useNavigate()

  const { data: order, isPending, error } = useQuery({
    queryKey: ['me', 'order', orderId],
    queryFn: () => api<Order>(`/api/orders/${orderId}`),
  })

  const pay = useMutation({
    mutationFn: () => api(`/api/orders/${orderId}/fake-payment`, { method: 'POST' }),
    onSuccess: () => navigate(`/orders/${orderId}?payment=success`, { replace: true }),
  })

  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />

  return (
    <div className="mx-auto max-w-md">
      <div className="card overflow-hidden">
        <div className="bg-indigo-600 px-6 py-4 text-white">
          <p className="text-xs uppercase tracking-wider text-indigo-200">Paiement de démonstration</p>
          <p className="text-2xl font-bold">{money(order.totalCents, order.currency)}</p>
          <p className="text-sm text-indigo-100">
            {order.event.title} · {order.reference}
          </p>
        </div>
        <div className="space-y-4 p-6">
          <div className="rounded-lg bg-slate-100 p-3 text-xs text-slate-600">
            Aucune carte n'est débitée. Cette page remplace Stripe Checkout en démo ; session <code>{session}</code>.
          </div>
          {/* Deliberately no card fields: this demo never asks for payment details. */}
          <div className="flex items-center justify-between rounded-lg border border-slate-200 px-4 py-3 text-sm">
            <span className="font-medium text-slate-700">Carte de démonstration</span>
            <span className="font-mono text-slate-500">•••• 4242</span>
          </div>
          {pay.error && <ErrorBox error={pay.error} />}
          <button className="btn w-full bg-indigo-600 py-3 text-white hover:bg-indigo-700" disabled={pay.isPending} onClick={() => pay.mutate()}>
            {pay.isPending ? 'Paiement…' : `Payer ${money(order.totalCents, order.currency)}`}
          </button>
          <button className="w-full text-sm text-slate-500 hover:underline" onClick={() => navigate(`/orders/${orderId}?payment=cancelled`)}>
            Annuler et revenir
          </button>
        </div>
      </div>
    </div>
  )
}
