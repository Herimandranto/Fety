import { useEffect, useLayoutEffect, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react'
import { footprint, overlaps, type PlanRow, type PlanSeat, type PlanSection } from '../lib/seating'

const UNIT = 24 // px per seat, on the plan grid
const RADIUS = 8.5
const GUTTER = 28 // left margin: the row labels of a block at x=0 sit in it
const STAGE = 64 // height reserved for the stage at the top
const PAD = 6 // block frame padding around its footprint
const MAX_ZOOM = 2.5
const MIN_ZOOM = 0.25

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
  /**
   * Admin layout: movable blocks are dragged from anywhere, snapping to the
   * seat grid. Called on drop with the new origin (never negative).
   */
  onSectionMove?: (section: PlanSection, originX: number, originY: number) => void
  /** Which blocks can be dragged (default: all, when onSectionMove is set). */
  canMove?: (section: PlanSection) => boolean
  /** Admin: a click anywhere on a block selects it. */
  onSectionSelect?: (section: PlanSection) => void
  /** Highlighted block (white frame); the others are dimmed. */
  selectedId?: string | null
}

/** While dragging, scale and plan size stay frozen so the pointer maps to stable grid cells. */
type Drag = { id: string; startX: number; startY: number; dx: number; dy: number; scale: number; cols: number; rows: number }

/**
 * Venue plan in SVG: blocks placed on a seat grid (originX/originY), each in a
 * frame tinted with its color, rows labelled on the left, the stage on top.
 *
 * The plan fits the available width by default; with several blocks, a chip
 * per block zooms onto it, so big venues stay usable on a phone. The same
 * component serves buyers (pick seats), organizers (paint ticket types) and
 * admins (lay out blocks, disable seats): the caller decides each seat's look
 * and what a click does.
 */
