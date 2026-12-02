import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, apiJson, ApiError, patch, type Collection } from '../../lib/api'
import { freeSpots, overlaps, SECTION_PALETTE, type PlanRow, type PlanSection, type VenuePlan } from '../../lib/seating'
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
      <div className="grid gap-6 lg:grid-cols-[280px_minmax(0,1fr)]">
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
          <VenueEditor
            key={selected}
            venue={venues.data?.member.find((v) => v.id === selected)}
            onDeleted={() => {
              setSelected(null)
              queryClient.invalidateQueries({ queryKey: ['venues'] })
            }}
          />
        ) : (
          <p className="card p-6 text-sm text-muted">Choisissez une salle pour modifier son plan.</p>
        )}
      </div>
    </div>
  )
}

function VenueForm({ venue, onSaved, onDeleted }: { venue?: AdminVenue; onSaved: (venue: AdminVenue) => void; onDeleted?: () => void }) {
  const [confirmDelete, setConfirmDelete] = useState(false)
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
  const remove = useMutation({ mutationFn: () => api(`/api/venues/${venue!.id}`, { method: 'DELETE' }), onSuccess: onDeleted })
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
      <div className="flex flex-wrap items-center justify-between gap-3 sm:col-span-2">
        <button className="btn-primary" disabled={save.isPending}>
          {venue ? 'Enregistrer' : 'Créer la salle'}
        </button>
        {venue &&
          onDeleted &&
          (confirmDelete ? (
            <span className="flex items-center gap-3 text-sm">
              <span className="text-fg-soft">
                Supprimer « {venue.name} »{venue.seatCount ? ` et ses ${venue.seatCount} sièges` : ''} ? Action définitive.
              </span>
              <button type="button" className="font-medium text-red-400 hover:underline disabled:opacity-50" disabled={remove.isPending} onClick={() => remove.mutate()}>
                Oui, supprimer
              </button>
              <button type="button" className="text-muted hover:text-fg" onClick={() => setConfirmDelete(false)}>
                Non
              </button>
            </span>
          ) : (
            <button type="button" className="text-sm font-medium text-red-400 hover:underline" onClick={() => setConfirmDelete(true)}>
              Supprimer la salle
            </button>
          ))}
      </div>
      {remove.error && (
        <div className="sm:col-span-2">
          <ErrorBox
            error={
              remove.error instanceof ApiError && remove.error.status === 403
                ? new ApiError(403, 'Salle utilisée par au moins un événement (même passé ou brouillon) : elle ne peut pas être supprimée.')
                : remove.error
            }
          />
        </div>
      )}
    </form>
  )
}

/** Palette swatches + free color input. */
function ColorPicker({ value, onChange, label }: { value: string; onChange: (color: string) => void; label: string }) {
  return (
    <div className="flex flex-wrap items-center gap-1.5" role="radiogroup" aria-label={label}>
      {SECTION_PALETTE.map((c) => (
        <button
          key={c}
          type="button"
          role="radio"
          aria-checked={value === c}
          aria-label={c}
          onClick={() => onChange(c)}
          className={`size-6 rounded-full border-2 transition ${value === c ? 'border-white' : 'border-transparent hover:scale-110'}`}
          style={{ background: c }}
        />
      ))}
      <input
        type="color"
        aria-label={`${label} : autre couleur`}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        className="size-7 cursor-pointer rounded-full border border-line bg-transparent"
      />
    </div>
  )
}


/**
 * What the plan editor is doing. Kept apart on purpose:
 *  - browse: plan + block list, click a block to edit it
 *  - edit:   one existing block (name, color, position); only it can be dragged
 *  - create: a new block drafted as a preview; only the preview can be dragged
 */
type Mode = { kind: 'browse' } | { kind: 'edit'; id: string } | { kind: 'create' }

type SectionDraft = { name: string; color: string; firstRow: string; rowCount: string; seatsPerRow: string; originX: number; originY: number }

