import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, apiJson, ApiError, patch, type Collection } from '../../lib/api'
import type { PlanRow, PlanSection, VenuePlan } from '../../lib/seating'
import type { Venue } from '../../lib/types'
import { ErrorBox, Field, Spinner } from '../../components/ui'
import { SeatLegend, SeatMap } from '../../components/SeatMap'

type AdminVenue = Venue & { id: string; capacity: number; seatCount: number }

/** Same row labels as the API: A…Z, AA, AB… */
function rowLabels(first: string, count: number): string[] {
  let index = [...first.toUpperCase()].reduce((n, letter) => n * 26 + letter.charCodeAt(0) - 64, 0)
  const labels: string[] = []
  for (let i = 0; i < count; i++, index++) {
    let n = index
    let label = ''
    while (n > 0) {
      label = String.fromCharCode(65 + ((n - 1) % 26)) + label
      n = Math.floor((n - 1) / 26)
    }
    labels.push(label)
  }
  return labels
}

/**
 * Admin: shared venues and their numbered seat plans (blocks of rows × seats).
 */
export default function Venues() {
  const queryClient = useQueryClient()
  const [selected, setSelected] = useState<string | null>(null)
  const venues = useQuery({ queryKey: ['venues'], queryFn: () => api<Collection<AdminVenue>>('/api/venues?itemsPerPage=100') })

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-fg">Salles et plans</h1>
        <p className="mt-1 text-sm text-muted">Salles partagées par tous les organisateurs. Un plan devient figé dès qu'un événement l'utilise.</p>
      </div>
      <div className="grid gap-6 lg:grid-cols-[280px_1fr]">
        <aside className="space-y-3">
          {venues.isPending ? (
            <Spinner />
          ) : venues.error ? (
            <ErrorBox error={venues.error} />
          ) : (
            <ul className="card divide-y divide-line overflow-hidden">
              {venues.data.member.map((v) => (
                <li key={v.id}>
                  <button
                    onClick={() => setSelected(v.id)}
                    className={`block w-full px-4 py-3 text-left transition hover:bg-surface-2 ${selected === v.id ? 'bg-surface-2' : ''}`}
                  >
                    <span className="block font-medium text-fg">{v.name}</span>
                    <span className="text-xs text-muted">
                      {v.city} · {v.capacity} pl. · {v.seatCount ? `${v.seatCount} sièges numérotés` : 'placement libre'}
                    </span>
                  </button>
                </li>
              ))}
            </ul>
          )}
          <button className="btn-ghost w-full" onClick={() => setSelected('new')}>
            + Nouvelle salle
          </button>
        </aside>

        {selected === 'new' ? (
          <VenueForm
            onSaved={(venue) => {
              queryClient.invalidateQueries({ queryKey: ['venues'] })
              setSelected(venue.id)
            }}
          />
        ) : selected ? (
          <VenueEditor key={selected} venue={venues.data?.member.find((v) => v.id === selected)} />
        ) : (
          <p className="card p-6 text-sm text-muted">Choisissez une salle pour modifier son plan.</p>
        )}
      </div>
    </div>
  )
}

function VenueForm({ venue, onSaved }: { venue?: AdminVenue; onSaved: (venue: AdminVenue) => void }) {
  const [form, setForm] = useState({
    name: venue?.name ?? '',
    address: venue?.address ?? '',
    city: venue?.city ?? '',
    country: venue?.country ?? 'FR',
    capacity: String(venue?.capacity ?? ''),
    stageLabel: venue?.stageLabel ?? 'SCÈNE',
  })
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }))

  const save = useMutation({
    mutationFn: () => {
      const payload = { ...form, capacity: Number(form.capacity), stageLabel: form.stageLabel.trim() || null }
      return venue ? patch<AdminVenue>(`/api/venues/${venue.id}`, payload) : api<AdminVenue>('/api/venues', { method: 'POST', json: payload })
    },
    onSuccess: onSaved,
  })
  const fieldError = (path: string) => (save.error instanceof ApiError ? save.error.fieldError(path) : undefined)

  function submit(e: FormEvent) {
    e.preventDefault()
    save.mutate()
  }

  return (
    <form onSubmit={submit} className="card grid gap-4 p-5 sm:grid-cols-2">
      <h2 className="font-semibold text-fg sm:col-span-2">{venue ? 'Informations' : 'Nouvelle salle'}</h2>
      <Field label="Nom" error={fieldError('name')}>
        <input className="input" required value={form.name} onChange={set('name')} />
      </Field>
      <Field label="Ville" error={fieldError('city')}>
        <input className="input" required value={form.city} onChange={set('city')} />
      </Field>
      <Field label="Adresse" error={fieldError('address')}>
        <input className="input" required value={form.address} onChange={set('address')} />
      </Field>
      <div className="grid grid-cols-3 gap-3">
        <Field label="Pays" error={fieldError('country')}>
          <input className="input uppercase" required maxLength={2} value={form.country} onChange={set('country')} />
        </Field>
        <Field label="Capacité" error={fieldError('capacity')}>
          <input className="input" type="number" min={1} required value={form.capacity} onChange={set('capacity')} />
        </Field>
        <Field label="Scène" error={fieldError('stageLabel')}>
          <input className="input" maxLength={40} value={form.stageLabel} onChange={set('stageLabel')} />
        </Field>
      </div>
      {save.error && !(save.error instanceof ApiError && save.error.violations.length) && <ErrorBox error={save.error} />}
      <div className="sm:col-span-2">
        <button className="btn-primary" disabled={save.isPending}>
          {venue ? 'Enregistrer' : 'Créer la salle'}
        </button>
      </div>
    </form>
  )
}