export function SeatMap({ sections, stageLabel, look, onSeatClick, onRowClick, onSectionClick, onSectionMove, canMove, onSectionSelect, selectedId }: Props) {
  const scroller = useRef<HTMLDivElement>(null)
  const svg = useRef<SVGSVGElement>(null)
  /** A drag ends with a click on whatever is under the pointer: swallow it. */
  const swallowClick = useRef(false)
  const [available, setAvailable] = useState(0)
  /** null = fit to width. */
  const [zoom, setZoom] = useState<number | null>(null)
  const [drag, setDrag] = useState<Drag | null>(null)
  const [focus, setFocus] = useState<string | null>(null)
  const pendingScroll = useRef<{ left: number; top: number } | null>(null)

  useLayoutEffect(() => {
    const el = scroller.current
    if (!el) return
    const observer = new ResizeObserver(([entry]) => entry && setAvailable(entry.contentRect.width))
    observer.observe(el)
    return () => observer.disconnect()
  }, [])

  // Blocks as drawn: the dragged one follows the pointer.
  const placed = sections.map((s) =>
    drag?.id === s.id ? { ...s, originX: Math.max(0, s.originX + drag.dx), originY: Math.max(0, s.originY + drag.dy) } : s,
  )
  const clashing = new Set(placed.filter((s) => placed.some((o) => o !== s && overlaps(s, o))).map((s) => s.id))

  // Editors get spare room on the right and below to drag blocks into.
  const spare = onSectionMove ? 8 : 0
  const cols = Math.max(drag?.cols ?? 0, Math.max(4, ...placed.map((s) => footprint(s).x2)) + spare)
  const rows = Math.max(drag?.rows ?? 0, Math.max(1, ...placed.map((s) => footprint(s).y2)) + spare)
  const width = GUTTER + cols * UNIT + UNIT
  const height = STAGE + rows * UNIT + UNIT

  const fit = available > 0 ? Math.min(1.25, Math.max(MIN_ZOOM, available / width)) : 1
  const scale = drag?.scale ?? zoom ?? fit

  useEffect(() => {
    if (pendingScroll.current && scroller.current) {
      scroller.current.scrollTo({ ...pendingScroll.current, behavior: 'smooth' })
      pendingScroll.current = null
    }
  }, [scale])

  const x = (section: PlanSection, number: number) => GUTTER + (section.originX + number - 0.5) * UNIT
  const y = (section: PlanSection, rowIndex: number) => STAGE + (section.originY + rowIndex + 1.5) * UNIT
  const frame = (section: PlanSection) => {
    const f = footprint(section)
    return {
      x: GUTTER + f.x1 * UNIT + UNIT * 0.15 - PAD / 2,
      y: STAGE + f.y1 * UNIT + 4 - PAD / 2,
      w: (f.x2 - f.x1) * UNIT - UNIT * 0.15 + PAD,
      h: (f.y2 - f.y1) * UNIT + PAD,
    }
  }

  /** Zoom so one block fills the view, then scroll it into place. */
  function zoomTo(section: PlanSection) {
    const f = frame(section)
    const next = Math.min(MAX_ZOOM, Math.max(1, (available - 16) / f.w))
    setFocus(section.id)
    pendingScroll.current = { left: Math.max(0, f.x * next - 8), top: Math.max(0, (f.y - STAGE / 2) * next) }
    if (next === scale && scroller.current) {
      scroller.current.scrollTo({ ...pendingScroll.current, behavior: 'smooth' })
      pendingScroll.current = null
    }
    setZoom(next)
  }

  // A block is grabbed anywhere (frame, name, seats). The pointer is only
  // captured once it moves, so a plain click still reaches the seat.
  const movable = (section: PlanSection) => !!onSectionMove && (canMove?.(section) ?? true)

  function startDrag(section: PlanSection, e: ReactPointerEvent) {
    if (!movable(section) || e.button !== 0) return
    e.preventDefault()
    setDrag({ id: section.id, startX: e.clientX, startY: e.clientY, dx: 0, dy: 0, scale, cols, rows })
  }
  function moveDrag(e: ReactPointerEvent) {
    if (!drag) return
    const dx = Math.round((e.clientX - drag.startX) / (UNIT * scale))
    const dy = Math.round((e.clientY - drag.startY) / (UNIT * scale))
    if (dx !== drag.dx || dy !== drag.dy) {
      if (!svg.current?.hasPointerCapture(e.pointerId)) svg.current?.setPointerCapture(e.pointerId)
      setDrag({ ...drag, dx, dy })
    }
  }
  function endDrag() {
    if (!drag) return
    const section = sections.find((s) => s.id === drag.id)
    setDrag(null)
    if (section && (drag.dx || drag.dy)) {
      swallowClick.current = true
      onSectionMove?.(section, Math.max(0, section.originX + drag.dx), Math.max(0, section.originY + drag.dy))
    }
  }

  const step = (delta: number) => setZoom(Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, Math.round((scale + delta) * 4) / 4)))

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted">
        {sections.length > 1 ? (
          <div className="flex flex-wrap gap-1.5" role="toolbar" aria-label="Blocs">
            <button
              type="button"
              onClick={() => {
                setFocus(null)
                setZoom(null)
              }}
              className={`rounded-full border px-2.5 py-1 transition ${zoom === null ? 'border-fg-soft text-fg' : 'border-line text-muted hover:text-fg'}`}
            >
              Tout le plan
            </button>
            {sections.map((s) => (
              <button
                key={s.id}
                type="button"
                onClick={() => zoomTo(s)}
                className={`flex items-center gap-1.5 rounded-full border px-2.5 py-1 transition ${zoom !== null && focus === s.id ? 'border-fg-soft text-fg' : 'border-line text-muted hover:text-fg'}`}
              >
                <span className="size-2 rounded-full" style={{ background: s.color }} />
                {s.name}
              </button>
            ))}
          </div>
        ) : (
          <span />
        )}
        <div className="flex items-center gap-1">
          <button type="button" className="btn-ghost size-8 p-0" onClick={() => step(-0.25)} aria-label="Dézoomer">
            −
          </button>
          <span className="w-10 text-center tabular-nums">{Math.round(scale * 100)} %</span>
          <button type="button" className="btn-ghost size-8 p-0" onClick={() => step(0.25)} aria-label="Zoomer">
            +
          </button>
        </div>
      </div>
      <div ref={scroller} className="max-h-[75vh] overflow-auto rounded-2xl border border-line bg-surface p-2">
        <svg
          ref={svg}
          width={width * scale}
          height={height * scale}
          viewBox={`0 0 ${width} ${height}`}
          className={`block select-none ${zoom === null ? 'mx-auto' : ''} ${drag ? 'cursor-grabbing' : ''}`}
          role="group"
          aria-label="Plan de salle"
          onPointerMove={moveDrag}
          onPointerUp={endDrag}
          onPointerCancel={() => setDrag(null)}
          onClickCapture={(e) => {
            if (swallowClick.current) {
              swallowClick.current = false
              e.stopPropagation()
            }
          }}
        >
          {/* Stage */}
          <rect x={GUTTER + UNIT} y={10} width={Math.max(cols * UNIT - 2 * UNIT, UNIT * 4)} height={30} rx={8} className="fill-surface-3" />
          <text x={GUTTER + (cols * UNIT) / 2} y={30} textAnchor="middle" className="fill-fg-soft text-[11px] font-bold tracking-[0.3em]">
            {stageLabel || 'SCÈNE'}
          </text>

          {placed.map((section) => {
            const f = frame(section)
            const clash = clashing.has(section.id)
            const dragging = drag?.id === section.id
            const selected = selectedId === section.id
            const canDrag = movable(section)
            return (
              <g
                key={section.id}
                opacity={dragging ? 0.85 : selectedId && !selected ? 0.45 : 1}
                onPointerDown={(e) => startDrag(section, e)}
                onClick={onSectionSelect && (() => onSectionSelect(section))}
                className={canDrag ? (dragging ? 'cursor-grabbing' : 'cursor-grab') : onSectionSelect && !selected ? 'cursor-pointer' : undefined}
              >
                {/* Block frame, tinted with its color: drag handle for editors. */}
                <rect
                  x={f.x}
                  y={f.y}
                  width={f.w}
                  height={f.h}
                  rx={10}
                  fill={section.color}
                  fillOpacity={dragging || selected ? 0.16 : 0.08}
                  stroke={clash ? '#ef4444' : selected ? '#ffffff' : section.color}
                  strokeOpacity={clash || selected ? 1 : 0.45}
                  strokeWidth={clash || selected ? 2 : 1}
                  strokeDasharray={clash ? '6 4' : undefined}
                >
                  <title>{canDrag ? `Glisser pour déplacer « ${section.name} »` : onSectionSelect ? `Modifier « ${section.name} »` : section.name}</title>
                </rect>
                <text
                  x={x(section, 1) - RADIUS}
                  y={y(section, 0) - UNIT * 0.95}
                  fill={section.color}
                  className={`text-[10px] font-bold uppercase tracking-wider ${canDrag ? '' : onSectionClick || onSectionSelect ? 'cursor-pointer hover:opacity-75' : ''}`}
                  style={{ filter: 'brightness(1.6)' }}
                  onClick={onSectionSelect ? undefined : onSectionClick && (() => onSectionClick(section))}
                >
                  {canDrag ? '⠿ ' : ''}
                  {section.name}
                  {clash ? ' — chevauchement' : ''}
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
            )
          })}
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
