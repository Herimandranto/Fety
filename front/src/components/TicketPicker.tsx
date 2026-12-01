import { useState } from 'react'
import { useLocation, useNavigate } from 'react-router'
import { useMutation } from '@tanstack/react-query'
import { api, ApiError } from '../lib/api'
import { useAuth } from '../lib/auth'
import { money } from '../lib/format'
import type { EventDetail } from '../lib/types'
import type { Order } from '../lib/orders'
import { ErrorBox } from './ui'

/** A seat picked on the plan (see SeatPicker). */
export type PickedSeat = { eventSeatId: string; label: string; ticketTypeId: string; ticketTypeName: string; priceCents: number; color: string | null }

type Props = {
  event: EventDetail
  seats?: PickedSeat[]
  onRemoveSeat?: (eventSeatId: string) => void
  /** Another buyer took a seat meanwhile: the plan must be reloaded. */
  onSeatsConflict?: () => void
}

/**
 * The cart: numbered seats picked on the plan + quantities of general
 * admission ticket types (fan zone…), then POST /api/orders in ONE order.
 * Prices shown here are indicative: the server recomputes every amount.
 */
export function TicketPicker({ event, seats = [], onRemoveSeat, onSeatsConflict }: Props) {
  const { user } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const [quantities, setQuantities] = useState<Record<string, number>>({})
  const [promoCode, setPromoCode] = useState('')

  const general = event.ticketTypes.filter((t) => t.kind !== 'seated')
  const lines = general.filter((t) => (quantities[t.id] ?? 0) > 0)
  const total = lines.reduce((sum, t) => sum + t.priceCents * (quantities[t.id] ?? 0), 0) + seats.reduce((sum, s) => sum + s.priceCents, 0)

  const order = useMutation({
    mutationFn: () =>
      api<Order>('/api/orders', {
        method: 'POST',
        json: {
          items: lines.map((t) => ({ ticketType: `/api/ticket_types/${t.id}`, quantity: quantities[t.id] })),
          seats: seats.map((s) => s.eventSeatId),
          ...(promoCode.trim() && { promoCode: promoCode.trim() }),
        },
      }),
    onSuccess: (created) => navigate(`/orders/${created.id}`),
    onError: (error) => {
      if (error instanceof ApiError && error.fieldError('seats')) onSeatsConflict?.()
    },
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
  const empty = lines.length === 0 && seats.length === 0

  return (
    <div className="space-y-4">
      {seats.length > 0 && (
        <ul className="space-y-2">
          {seats.map((s) => (
            <li key={s.eventSeatId} className="flex items-center justify-between gap-3 rounded-xl bg-surface-2 px-3 py-2 text-sm">
              <span className="flex min-w-0 items-center gap-2">
                <span className="size-3 shrink-0 rounded-full" style={{ background: s.color ?? undefined }} />
                <span className="min-w-0">
                  <span className="block truncate font-medium text-fg">{s.label}</span>
                  <span className="text-xs text-muted">
                    {s.ticketTypeName} · {money(s.priceCents, event.currency)}
                  </span>
                </span>
              </span>
              {onRemoveSeat && (
                <button className="text-xs text-muted hover:text-white" onClick={() => onRemoveSeat(s.eventSeatId)} aria-label={`Retirer ${s.label}`}>
                  ✕
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
      {error?.fieldError('seats') && <p className="text-xs text-red-400">{error.fieldError('seats')}</p>}

      {general.length > 0 && (
        <ul className="divide-y divide-line">
          {general.map((t) => {
            const max = Math.min(t.maxPerOrder ?? 10, t.remaining)
            return (
              <li key={t.id} className="py-3">
                <div className="flex items-center justify-between gap-3">
                  <div>
                    <p className="flex items-center gap-2 font-medium text-fg">
                      {t.category && <span className="size-2.5 rounded-full" style={{ background: t.category.color }} />}
                      {t.name}
                    </p>
                    <p className="text-sm text-muted">
                      {t.priceCents === 0 ? 'Gratuit' : money(t.priceCents, event.currency)}
                      {t.available && t.remaining <= 20 && <span className="ml-2 text-amber-400">· plus que {t.remaining}</span>}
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
                    <span className="text-sm font-medium text-muted">{t.remaining === 0 ? 'Épuisé' : 'Indisponible'}</span>
                  )}
                </div>
                {t.description && <p className="mt-1 text-xs text-muted">{t.description}</p>}
                {lineError(t.id) && <p className="mt-1 text-xs text-red-400">{lineError(t.id)}</p>}
              </li>
            )
          })}
        </ul>
      )}

      <input className="input" placeholder="Code promo (facultatif)" value={promoCode} onChange={(e) => setPromoCode(e.target.value.toUpperCase())} />
      {error?.fieldError('promoCode') && <p className="text-xs text-red-400">{error.fieldError('promoCode')}</p>}

      <div className="flex items-center justify-between border-t border-line pt-4">
        <span className="text-sm text-fg-soft">Total</span>
        <span className="text-xl font-bold text-fg">{money(total, event.currency)}</span>
      </div>

      {order.error && !(error && error.violations.length) && <ErrorBox error={order.error} />}

      <button className="btn-primary w-full py-3" disabled={empty || order.isPending} onClick={submit}>
        {order.isPending ? 'Réservation…' : user ? 'Réserver' : 'Se connecter pour réserver'}
      </button>
      <p className="text-center text-xs text-muted">Les places sont bloquées 15 minutes le temps du paiement.</p>
    </div>
  )
}
