import { useMemo, useState, type FormEvent, type ReactNode } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, apiJson, ApiError, patch, type Collection } from '../../lib/api'
import { currencySymbol, money } from '../../lib/format'
import type { EventSeatMap, PlanSeat } from '../../lib/seating'
import { CATEGORIES, type Category, type EventDetail, type TicketKind, type TicketType, type Venue } from '../../lib/types'
import { Badge, ErrorBox, Field, Spinner } from '../../components/ui'
import { SeatLegend, SeatMap } from '../../components/SeatMap'
import { useCategories } from './Categories'
import { EVENT_STATUS } from './Organizer'

type OwnedTicketType = TicketType & { quota: number; sold: number }
type OwnedEvent = Omit<EventDetail, 'ticketTypes'> & { ticketTypes: OwnedTicketType[] }

const TABS = [
  { key: 'infos', label: 'Infos' },
  { key: 'tarifs', label: 'Tarifs' },
  { key: 'plan', label: 'Plan de salle' },
  { key: 'publication', label: 'Publication' },
] as const
type Tab = (typeof TABS)[number]['key']

const TIMEZONES = ['Europe/Paris', 'Indian/Antananarivo', 'Indian/Reunion', 'Africa/Abidjan', 'America/Montreal', 'UTC']

/** "2026-12-28T20:00:00+00:00" → "2026-12-28T21:00" (browser local time, for <input type="datetime-local">). */
function toLocalInput(iso?: string): string {
  if (!iso) return ''
  const d = new Date(iso)
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

const fromLocalInput = (value: string) => (value ? new Date(value).toISOString() : null)

/**
 * Create / edit an event: infos, ticket types (category + price, seated or
 * general admission), seat plan painting, then publish / cancel / delete.
 */
export function EventEditor() {
  const { id } = useParams()
  const [params, setParams] = useSearchParams()
  const tab = (params.get('tab') as Tab | null) ?? 'infos'

  const { data: event, isPending, error } = useQuery({
    queryKey: ['organizer', 'event', id],
    queryFn: () => api<OwnedEvent>(`/api/organizer/events/${id}`),
    enabled: !!id,
  })

  if (!id) {
    return (
      <Shell title="Nouvel événement">
        <InfoForm />
      </Shell>
    )
  }
  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />

  const hasPlan = (event.venue.seatCount ?? 0) > 0
  const tabs = TABS.filter((t) => t.key !== 'plan' || hasPlan)

  return (
    <Shell
      title={event.title}
      badge={<Badge tone={EVENT_STATUS[event.status].tone}>{EVENT_STATUS[event.status].label}</Badge>}
      aside={
        <Link to={`/organizer/events/${event.id}`} className="btn-ghost">
          Statistiques
        </Link>
      }
    >
      <nav className="rail border-b border-line">
        {tabs.map((t) => (
          <button
            key={t.key}
            onClick={() => setParams({ tab: t.key }, { replace: true })}
            className={`-mb-px shrink-0 border-b-2 px-4 py-2.5 text-sm font-medium transition ${
              tab === t.key ? 'border-brand-500 text-white' : 'border-transparent text-muted hover:text-fg'
            }`}
          >
            {t.label}
          </button>
        ))}
      </nav>
      {tab === 'infos' && <InfoForm event={event} />}
      {tab === 'tarifs' && <TicketTypes event={event} />}
      {tab === 'plan' && hasPlan && <SeatPainter event={event} />}
      {tab === 'publication' && <Publication event={event} />}
    </Shell>
  )
}

function Shell({ title, badge, aside, children }: { title: string; badge?: ReactNode; aside?: ReactNode; children: ReactNode }) {
  return (
    <div className="space-y-6">
      <Link to="/organizer" className="text-sm text-muted hover:text-white">
        ← Espace organisateur
      </Link>
      <div className="flex flex-wrap items-center gap-3">
        <h1 className="text-2xl font-bold text-fg">{title}</h1>
        {badge}
        <div className="ml-auto">{aside}</div>
      </div>
      {children}
    </div>
  )
}

/* ------------------------------------------------------------------ Infos */

function InfoForm({ event }: { event?: OwnedEvent }) {
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const venues = useQuery({ queryKey: ['venues'], queryFn: () => api<Collection<Venue & { '@id': string }>>('/api/venues?itemsPerPage=100') })
  const [form, setForm] = useState({
    title: event?.title ?? '',
    description: event?.description ?? '',
    category: (event?.category ?? 'concert') as Category,
    venue: event?.venue['@id'] ?? '',
    startsAt: toLocalInput(event?.startsAt),
    endsAt: toLocalInput(event?.endsAt),
    timezone: event?.timezone ?? 'Europe/Paris',
    coverImageUrl: event?.coverImageUrl ?? '',
  })
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }))

  const save = useMutation({
    mutationFn: () => {
      const payload = { ...form, startsAt: fromLocalInput(form.startsAt), endsAt: fromLocalInput(form.endsAt), coverImageUrl: form.coverImageUrl.trim() || null }
      return event ? patch<OwnedEvent>(`/api/events/${event.id}`, payload) : api<OwnedEvent>('/api/events', { method: 'POST', json: payload })
    },
    onSuccess: (saved) => {
      queryClient.invalidateQueries({ queryKey: ['organizer'] })
      if (!event) navigate(`/organizer/events/${saved.id}/edit?tab=tarifs`)
    },
  })

  const fieldError = (path: string) => (save.error instanceof ApiError ? save.error.fieldError(path) : undefined)
  const selectedVenue = venues.data?.member.find((v) => v['@id'] === form.venue)

  function submit(e: FormEvent) {
    e.preventDefault()
    save.mutate()
  }

  return (
    <form onSubmit={submit} className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div className="card space-y-4 p-6">
        <Field label="Titre" error={fieldError('title')}>
          <input className="input" required minLength={3} maxLength={150} value={form.title} onChange={set('title')} />
        </Field>
        <Field label="Description" error={fieldError('description')}>
          <textarea className="input min-h-36" required value={form.description} onChange={set('description')} />
        </Field>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Genre" error={fieldError('category')}>
            <select className="input" value={form.category} onChange={set('category')}>
              {(Object.keys(CATEGORIES) as Category[]).map((c) => (
                <option key={c} value={c}>
                  {CATEGORIES[c]}
                </option>
              ))}
            </select>
          </Field>
          <Field label="Salle" error={fieldError('venue')}>
            <select className="input" required value={form.venue} onChange={set('venue')}>
              <option value="">Choisir…</option>
              {venues.data?.member.map((v) => (
                <option key={v['@id']} value={v['@id']}>
                  {v.name} · {v.city} ({v.capacity} pl.{v.seatCount ? `, plan ${v.seatCount} sièges` : ''})
                </option>
              ))}
            </select>
          </Field>
          <Field label="Début" error={fieldError('startsAt')}>
            <input className="input" type="datetime-local" required value={form.startsAt} onChange={set('startsAt')} />
          </Field>
          <Field label="Fin" error={fieldError('endsAt')}>
            <input className="input" type="datetime-local" required value={form.endsAt} onChange={set('endsAt')} />
          </Field>
          <Field label="Fuseau horaire affiché" error={fieldError('timezone')}>
            <select className="input" value={form.timezone} onChange={set('timezone')}>
              {TIMEZONES.map((tz) => (
                <option key={tz}>{tz}</option>
              ))}
            </select>
          </Field>
        </div>
        {selectedVenue && (
          <p className="text-xs text-muted">
            {selectedVenue.seatCount ? `Plan numéroté de ${selectedVenue.seatCount} sièges : vous pourrez y placer vos tarifs assis. ` : 'Pas de plan numéroté : placement libre uniquement. '}
            Capacité totale {selectedVenue.capacity} personnes.
          </p>
        )}
      </div>

      <div className="space-y-4">
        <div className="card space-y-3 p-5">
          <Field label="Image de couverture (URL)" error={fieldError('coverImageUrl')}>
            <input className="input" type="url" placeholder="https://…" value={form.coverImageUrl} onChange={set('coverImageUrl')} />
          </Field>
          <div className="aspect-[4/3] overflow-hidden rounded-xl bg-surface-2">
            {form.coverImageUrl && <img src={form.coverImageUrl} alt="" className="size-full object-cover" />}
          </div>
        </div>
        {save.error && !(save.error instanceof ApiError && save.error.violations.length) && <ErrorBox error={save.error} />}
        {save.isSuccess && event && <p className="text-sm text-emerald-300">Enregistré.</p>}
        <button className="btn-primary w-full py-3" disabled={save.isPending}>
          {event ? 'Enregistrer' : "Créer l'événement"}
        </button>
      </div>
    </form>
  )
}

