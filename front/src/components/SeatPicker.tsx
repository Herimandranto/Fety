import { money } from '../lib/format'
import { seatLabel, type EventSeatMap } from '../lib/seating'
import { SeatLegend, SeatMap } from './SeatMap'
import type { PickedSeat } from './TicketPicker'

type Props = {
  map: EventSeatMap
  picked: PickedSeat[]
  onToggle: (seat: PickedSeat) => void
}

/**
 * The buyer's seat plan: one color per ticket category, taken seats greyed and
 * not clickable, picked seats ringed. Picking respects each ticket type's
 * "max per order" (the server checks it again).
 */
export function SeatPicker({ map, picked, onToggle }: Props) {
  const types = new Map(map.ticketTypes.map((t) => [t.id, t]))
  const pickedIds = new Set(picked.map((p) => p.eventSeatId))
  const pickedOf = (ticketTypeId: string) => picked.filter((p) => p.ticketTypeId === ticketTypeId).length

  return (
    <div className="space-y-3">
      <SeatMap
        sections={map.sections}
        stageLabel={map.venue.stageLabel}
        look={(section, row, seat) => {
          const type = seat.ticketTypeId ? types.get(seat.ticketTypeId) : undefined
          const selected = !!seat.eventSeatId && pickedIds.has(seat.eventSeatId)
          const full = !!type && !selected && pickedOf(type.id) >= type.maxPerOrder
          const buyable = !!type && type.available && seat.active && !seat.taken && !!seat.eventSeatId && !full
          return {
            fill: type && seat.active ? (type.color ?? '#ff3d7f') : null,
            interactive: buyable || selected,
            selected,
            taken: !!seat.taken,
            title: `${seatLabel(section, row, seat)}${type ? ` · ${type.name} · ${money(type.priceCents, map.currency)}` : ''}${seat.taken ? ' · déjà réservé' : !type ? ' · non disponible' : ''}`,
          }
        }}
        onSeatClick={(section, row, seat) => {
          const type = seat.ticketTypeId ? types.get(seat.ticketTypeId) : undefined
          if (!type || !seat.eventSeatId) return
          onToggle({
            eventSeatId: seat.eventSeatId,
            label: seatLabel(section, row, seat),
            ticketTypeId: type.id,
            ticketTypeName: type.name,
            priceCents: type.priceCents,
            color: type.color,
          })
        }}
      />
      <SeatLegend
        items={[
          ...map.ticketTypes.map((t) => ({ label: t.name, color: t.color, hint: t.available ? money(t.priceCents, map.currency) : 'complet' })),
          { label: 'Réservé', color: 'var(--color-surface-3)' },
        ]}
      />
    </div>
  )
}