function VenueEditor({ venue, onDeleted }: { venue?: AdminVenue; onDeleted: () => void }) {
  const queryClient = useQueryClient()
  const [mode, setMode] = useState<Mode>({ kind: 'browse' })
  const [draft, setDraft] = useState<SectionDraft | null>(null)
  const [planError, setPlanError] = useState<string | null>(null)
  /** Edit form of the selected block (name, color, position): drawn live on the plan, saved with "Enregistrer". */
  const [pending, setPending] = useState<(BlockChanges & { id: string }) | null>(null)

  const plan = useQuery({
    queryKey: ['venue-plan', venue?.id],
    queryFn: () => apiJson<VenuePlan>(`/api/venues/${venue!.id}/plan`),
    enabled: !!venue,
  })
  const refresh = () => {
    queryClient.invalidateQueries({ queryKey: ['venue-plan', venue?.id] })
    queryClient.invalidateQueries({ queryKey: ['venues'] })
  }
  const sections = plan.data?.sections ?? []
  const editing = mode.kind === 'edit' ? sections.find((s) => s.id === mode.id) : undefined

  const toggleSeat = useMutation({
    mutationFn: ({ id, active }: { id: string; active: boolean }) => patch(`/api/seats/${id}`, { active }),
    onSuccess: () => {
      setPlanError(null)
      refresh()
    },
    onError: (error) => setPlanError(error instanceof ApiError && error.status === 403 ? 'Siège utilisé par un événement : le plan est figé.' : 'Modification impossible.'),
  })

  if (!venue) return <Spinner />

  function startCreate() {
    const spot = freeSpots(sections).right
    setDraft({
      name: sections.length ? 'Nouveau bloc' : 'Parterre',
      color: SECTION_PALETTE.find((c) => !sections.some((s) => s.color === c)) ?? '#64748b',
      firstRow: 'A',
      rowCount: '8',
      seatsPerRow: '16',
      ...spot,
    })
    setPlanError(null)
    setMode({ kind: 'create' })
  }
  function select(section: PlanSection) {
    if (mode.kind === 'create' || section.id === 'preview' || (mode.kind === 'edit' && mode.id === section.id)) return
    setPlanError(null)
    setPending(null)
    setMode({ kind: 'edit', id: section.id })
  }

  const preview = mode.kind === 'create' && draft ? previewOf(draft) : null
  // The edit form belongs to one block: changes made for another one are dropped.
  const form: BlockChanges | null = editing ? (pending?.id === editing.id ? pending : changesOf(editing)) : null
  const setForm = (changes: BlockChanges) => editing && setPending({ ...changes, id: editing.id })
  const edited = sections.map((s) => (form && s.id === editing?.id ? { ...s, ...form } : s))
  const shown = preview ? [...edited, preview] : edited

  return (
    <div className="space-y-6">
      <VenueForm venue={venue} onSaved={refresh} onDeleted={onDeleted} />

      <section className="card space-y-4 p-5">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h2 className="font-semibold text-fg">Plan numéroté</h2>
            <p className="text-sm text-muted">
              {venue.seatCount} siège(s) sur {venue.capacity} places · {sections.length} bloc(s)
            </p>
          </div>
          {mode.kind === 'browse' && (
            <button type="button" className="btn-primary" onClick={startCreate}>
              + Ajouter un bloc
            </button>
          )}
        </div>

        {plan.isPending ? (
          <Spinner />
        ) : plan.error ? (
          <ErrorBox error={plan.error} />
        ) : (
          <>
            <ModeBanner mode={mode} editing={editing} />
            <SeatMap
              sections={shown}
              stageLabel={plan.data.venue.stageLabel}
              selectedId={mode.kind === 'edit' ? mode.id : mode.kind === 'create' ? 'preview' : null}
              look={(section, row, seat) => ({
                fill: section.id === 'preview' ? `${section.color}99` : seat.active ? section.color : null,
                // Seats are toggled only on the block being edited; elsewhere a click selects the block.
                interactive: mode.kind === 'edit' && section.id === mode.id,
                title: `${section.name} · Rang ${row.label} · Siège ${seat.number}${seat.active ? '' : ' (désactivé)'}`,
              })}
              onSeatClick={(_, __, seat) => toggleSeat.mutate({ id: seat.id, active: !seat.active })}
              onSectionSelect={mode.kind === 'create' ? undefined : select}
              canMove={(section) => (mode.kind === 'create' ? section.id === 'preview' : mode.kind === 'edit' && section.id === mode.id)}
              onSectionMove={(section, originX, originY) => {
                if (section.id === 'preview') setDraft((d) => d && { ...d, originX, originY })
                else if (form) setForm({ ...form, originX, originY })
              }}
            />
            <SeatLegend items={[{ label: 'Siège actif (couleur du bloc)', color: '#8d8d9c' }, { label: 'Désactivé (pilier, allée)', color: null }]} />
            {planError && <ErrorBox error={new ApiError(422, planError)} />}

            {mode.kind === 'create' && draft ? (
              <CreateBlockPanel
                venue={venue}
                sections={sections}
                draft={draft}
                onChange={setDraft}
                onCancel={() => setMode({ kind: 'browse' })}
                onCreated={(id) => {
                  refresh()
                  setMode({ kind: 'edit', id })
                }}
              />
            ) : editing && form ? (
              <EditBlockPanel
                key={editing.id}
                section={editing}
                sections={sections}
                form={form}
                onChange={setForm}
                onSaved={refresh}
                onDeleted={() => {
                  refresh()
                  setMode({ kind: 'browse' })
                }}
                onClose={() => {
                  setPending(null)
                  setMode({ kind: 'browse' })
                }}
              />
            ) : (
              <BlockList sections={sections} onSelect={select} />
            )}
          </>
        )}
      </section>
    </div>
  )
}