/* ---------------------------------------------------------------- Tarifs */

type TicketDraft = { category: string; kind: TicketKind; name: string; price: string; quota: string; maxPerOrder: string; description: string }

const EMPTY_TICKET: TicketDraft = { category: '', kind: 'general', name: '', price: '', quota: '', maxPerOrder: '10', description: '' }

function TicketTypes({ event }: { event: OwnedEvent }) {
  const queryClient = useQueryClient()
  const categories = useCategories()
  const [editing, setEditing] = useState<OwnedTicketType | null>(null)
  const [draft, setDraft] = useState<TicketDraft>(EMPTY_TICKET)
  const hasPlan = (event.venue.seatCount ?? 0) > 0
  const editable = event.status === 'draft' || event.status === 'published'

  const refresh = () => queryClient.invalidateQueries({ queryKey: ['organizer'] })

  const save = useMutation({
    mutationFn: () => {
      const payload = {
        category: draft.category,
        name: draft.name.trim(),
        priceCents: Math.round(Number(draft.price.replace(',', '.') || 0) * 100),
        maxPerOrder: Number(draft.maxPerOrder),
        description: draft.description.trim() || null,
        ...(draft.kind === 'general' && { quota: Number(draft.quota) }),
      }
      return editing
        ? patch(`/api/ticket_types/${editing.id}`, payload)
        : api('/api/ticket_types', { method: 'POST', json: { ...payload, event: `/api/events/${event.id}`, kind: draft.kind } })
    },
    onSuccess: () => {
      setEditing(null)
      setDraft(EMPTY_TICKET)
      refresh()
    },
  })

  const remove = useMutation({
    mutationFn: (id: string) => api(`/api/ticket_types/${id}`, { method: 'DELETE' }),
    onSuccess: refresh,
  })

  function edit(tt: OwnedTicketType) {
    setEditing(tt)
    setDraft({
      category: tt.category ? `/api/ticket_categories/${tt.category.id}` : '',
      kind: tt.kind,
      name: tt.name === tt.category?.name ? '' : tt.name,
      price: String(tt.priceCents / 100),
      quota: String(tt.quota),
      maxPerOrder: String(tt.maxPerOrder ?? 10),
      description: tt.description ?? '',
    })
  }

  const fieldError = (path: string) => (save.error instanceof ApiError ? save.error.fieldError(path) : undefined)
  const active = categories.data?.member.filter((c) => !c.archived) ?? []

  return (
    <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_360px]">
      <section className="card overflow-hidden">
        {event.ticketTypes.length === 0 ? (
          <p className="p-6 text-sm text-muted">Aucun tarif. Ajoutez par exemple un tarif VIP en places assises et une Fan zone en placement libre.</p>
        ) : (
          <table className="w-full text-left text-sm">
            <thead className="bg-surface-2 text-xs uppercase text-muted">
              <tr>
                <th className="px-4 py-2">Tarif</th>
                <th className="px-4 py-2">Type</th>
                <th className="px-4 py-2 text-right">Prix</th>
                <th className="px-4 py-2 text-right">Vendus / quota</th>
                <th className="px-4 py-2" />
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {event.ticketTypes.map((tt) => (
                <tr key={tt.id}>
                  <td className="px-4 py-3">
                    <span className="flex items-center gap-2 font-medium text-fg">
                      <span className="size-3 rounded-full" style={{ background: tt.category?.color }} />
                      {tt.name}
                    </span>
                  </td>
                  <td className="px-4 py-3 text-muted">{tt.kind === 'seated' ? 'Places assises' : 'Placement libre'}</td>
                  <td className="px-4 py-3 text-right tabular-nums">{money(tt.priceCents, event.currency)}</td>
                  <td className="px-4 py-3 text-right tabular-nums">
                    {tt.sold} / {tt.quota}
                    {tt.kind === 'seated' && tt.quota === 0 && <span className="block text-xs text-amber-300">à placer sur le plan</span>}
                  </td>
                  <td className="whitespace-nowrap px-4 py-3 text-right text-xs font-medium">
                    {editable && (
                      <>
                        <button className="text-brand-400 hover:underline" onClick={() => edit(tt)}>
                          Modifier
                        </button>
                        <button className="ml-3 text-red-400 hover:underline" onClick={() => remove.mutate(tt.id)}>
                          Supprimer
                        </button>
                      </>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        {remove.error && (
          <div className="p-4">
            <ErrorBox error={remove.error instanceof ApiError && remove.error.status === 403 ? new ApiError(403, 'Ce tarif a déjà des commandes : il ne peut plus être supprimé.') : remove.error} />
          </div>
        )}
      </section>

      {editable && (
        <form
          onSubmit={(e) => {
            e.preventDefault()
            save.mutate()
          }}
          className="card h-fit space-y-4 p-5"
        >
          <h2 className="font-semibold text-fg">{editing ? `Modifier « ${editing.name} »` : 'Nouveau tarif'}</h2>
          {active.length === 0 && !categories.isPending ? (
            <p className="text-sm text-muted">
              Créez d'abord vos <Link to="/organizer/categories" className="text-brand-400 hover:underline">catégories de billets</Link>.
            </p>
          ) : (
            <>
              <Field label="Catégorie" error={fieldError('category')}>
                <select className="input" required value={draft.category} onChange={(e) => setDraft({ ...draft, category: e.target.value })}>
                  <option value="">Choisir…</option>
                  {active.map((c) => (
                    <option key={c.id} value={`/api/ticket_categories/${c.id}`}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </Field>
              <fieldset className="space-y-2" disabled={!!editing}>
                <legend className="label">Vente</legend>
                <div className="grid grid-cols-2 gap-2">
                  {(['general', 'seated'] as const).map((kind) => (
                    <button
                      key={kind}
                      type="button"
                      disabled={!!editing || (kind === 'seated' && !hasPlan)}
                      onClick={() => setDraft({ ...draft, kind })}
                      className={`rounded-xl border px-3 py-2 text-left text-sm transition disabled:cursor-not-allowed disabled:opacity-40 ${
                        draft.kind === kind ? 'border-brand-500 bg-brand-500/10 text-white' : 'border-line-strong text-fg-soft'
                      }`}
                    >
                      <span className="block font-semibold">{kind === 'seated' ? 'Places assises' : 'Placement libre'}</span>
                      <span className="text-xs text-muted">{kind === 'seated' ? 'Sièges numérotés' : 'Fan zone, fosse…'}</span>
                    </button>
                  ))}
                </div>
                {!hasPlan && <p className="text-xs text-muted">Cette salle n'a pas de plan numéroté.</p>}
              </fieldset>
              <Field label="Libellé (facultatif)" error={fieldError('name')}>
                <input className="input" maxLength={80} placeholder="Par défaut : le nom de la catégorie" value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} />
              </Field>
              <div className="grid grid-cols-2 gap-3">
                <Field label={`Prix (${currencySymbol(event.currency)})`} error={fieldError('priceCents')}>
                  <input className="input" inputMode="decimal" required placeholder="0 = gratuit" value={draft.price} onChange={(e) => setDraft({ ...draft, price: e.target.value })} />
                </Field>
                <Field label="Max / commande" error={fieldError('maxPerOrder')}>
                  <input className="input" type="number" min={1} max={20} required value={draft.maxPerOrder} onChange={(e) => setDraft({ ...draft, maxPerOrder: e.target.value })} />
                </Field>
              </div>
              {draft.kind === 'general' ? (
                <Field label="Nombre de billets" error={fieldError('quota')}>
                  <input className="input" type="number" min={1} required placeholder="ex. 2000" value={draft.quota} onChange={(e) => setDraft({ ...draft, quota: e.target.value })} />
                </Field>
              ) : (
                <p className="rounded-xl bg-surface-2 p-3 text-xs text-fg-soft">Le nombre de billets sera celui des sièges que vous attribuerez à ce tarif dans l'onglet « Plan de salle ».</p>
              )}
              {save.error && !(save.error instanceof ApiError && save.error.violations.length) && <ErrorBox error={save.error} />}
              <div className="flex gap-2">
                <button className="btn-primary flex-1" disabled={save.isPending}>
                  {editing ? 'Enregistrer' : 'Ajouter le tarif'}
                </button>
                {editing && (
                  <button
                    type="button"
                    className="btn-ghost"
                    onClick={() => {
                      setEditing(null)
                      setDraft(EMPTY_TICKET)
                    }}
                  >
                    Annuler
                  </button>
                )}
              </div>
            </>
          )}
        </form>
      )}
    </div>
  )
}

/* ---------------------------------------------------------- Plan de salle */

const NONE = '__none__'

function SeatPainter({ event }: { event: OwnedEvent }) {
  const queryClient = useQueryClient()
  const seated = event.ticketTypes.filter((t) => t.kind === 'seated')
  const [brush, setBrush] = useState<string>(seated[0]?.id ?? NONE)
  /** Local changes not saved yet: seat id → ticket type id (null = not on sale). */
  const [changes, setChanges] = useState<Map<string, string | null>>(new Map())

  const { data: map, isPending, error } = useQuery({
    queryKey: ['organizer', 'seat-map', event.id],
    queryFn: () => apiJson<EventSeatMap>(`/api/events/${event.id}/seat_map`),
  })

  const save = useMutation({
    mutationFn: () =>
      apiJson<EventSeatMap>(`/api/events/${event.id}/seating`, {
        method: 'POST',
        json: { assignments: [...changes].map(([seat, ticketType]) => ({ seat, ticketType })) },
      }),
    onSuccess: (fresh) => {
      queryClient.setQueryData(['organizer', 'seat-map', event.id], fresh)
      queryClient.invalidateQueries({ queryKey: ['organizer', 'event', event.id] })
      setChanges(new Map())
    },
  })

  const colorOf = useMemo(() => new Map(seated.map((t) => [t.id, t.category?.color ?? '#ff3d7f'])), [seated])
  const current = (seat: PlanSeat) => (changes.has(seat.id) ? changes.get(seat.id)! : (seat.ticketTypeId ?? null))

  function paint(seats: PlanSeat[]) {
    setChanges((previous) => {
      const next = new Map(previous)
      for (const seat of seats) {
        if (!seat.active || seat.taken) continue // held seats keep their price
        next.set(seat.id, brush === NONE ? null : brush)
      }
      return next
    })
  }

  if (seated.length === 0) {
    return <p className="card p-6 text-sm text-muted">Ajoutez d'abord un tarif « Places assises » dans l'onglet Tarifs.</p>
  }
  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />

  const counts = new Map<string, number>()
  for (const section of map.sections) for (const row of section.rows) for (const seat of row.seats) {
    const tt = current(seat)
    if (tt) counts.set(tt, (counts.get(tt) ?? 0) + 1)
  }

  return (
    <div className="space-y-4">
      <div className="card flex flex-wrap items-center gap-2 p-4">
        <span className="mr-2 text-sm font-medium text-fg-soft">Pinceau :</span>
        {seated.map((t) => (
          <button
            key={t.id}
            onClick={() => setBrush(t.id)}
            className={`flex items-center gap-2 rounded-full border px-3 py-1.5 text-sm transition ${brush === t.id ? 'border-white text-white' : 'border-line-strong text-fg-soft'}`}
          >
            <span className="size-3 rounded-full" style={{ background: colorOf.get(t.id) }} />
            {t.name} · {money(t.priceCents, event.currency)}
            <span className="text-xs text-muted">{counts.get(t.id) ?? 0}</span>
          </button>
        ))}
        <button
          onClick={() => setBrush(NONE)}
          className={`rounded-full border px-3 py-1.5 text-sm ${brush === NONE ? 'border-white text-white' : 'border-line-strong text-fg-soft'}`}
        >
          Gomme (pas en vente)
        </button>
        <div className="ml-auto flex items-center gap-3">
          {changes.size > 0 && <span className="text-xs text-amber-300">{changes.size} siège(s) modifié(s)</span>}
          <button className="btn-ghost" disabled={changes.size === 0} onClick={() => setChanges(new Map())}>
            Annuler
          </button>
          <button className="btn-primary" disabled={changes.size === 0 || save.isPending} onClick={() => save.mutate()}>
            Enregistrer le plan
          </button>
        </div>
      </div>
      <p className="text-xs text-muted">Cliquez un siège, une lettre de rangée (toute la rangée) ou un nom de bloc (tout le bloc). Les places déjà réservées gardent leur tarif.</p>
      {save.error && <ErrorBox error={save.error} />}
      <SeatMap
        sections={map.sections}
        stageLabel={map.venue.stageLabel}
        look={(section, row, seat) => {
          const tt = current(seat)
          return {
            fill: tt ? (colorOf.get(tt) ?? null) : null,
            interactive: seat.active && !seat.taken,
            taken: seat.taken,
            title: `${section.name} · Rang ${row.label} · Siège ${seat.number}${seat.taken ? ' (réservé)' : ''}`,
          }
        }}
        onSeatClick={(_, __, seat) => paint([seat])}
        onRowClick={(_, row) => paint(row.seats)}
        onSectionClick={(section) => paint(section.rows.flatMap((r) => r.seats))}
      />
      <SeatLegend items={[...seated.map((t) => ({ label: t.name, color: colorOf.get(t.id) ?? null, hint: `${counts.get(t.id) ?? 0} sièges` })), { label: 'Pas en vente', color: null }]} />
    </div>
  )
}

/* ------------------------------------------------------------ Publication */

function Publication({ event }: { event: OwnedEvent }) {
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [reason, setReason] = useState('')
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['organizer'] })

  const publish = useMutation({ mutationFn: () => api(`/api/events/${event.id}/publish`, { method: 'POST' }), onSuccess: refresh })
  const cancel = useMutation({ mutationFn: () => api(`/api/events/${event.id}/cancel`, { method: 'POST', json: { reason } }), onSuccess: refresh })
  const remove = useMutation({
    mutationFn: () => api(`/api/events/${event.id}`, { method: 'DELETE' }),
    onSuccess: () => {
      refresh()
      navigate('/organizer')
    },
  })

  const errors = (error: unknown) =>
    error instanceof ApiError && error.violations.length ? (
      <ul className="list-inside list-disc space-y-1 rounded-lg border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-300">
        {error.violations.map((v) => (
          <li key={v.message}>{v.message}</li>
        ))}
      </ul>
    ) : error ? (
      <ErrorBox error={error} />
    ) : null

  return (
    <div className="grid gap-4 md:grid-cols-2">
      {event.status === 'draft' && (
        <section className="card space-y-3 p-5">
          <h2 className="font-semibold text-fg">Publier</h2>
          <p className="text-sm text-muted">L'événement apparaît au catalogue et les ventes ouvrent.</p>
          {errors(publish.error)}
          <button className="btn-primary" disabled={publish.isPending} onClick={() => publish.mutate()}>
            Publier maintenant
          </button>
        </section>
      )}
      {event.status === 'published' && (
        <section className="card space-y-3 p-5">
          <h2 className="font-semibold text-fg">En vente</h2>
          <Link to={`/e/${event.slug}`} className="text-sm text-brand-400 hover:underline">
            Voir la page publique ↗
          </Link>
        </section>
      )}
      {(event.status === 'draft' || event.status === 'published') && (
        <section className="card space-y-3 p-5">
          <h2 className="font-semibold text-fg">Annuler l'événement</h2>
          <p className="text-sm text-muted">Les acheteurs sont remboursés automatiquement.</p>
          <input className="input" placeholder="Motif (affiché aux acheteurs)" value={reason} onChange={(e) => setReason(e.target.value)} />
          {errors(cancel.error)}
          <button className="btn-ghost border-red-500/40 text-red-300" disabled={reason.trim().length < 5 || cancel.isPending} onClick={() => cancel.mutate()}>
            Annuler l'événement
          </button>
        </section>
      )}
      {event.status === 'draft' && (
        <section className="card space-y-3 p-5">
          <h2 className="font-semibold text-fg">Supprimer le brouillon</h2>
          <p className="text-sm text-muted">Définitif. Un événement publié s'annule, il ne se supprime pas.</p>
          {errors(remove.error)}
          <button className="btn-ghost border-red-500/40 text-red-300" disabled={remove.isPending} onClick={() => remove.mutate()}>
            Supprimer
          </button>
        </section>
      )}
      {(event.status === 'cancelled' || event.status === 'completed') && <p className="card p-5 text-sm text-muted">Cet événement est {EVENT_STATUS[event.status].label.toLowerCase()} : plus aucune action possible.</p>}
    </div>
  )
}
