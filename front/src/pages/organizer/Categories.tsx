import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, ApiError, patch, type Collection } from '../../lib/api'
import type { TicketCategory } from '../../lib/types'
import { Badge, ErrorBox, Field, Spinner } from '../../components/ui'

/** Suggested colors: distinct on the dark theme and on the white PDF. */
export const PALETTE = ['#a855f7', '#f59e0b', '#eab308', '#94a3b8', '#c2410c', '#22c55e', '#3b82f6', '#ef4444', '#14b8a6', '#ec4899']

const EMPTY: Draft = { name: '', color: '#a855f7', description: '' }
type Draft = { name: string; color: string; description: string }

export function useCategories() {
  return useQuery({
    queryKey: ['organizer', 'categories'],
    queryFn: () => api<Collection<TicketCategory>>('/api/ticket_categories?itemsPerPage=100'),
  })
}

/**
 * The organizer's reusable ticket categories (VIP, Or, Fan zone…): name and
 * color. Each event then prices them through its ticket types.
 */
export function Categories() {
  const queryClient = useQueryClient()
  const { data, isPending, error } = useCategories()
  const [editing, setEditing] = useState<TicketCategory | null>(null)
  const [draft, setDraft] = useState<Draft>(EMPTY)

  const refresh = () => queryClient.invalidateQueries({ queryKey: ['organizer', 'categories'] })

  const save = useMutation({
    mutationFn: (values: Draft) =>
      editing ? patch(`/api/ticket_categories/${editing.id}`, values) : api('/api/ticket_categories', { method: 'POST', json: values }),
    onSuccess: () => {
      setEditing(null)
      setDraft(EMPTY)
      refresh()
    },
  })

  const archive = useMutation({
    mutationFn: (category: TicketCategory) => patch(`/api/ticket_categories/${category.id}`, { archived: !category.archived }),
    onSuccess: refresh,
  })

  const remove = useMutation({
    mutationFn: (category: TicketCategory) => api(`/api/ticket_categories/${category.id}`, { method: 'DELETE' }),
    onSuccess: refresh,
  })

  function edit(category: TicketCategory) {
    setEditing(category)
    setDraft({ name: category.name, color: category.color, description: category.description ?? '' })
  }

  function submit(e: FormEvent) {
    e.preventDefault()
    save.mutate(draft)
  }

  const fieldError = (path: string) => (save.error instanceof ApiError ? save.error.fieldError(path) : undefined)
  const removeError =
    remove.error instanceof ApiError && remove.error.status === 403 ? 'Catégorie utilisée par un événement : archivez-la plutôt.' : null

  return (
    <div className="grid gap-8 lg:grid-cols-[1fr_360px]">
      <section className="space-y-4">
        <div>
          <h1 className="text-2xl font-bold text-fg">Catégories de billets</h1>
          <p className="mt-1 text-sm text-muted">Réutilisables sur tous vos événements, chacun avec ses propres tarifs.</p>
        </div>
        {removeError && <ErrorBox error={new ApiError(403, removeError)} />}
        {isPending ? (
          <Spinner />
        ) : error ? (
          <ErrorBox error={error} />
        ) : data.member.length === 0 ? (
          <p className="card p-6 text-sm text-muted">Aucune catégorie : créez par exemple VIP, Or, Argent, Fan zone…</p>
        ) : (
          <ul className="grid gap-3 sm:grid-cols-2">
            {data.member.map((category) => (
              <li key={category.id} className={`card flex items-start gap-3 p-4 ${category.archived ? 'opacity-50' : ''}`}>
                <span className="mt-1 size-4 shrink-0 rounded-full" style={{ background: category.color }} />
                <div className="min-w-0 flex-1">
                  <p className="flex items-center gap-2 font-semibold text-fg">
                    {category.name}
                    {category.archived && <Badge>Archivée</Badge>}
                  </p>
                  {category.description && <p className="mt-0.5 text-sm text-muted">{category.description}</p>}
                  <div className="mt-3 flex flex-wrap gap-3 text-xs font-medium">
                    <button className="text-brand-400 hover:underline" onClick={() => edit(category)}>
                      Modifier
                    </button>
                    <button className="text-fg-soft hover:underline" onClick={() => archive.mutate(category)}>
                      {category.archived ? 'Désarchiver' : 'Archiver'}
                    </button>
                    <button className="text-red-400 hover:underline" onClick={() => remove.mutate(category)}>
                      Supprimer
                    </button>
                  </div>
                </div>
              </li>
            ))}
          </ul>
        )}
      </section>

      <form onSubmit={submit} className="card h-fit space-y-4 p-5 lg:sticky lg:top-24">
        <h2 className="font-semibold text-fg">{editing ? `Modifier « ${editing.name} »` : 'Nouvelle catégorie'}</h2>
        <Field label="Nom" error={fieldError('name')}>
          <input className="input" required maxLength={40} placeholder="VIP, Or, Fan zone…" value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} />
        </Field>
        <Field label="Couleur" error={fieldError('color')}>
          <div className="flex flex-wrap items-center gap-2">
            {PALETTE.map((color) => (
              <button
                key={color}
                type="button"
                aria-label={color}
                onClick={() => setDraft({ ...draft, color })}
                className={`size-7 rounded-full ring-offset-2 ring-offset-surface ${draft.color === color ? 'ring-2 ring-white' : ''}`}
                style={{ background: color }}
              />
            ))}
            <input type="color" className="size-8 cursor-pointer rounded-md border border-line-strong bg-transparent" value={draft.color} onChange={(e) => setDraft({ ...draft, color: e.target.value })} />
          </div>
        </Field>
        <Field label="Description (facultatif)" error={fieldError('description')}>
          <input className="input" maxLength={300} placeholder="Accès loge, bar privé…" value={draft.description} onChange={(e) => setDraft({ ...draft, description: e.target.value })} />
        </Field>
        {save.error && !(save.error instanceof ApiError && save.error.violations.length) && <ErrorBox error={save.error} />}
        <div className="flex gap-2">
          <button className="btn-primary flex-1" disabled={save.isPending}>
            {editing ? 'Enregistrer' : 'Créer'}
          </button>
          {editing && (
            <button
              type="button"
              className="btn-ghost"
              onClick={() => {
                setEditing(null)
                setDraft(EMPTY)
              }}
            >
              Annuler
            </button>
          )}
        </div>
      </form>
    </div>
  )
}