/** One line under the plan's header saying what clicks and drags do right now. */
function ModeBanner({ mode, editing }: { mode: Mode; editing?: PlanSection }) {
  const text =
    mode.kind === 'create'
      ? "Nouveau bloc : l'aperçu se déplace à la souris. Les blocs existants ne bougent pas."
      : mode.kind === 'edit' && editing
        ? `Modification de « ${editing.name} » : glissez-le pour le déplacer (puis Enregistrer). Cliquez un de ses sièges pour le désactiver ou le réactiver (immédiat).`
        : 'Cliquez un bloc, sur le plan ou dans la liste, pour le modifier.'
  return <p className={`rounded-xl px-3 py-2 text-sm ${mode.kind === 'browse' ? 'bg-surface-2 text-muted' : 'bg-brand-500/10 text-fg-soft'}`}>{text}</p>
}

function BlockList({ sections, onSelect }: { sections: PlanSection[]; onSelect: (section: PlanSection) => void }) {
  if (sections.length === 0) {
    return <p className="rounded-xl border border-dashed border-line p-4 text-sm text-muted">Aucun bloc : cette salle est en placement libre. Ajoutez un bloc pour numéroter les places.</p>
  }
  return (
    <ul className="divide-y divide-line rounded-xl border border-line text-sm">
      {sections.map((s) => (
        <li key={s.id}>
          <button type="button" onClick={() => onSelect(s)} className="flex w-full items-center justify-between gap-3 px-4 py-2.5 text-left transition hover:bg-surface-2">
            <span className="flex items-center gap-2">
              <span className="size-3 rounded-full" style={{ background: s.color }} />
              <span className="font-medium text-fg">{s.name}</span>
              <span className="text-muted">
                · rangées {s.rows[0]?.label}–{s.rows.at(-1)?.label} · {s.seatsPerRow} sièges/rangée · {s.rowCount * s.seatsPerRow} sièges
              </span>
            </span>
            <span className="text-xs font-medium text-brand-400">Modifier →</span>
          </button>
        </li>
      ))}
    </ul>
  )
}

type BlockChanges = { name: string; color: string; originX: number; originY: number }

const changesOf = (s: PlanSection): BlockChanges => ({ name: s.name, color: s.color, originX: s.originX, originY: s.originY })

