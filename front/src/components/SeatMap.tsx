import { useState } from 'react'
import type { PlanRow, PlanSeat, PlanSection } from '../lib/seating'

const UNIT = 24 // px per seat, on the plan grid
const RADIUS = 8.5
const GUTTER = 28 // room for row labels on the left of each block
const STAGE = 64 // height reserved for the stage at the top

export type SeatLook = {
  /** Fill color; null = not on sale (drawn as a faint outline). */
  fill: string | null
  /** Clickable seat (hover state, pointer). */
  interactive: boolean
  /** Selected by the user: white ring. */
  selected?: boolean
  /** Held by an order: greyed with a cross. */
  taken?: boolean
  title: string
}

type Props = {
  sections: PlanSection[]
  stageLabel?: string | null
  look: (section: PlanSection, row: PlanRow, seat: PlanSeat) => SeatLook
  onSeatClick?: (section: PlanSection, row: PlanRow, seat: PlanSeat) => void
  /** Editors: click a row label / block name to act on the whole row / block. */
  onRowClick?: (section: PlanSection, row: PlanRow) => void
  onSectionClick?: (section: PlanSection) => void
}

/**
 * Venue plan in SVG: blocks placed on a seat grid (originX/originY), rows
 * labelled on the left, the stage on top. The same component serves buyers
 * (pick seats), organizers (paint ticket types) and admins (disable seats):
 * the caller decides each seat's look and what a click does.
 */
export function SeatMap({ sections, stageLabel, look, onSeatClick, onRowClick, onSectionClick }: Props) {
  const [zoom, setZoom] = useState(1)

  const cols = Math.max(1, ...sections.map((s) => s.originX + s.seatsPerRow))
  const rows = Math.max(1, ...sections.map((s) => s.originY + s.rowCount + 1))
  const width = GUTTER + cols * UNIT + UNIT
  const height = STAGE + rows * UNIT + UNIT

  const x = (section: PlanSection, number: number) => GUTTER + (section.originX + number - 0.5) * UNIT
  const y = (section: PlanSection, rowIndex: number) => STAGE + (section.originY + rowIndex + 1.5) * UNIT

  return (
    <div className="space-y-2">
      <div className="flex items-center justify-end gap-1 text-xs text-muted">
        <span className="mr-1">Zoom</span>
        <button type="button" className="btn-ghost size-8 p-0" onClick={() => setZoom((z) => Math.max(0.5, z - 0.25))} aria-label="Dézoomer">
          −
        </button>
        <button type="button" className="btn-ghost size-8 p-0" onClick={() => setZoom((z) => Math.min(2.5, z + 0.25))} aria-label="Zoomer">
          +
        </button>
      </div>
      <div className="overflow-auto rounded-2xl border border-line bg-surface p-3">
        <svg
          width={width * zoom}
          height={height * zoom}
          viewBox={`0 0 ${width} ${height}`}
          className="mx-auto block select-none"
          role="group"
          aria-label="Plan de salle"
        >
          {/* Stage */}
          <rect x={GUTTER + UNIT} y={10} width={Math.max(cols * UNIT - 2 * UNIT, UNIT * 4)} height={30} rx={8} className="fill-surface-3" />
          <text x={GUTTER + (cols * UNIT) / 2} y={30} textAnchor="middle" className="fill-fg-soft text-[11px] font-bold tracking-[0.3em]">
            {stageLabel || 'SCÈNE'}
          </text>

          {sections.map((section) => (
            <g key={section.id}>
              <text
                x={x(section, 1) - RADIUS}
                y={y(section, 0) - UNIT * 0.95}
                className={`fill-muted text-[10px] font-semibold uppercase tracking-wider ${onSectionClick ? 'cursor-pointer hover:fill-white' : ''}`}
                onClick={onSectionClick && (() => onSectionClick(section))}
              >
                {section.name}
              </text>

              {section.rows.map((row) => (
                <g key={row.index}>
                  <text
                    x={x(section, 1) - UNIT * 0.85}
                    y={y(section, row.index) + 3.5}
                    textAnchor="middle"
                    className={`fill-muted text-[9px] font-semibold ${onRowClick ? 'cursor-pointer hover:fill-white' : ''}`}
                    onClick={onRowClick && (() => onRowClick(section, row))}
                  >
                    {row.label}
                  </text>

                  {row.seats.map((seat) => {
                    const l = look(section, row, seat)
                    const cx = x(section, seat.number)
                    const cy = y(section, row.index)
                    return (
                      <g
                        key={seat.id}
                        className={l.interactive ? 'cursor-pointer [&:hover>circle]:opacity-80' : ''}
                        onClick={l.interactive && onSeatClick ? () => onSeatClick(section, row, seat) : undefined}
                      >
                        <title>{l.title}</title>
                        <circle
                          cx={cx}
                          cy={cy}
                          r={RADIUS}
                          fill={l.taken ? 'var(--color-surface-3)' : (l.fill ?? 'transparent')}
                          stroke={l.selected ? '#ffffff' : l.fill ? 'none' : 'var(--color-line-strong)'}
                          strokeWidth={l.selected ? 2.5 : 1}
                          opacity={!seat.active ? 0.25 : 1}
                        />
                        {l.taken && (
                          <path d={`M${cx - 3.5} ${cy - 3.5}L${cx + 3.5} ${cy + 3.5}M${cx + 3.5} ${cy - 3.5}L${cx - 3.5} ${cy + 3.5}`} stroke="var(--color-muted)" strokeWidth={1.5} />
                        )}
                        {l.selected && <circle cx={cx} cy={cy} r={2.5} fill="#ffffff" />}
                      </g>
                    )
                  })}
                </g>
              ))}
            </g>
          ))}
        </svg>
      </div>
    </div>
  )
}

/** Color legend under a plan. */
export function SeatLegend({ items }: { items: { label: string; color: string | null; hint?: string }[] }) {
  return (
    <ul className="flex flex-wrap gap-x-5 gap-y-2 text-sm">
      {items.map((item) => (
        <li key={item.label} className="flex items-center gap-2 text-fg-soft">
          <span
            className="inline-block size-3.5 rounded-full border border-line-strong"
            style={item.color ? { background: item.color, borderColor: item.color } : undefined}
          />
          {item.label}
          {item.hint && <span className="text-muted">{item.hint}</span>}
        </li>
      ))}
    </ul>
  )
}
