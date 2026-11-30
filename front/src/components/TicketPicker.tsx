import { useState } from 'react'
import { useLocation, useNavigate } from 'react-router'
import { useMutation } from '@tanstack/react-query'
import { api, ApiError } from '../lib/api'
import { useAuth } from '../lib/auth'
import { money } from '../lib/format'
import type { EventDetail } from '../lib/types'
import type { Order } from '../lib/orders'
import { ErrorBox } from './ui'

/**
 * Quantities per ticket type + optional promo code, then POST /api/orders.
 * Prices shown here are indicative: the server recomputes every amount.
 */
export function TicketPicker({ event }: { event: EventDetail }) {
  const { user } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const [quantities, setQuantities] = useState<Record<string, number>>({})
  const [promoCode, setPromoCode] = useState('')

  const lines = event.ticketTypes.filter((t) => (quantities[t.id] ?? 0) > 0)
  const total = lines.reduce((sum, t) => sum + t.priceCents * (quantities[t.id] ?? 0), 0)

  const order = useMutation({
    mutationFn: () =>
      api<Order>('/api/orders', {
        method: 'POST',
        json: {
          items: lines.map((t) => ({ ticketType: `/api/ticket_types/${t.id}`, quantity: quantities[t.id] })),
          ...(promoCode.trim() && { promoCode: promoCode.trim() }),
        },
      }),
    onSuccess: (created) => navigate(`/orders/${created.id}`),
  })

  function set(id: string, quantity: number) {
    setQuantities((q) => ({ ...q, [id]: quantity }))
  }

  function submit() {
    if (!user) {
      navigate('/login', { state: { from: location.pathname } })
      return
    }
    order.mutate()
  }

  // 422 errors point at "items[2].quantity": map them back to the ticket type.
  const error = order.error instanceof ApiError ? order.error : null
  const lineError = (id: string) => {
    const index = lines.findIndex((t) => t.id === id)
    return index < 0 ? undefined : error?.violations.find((v) => v.propertyPath.startsWith(`items[${index}]`))?.message
  }

  return (
    <div className="space-y-4">
      <ul className="divide-y divide-slate-100">
        {event.ticketTypes.map((t) => {
          const max = Math.min(t.maxPerOrder ?? 10, t.remaining)
          return (
            <li key={t.id} className="py-3">
              <div className="flex items-center justify-between gap-3">
                <div>
                  <p className="font-medium text-ink">{t.name}</p>
                  <p className="text-sm text-slate-500">
                    {t.priceCents === 0 ? 'Gratuit' : money(t.priceCents, event.currency)}
                    {t.available && t.remaining <= 20 && <span className="ml-2 text-amber-700">· plus que {t.remaining}</span>}
                  </p>
                </div>
                {t.available ? (
                  <select
                    className="input w-20"
                    value={quantities[t.id] ?? 0}
                    onChange={(e) => set(t.id, Number(e.target.value))}
                    aria-label={`Quantité ${t.name}`}
                  >
                    {Array.from({ length: max + 1 }, (_, n) => (
                      <option key={n} value={n}>
                        {n}
                      </option>
                    ))}
                  </select>
                ) : (
                  <span className="text-sm font-medium text-slate-400">{t.remaining === 0 ? 'Épuisé' : 'Indisponible'}</span>
                )}
              </div>
              {t.description && <p className="mt-1 text-xs text-slate-500">{t.description}</p>}
              {lineError(t.id) && <p className="mt-1 text-xs text-red-600">{lineError(t.id)}</p>}
            </li>
          )
        })}
      </ul>

      <input className="input" placeholder="Code promo (facultatif)" value={promoCode} onChange={(e) => setPromoCode(e.target.value.toUpperCase())} />
      {error?.fieldError('promoCode') && <p className="text-xs text-red-600">{error.fieldError('promoCode')}</p>}

      <div className="flex items-center justify-between border-t border-slate-100 pt-4">
        <span className="text-sm text-slate-600">Total</span>
        <span className="text-xl font-bold text-ink">{money(total, event.currency)}</span>
      </div>

      {order.error && !(error && error.violations.length) && <ErrorBox error={order.error} />}

      <button className="btn-primary w-full py-3" disabled={lines.length === 0 || order.isPending} onClick={submit}>
        {order.isPending ? 'Réservation…' : user ? 'Réserver' : 'Se connecter pour réserver'}
      </button>
      <p className="text-center text-xs text-slate-500">Les places sont bloquées 15 minutes le temps du paiement.</p>
    </div>
  )
}