/** Existing block: name, color and position can change; its seat grid cannot. */
function EditBlockPanel({
  section,
  sections,
  form,
  onChange: setForm,
  onSaved,
  onDeleted,
  onClose,
}: {
  section: PlanSection
  sections: PlanSection[]
  form: BlockChanges
  onChange: (form: BlockChanges) => void
  onSaved: () => void
  onDeleted: () => void
  onClose: () => void
}) {
  const [confirmDelete, setConfirmDelete] = useState(false)
  const moved = { ...section, originX: form.originX, originY: form.originY }
  const clash = sections.find((s) => s.id !== section.id && overlaps(s, moved))
  const dirty = form.name !== section.name || form.color !== section.color || form.originX !== section.originX || form.originY !== section.originY

  const save = useMutation({ mutationFn: () => patch(`/api/venue_sections/${section.id}`, form), onSuccess: onSaved })
  const remove = useMutation({ mutationFn: () => api(`/api/venue_sections/${section.id}`, { method: 'DELETE' }), onSuccess: onDeleted })
  const fieldError = (path: string) => (save.error instanceof ApiError ? save.error.fieldError(path) : undefined)

  return (
    <form
      onSubmit={(e) => {
        e.preventDefault()
        save.mutate()
      }}
      className="space-y-4 rounded-xl border border-line-strong p-4"
    >
      <div className="flex items-center justify-between gap-2">
        <h3 className="flex items-center gap-2 font-semibold text-fg">
          <span className="size-3 rounded-full" style={{ background: form.color }} />
          Modifier le bloc « {section.name} »
        </h3>
        <button type="button" className="text-sm text-muted hover:text-fg" onClick={onClose}>
          ✕ Fermer
        </button>
      </div>

      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Nom" error={fieldError('name')}>
          <input className="input" required maxLength={60} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
        </Field>
        <Field label="Couleur" error={fieldError('color')}>
          <ColorPicker label="Couleur du bloc" value={form.color} onChange={(color) => setForm({ ...form, color })} />
        </Field>
        <Field label="Colonne X (sièges)" error={fieldError('originX')}>
          <input className="input" type="number" min={0} max={500} value={form.originX} onChange={(e) => setForm({ ...form, originX: Number(e.target.value) || 0 })} />
        </Field>
        <Field label="Ligne Y (rangées)" error={fieldError('originY')}>
          <input className="input" type="number" min={0} max={500} value={form.originY} onChange={(e) => setForm({ ...form, originY: Number(e.target.value) || 0 })} />
        </Field>
      </div>
      <p className="text-xs text-muted">Astuce : glissez le bloc sur le plan, ses coordonnées se mettent à jour ici.</p>

      <div className="rounded-lg bg-surface-2 px-3 py-2 text-sm">
        <span className="text-muted">Structure : </span>
        <span className="text-fg-soft">
          rangées {section.rows[0]?.label}–{section.rows.at(-1)?.label} · {section.seatsPerRow} sièges/rangée · {section.rowCount * section.seatsPerRow} sièges
        </span>
        <p className="mt-1 text-xs text-muted">Fixée à la création (les billets pointent vers ces sièges). Pour la changer, supprimez le bloc et recréez-le.</p>
      </div>

      {clash && <p className="text-sm text-red-400">Cette position chevauche « {clash.name} ».</p>}
      {save.error && !fieldError('name') && !fieldError('color') && !fieldError('originX') && <ErrorBox error={save.error} />}

      <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-4">
        <div className="flex gap-2">
          <button className="btn-primary" disabled={!dirty || !!clash || save.isPending}>
            Enregistrer
          </button>
          <button
            type="button"
            className="btn-ghost"
            disabled={!dirty}
            onClick={() => setForm(changesOf(section))}
          >
            Annuler les changements
          </button>
        </div>
        {confirmDelete ? (
          <span className="flex items-center gap-3 text-sm">
            <span className="text-fg-soft">Supprimer ses {section.rowCount * section.seatsPerRow} sièges ?</span>
            <button type="button" className="font-medium text-red-400 hover:underline disabled:opacity-50" disabled={remove.isPending} onClick={() => remove.mutate()}>
              Oui, supprimer
            </button>
            <button type="button" className="text-muted hover:text-fg" onClick={() => setConfirmDelete(false)}>
              Non
            </button>
          </span>
        ) : (
          <button type="button" className="text-sm font-medium text-red-400 hover:underline" onClick={() => setConfirmDelete(true)}>
            Supprimer le bloc
          </button>
        )}
      </div>
      {remove.error && (
        <ErrorBox error={remove.error instanceof ApiError && remove.error.status === 403 ? new ApiError(403, 'Bloc utilisé par un événement : il ne peut plus être supprimé.') : remove.error} />
      )}
    </form>
  )
}

/** The draft drawn on the plan while creating a block. */
function previewOf(draft: SectionDraft): PlanSection | null {
  const rows = Math.min(Number(draft.rowCount) || 0, 60)
  const perRow = Math.min(Number(draft.seatsPerRow) || 0, 80)
  if (rows < 1 || perRow < 1 || !/^[A-Za-z]{1,2}$/.test(draft.firstRow)) return null
  return {
    id: 'preview',
    name: `${draft.name || 'Nouveau bloc'} (nouveau)`,
    color: draft.color,
    position: 999,
    originX: draft.originX,
    originY: draft.originY,
    firstRow: draft.firstRow,
    rowCount: rows,
    seatsPerRow: perRow,
    rows: rowLabels(draft.firstRow, rows).map<PlanRow>((label, index) => ({
      label,
      index,
      seats: Array.from({ length: perRow }, (_, n) => ({ id: `preview-${index}-${n}`, number: n + 1, active: true })),
    })),
  }
}