type SectionDraft = { name: string; firstRow: string; rowCount: string; seatsPerRow: string; originX: string; originY: string }

function VenueEditor({ venue }: { venue?: AdminVenue }) {
  const queryClient = useQueryClient()
  const [draft, setDraft] = useState<SectionDraft>({ name: 'Parterre', firstRow: 'A', rowCount: '8', seatsPerRow: '16', originX: '0', originY: '0' })
  const [seatError, setSeatError] = useState<string | null>(null)

  const plan = useQuery({
    queryKey: ['venue-plan', venue?.id],
    queryFn: () => apiJson<VenuePlan>(`/api/venues/${venue!.id}/plan`),
    enabled: !!venue,
  })
  const refresh = () => {
    queryClient.invalidateQueries({ queryKey: ['venue-plan', venue?.id] })
    queryClient.invalidateQueries({ queryKey: ['venues'] })
  }

  const addSection = useMutation({
    mutationFn: () =>
      api('/api/venue_sections', {
        method: 'POST',
        json: {
          venue: `/api/venues/${venue!.id}`,
          name: draft.name,
          firstRow: draft.firstRow.toUpperCase(),
          rowCount: Number(draft.rowCount),
          seatsPerRow: Number(draft.seatsPerRow),
          originX: Number(draft.originX),
          originY: Number(draft.originY),
          position: plan.data?.sections.length ?? 0,
        },
      }),
    onSuccess: refresh,
  })
  const removeSection = useMutation({ mutationFn: (id: string) => api(`/api/venue_sections/${id}`, { method: 'DELETE' }), onSuccess: refresh })
  const toggleSeat = useMutation({
    mutationFn: ({ id, active }: { id: string; active: boolean }) => patch(`/api/seats/${id}`, { active }),
    onSuccess: () => {
      setSeatError(null)
      refresh()
    },
    onError: (error) => setSeatError(error instanceof ApiError && error.status === 403 ? 'Siège utilisé par un événement : le plan est figé.' : 'Modification impossible.'),
  })

  if (!venue) return <Spinner />

  // Live preview of the block being drafted, drawn with the saved ones.
  const rows = Math.min(Number(draft.rowCount) || 0, 60)
  const perRow = Math.min(Number(draft.seatsPerRow) || 0, 80)
  const preview: PlanSection | null =
    rows > 0 && perRow > 0 && /^[A-Za-z]{1,2}$/.test(draft.firstRow)
      ? {
          id: 'preview',
          name: `${draft.name || 'Nouveau bloc'} (aperçu)`,
          position: 999,
          originX: Number(draft.originX) || 0,
          originY: Number(draft.originY) || 0,
          firstRow: draft.firstRow,
          rowCount: rows,
          seatsPerRow: perRow,
          rows: rowLabels(draft.firstRow, rows).map<PlanRow>((label, index) => ({
            label,
            index,
            seats: Array.from({ length: perRow }, (_, n) => ({ id: `preview-${index}-${n}`, number: n + 1, active: true })),
          })),
        }
      : null
  const set = (key: keyof SectionDraft) => (e: { target: { value: string } }) => setDraft((d) => ({ ...d, [key]: e.target.value }))
  const fieldError = (path: string) => (addSection.error instanceof ApiError ? addSection.error.fieldError(path) : undefined)

  return (
    <div className="space-y-6">
      <VenueForm venue={venue} onSaved={refresh} />

      <section className="card space-y-4 p-5">
        <div className="flex flex-wrap items-baseline justify-between gap-2">
          <h2 className="font-semibold text-fg">Plan numéroté</h2>
          <span className="text-sm text-muted">
            {venue.seatCount} siège(s) sur {venue.capacity} places
          </span>
        </div>
        {plan.isPending ? (
          <Spinner />
        ) : plan.error ? (
          <ErrorBox error={plan.error} />
        ) : (
          <>
            <SeatMap
              sections={preview ? [...plan.data.sections, preview] : plan.data.sections}
              stageLabel={plan.data.venue.stageLabel}
              look={(section, row, seat) => ({
                fill: section.id === 'preview' ? 'rgba(255,61,127,0.35)' : seat.active ? '#8d8d9c' : null,
                interactive: section.id !== 'preview',
                title: `${section.name} · Rang ${row.label} · Siège ${seat.number}${seat.active ? '' : ' (désactivé)'}`,
              })}
              onSeatClick={(_, __, seat) => toggleSeat.mutate({ id: seat.id, active: !seat.active })}
            />
            <SeatLegend items={[{ label: 'Siège actif', color: '#8d8d9c' }, { label: 'Désactivé (pilier, allée)', color: null }, { label: 'Bloc en préparation', color: 'rgba(255,61,127,0.35)' }]} />
            <p className="text-xs text-muted">Cliquez un siège pour le désactiver ou le réactiver.</p>
            {seatError && <ErrorBox error={new ApiError(403, seatError)} />}

            {plan.data.sections.length > 0 && (
              <ul className="divide-y divide-line rounded-xl border border-line text-sm">
                {plan.data.sections.map((s) => (
                  <li key={s.id} className="flex items-center justify-between gap-3 px-4 py-2.5">
                    <span>
                      <span className="font-medium text-fg">{s.name}</span>
                      <span className="text-muted">
                        {' '}
                        · rangées {s.rows[0]?.label}–{s.rows.at(-1)?.label} · {s.seatsPerRow} sièges/rangée
                      </span>
                    </span>
                    <button className="text-xs font-medium text-red-400 hover:underline" onClick={() => removeSection.mutate(s.id)}>
                      Supprimer
                    </button>
                  </li>
                ))}
              </ul>
            )}
            {removeSection.error && <ErrorBox error={removeSection.error instanceof ApiError && removeSection.error.status === 403 ? new ApiError(403, 'Bloc utilisé par un événement : il ne peut plus être supprimé.') : removeSection.error} />}
          </>
        )}
      </section>

      <form
        onSubmit={(e) => {
          e.preventDefault()
          addSection.mutate()
        }}
        className="card space-y-4 p-5"
      >
        <h2 className="font-semibold text-fg">Ajouter un bloc</h2>
        <div className="grid gap-3 sm:grid-cols-3">
          <Field label="Nom" error={fieldError('name')}>
            <input className="input" required value={draft.name} onChange={set('name')} />
          </Field>
          <Field label="Première rangée" error={fieldError('firstRow')}>
            <input className="input uppercase" required maxLength={2} value={draft.firstRow} onChange={set('firstRow')} />
          </Field>
          <Field label="Rangées" error={fieldError('rowCount')}>
            <input className="input" type="number" min={1} max={60} required value={draft.rowCount} onChange={set('rowCount')} />
          </Field>
          <Field label="Sièges par rangée" error={fieldError('seatsPerRow')}>
            <input className="input" type="number" min={1} max={80} required value={draft.seatsPerRow} onChange={set('seatsPerRow')} />
          </Field>
          <Field label="Position X (sièges)" error={fieldError('originX')}>
            <input className="input" type="number" min={0} max={500} value={draft.originX} onChange={set('originX')} />
          </Field>
          <Field label="Position Y (rangées)" error={fieldError('originY')}>
            <input className="input" type="number" min={0} max={500} value={draft.originY} onChange={set('originY')} />
          </Field>
        </div>
        {addSection.error && !(addSection.error instanceof ApiError && addSection.error.violations.some((v) => ['name', 'firstRow', 'seatsPerRow', 'originX', 'originY'].includes(v.propertyPath))) && (
          <ErrorBox error={addSection.error} />
        )}
        <button className="btn-primary" disabled={addSection.isPending}>
          Générer le bloc ({rows * perRow} sièges)
        </button>
      </form>
    </div>
  )
}