function CreateBlockPanel({
  venue,
  sections,
  draft,
  onChange,
  onCancel,
  onCreated,
}: {
  venue: AdminVenue
  sections: PlanSection[]
  draft: SectionDraft
  onChange: (draft: SectionDraft) => void
  onCancel: () => void
  onCreated: (id: string) => void
}) {
  const preview = previewOf(draft)
  const clash = preview ? sections.find((s) => overlaps(s, preview)) : undefined
  const spots = freeSpots(sections)
  const seats = preview ? preview.rowCount * preview.seatsPerRow : 0
  const set = (key: 'name' | 'firstRow' | 'rowCount' | 'seatsPerRow') => (e: { target: { value: string } }) => onChange({ ...draft, [key]: e.target.value })

  const create = useMutation({
    mutationFn: () =>
      api<{ id: string }>('/api/venue_sections', {
        method: 'POST',
        json: {
          venue: `/api/venues/${venue.id}`,
          name: draft.name,
          color: draft.color,
          firstRow: draft.firstRow.toUpperCase(),
          rowCount: Number(draft.rowCount),
          seatsPerRow: Number(draft.seatsPerRow),
          originX: draft.originX,
          originY: draft.originY,
          position: sections.length,
        },
      }),
    onSuccess: (section) => onCreated(section.id),
  })
  const fieldError = (path: string) => (create.error instanceof ApiError ? create.error.fieldError(path) : undefined)
  const shownFields = ['name', 'color', 'firstRow', 'rowCount', 'seatsPerRow', 'originX', 'originY']

  return (
    <form
      onSubmit={(e) => {
        e.preventDefault()
        create.mutate()
      }}
      className="space-y-4 rounded-xl border border-brand-500/50 p-4"
    >
      <div className="flex items-center justify-between gap-2">
        <h3 className="font-semibold text-fg">Nouveau bloc</h3>
        <button type="button" className="text-sm text-muted hover:text-fg" onClick={onCancel}>
          ✕ Annuler
        </button>
      </div>

      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Nom" error={fieldError('name')}>
          <input className="input" required maxLength={60} value={draft.name} onChange={set('name')} />
        </Field>
        <Field label="Couleur" error={fieldError('color')}>
          <ColorPicker label="Couleur du bloc" value={draft.color} onChange={(color) => onChange({ ...draft, color })} />
        </Field>
      </div>

      <fieldset className="space-y-2">
        <legend className="label">Structure (définitive après création)</legend>
        <div className="grid grid-cols-3 gap-3">
          <Field label="Première rangée" error={fieldError('firstRow')}>
            <input className="input uppercase" required maxLength={2} value={draft.firstRow} onChange={set('firstRow')} />
          </Field>
          <Field label="Rangées" error={fieldError('rowCount')}>
            <input className="input" type="number" min={1} max={60} required value={draft.rowCount} onChange={set('rowCount')} />
          </Field>
          <Field label="Sièges par rangée" error={fieldError('seatsPerRow')}>
            <input className="input" type="number" min={1} max={80} required value={draft.seatsPerRow} onChange={set('seatsPerRow')} />
          </Field>
        </div>
      </fieldset>

      <fieldset className="space-y-2">
        <legend className="label">Emplacement</legend>
        <div className="flex flex-wrap items-center gap-2">
          <button type="button" className="btn-ghost px-3 py-1.5 text-sm" onClick={() => onChange({ ...draft, ...spots.right })}>
            À droite du plan
          </button>
          <button type="button" className="btn-ghost px-3 py-1.5 text-sm" onClick={() => onChange({ ...draft, ...spots.below })}>
            Sous le plan
          </button>
          <span className="text-sm text-muted">
            ou glissez l'aperçu sur le plan · colonne {draft.originX}, ligne {draft.originY}
          </span>
        </div>
        {clash && <p className="text-sm text-red-400">L'aperçu chevauche « {clash.name} » : déplacez-le.</p>}
      </fieldset>

      {create.error && !(create.error instanceof ApiError && create.error.violations.some((v) => shownFields.includes(v.propertyPath))) && <ErrorBox error={create.error} />}
      {fieldError('originX') && <p className="text-sm text-red-400">{fieldError('originX')}</p>}

      <div className="flex gap-2 border-t border-line pt-4">
        <button className="btn-primary" disabled={!preview || !!clash || create.isPending}>
          Créer le bloc ({seats} sièges)
        </button>
        <button type="button" className="btn-ghost" onClick={onCancel}>
          Annuler
        </button>
      </div>
    </form>
  )
}
