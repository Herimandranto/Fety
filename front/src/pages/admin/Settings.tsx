import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ApiError, patch } from '../../lib/api'
import { money } from '../../lib/format'
import { useSettings, type PlatformSettings } from '../../lib/settings'
import { ErrorBox, Spinner } from '../../components/ui'

/** Example price shown for each currency (a 45 000 ticket, in its own unit). */
const SAMPLE = 4500000

/**
 * Admin: platform settings. The currency is the one new events sell in;
 * changing it moves the events that have no order yet.
 */
export default function Settings() {
  const queryClient = useQueryClient()
  const settings = useSettings()
  const [picked, setPicked] = useState<string | null>(null)

  const save = useMutation({
    mutationFn: (currency: string) => patch<PlatformSettings>('/api/settings', { currency }),
    onSuccess: (fresh) => {
      queryClient.setQueryData(['settings'], fresh)
      // Event prices may have changed currency everywhere: refetch what is on screen.
      queryClient.invalidateQueries({ predicate: (q) => q.queryKey[0] !== 'settings' })
      setPicked(null)
    },
  })

  if (settings.isPending) return <Spinner />
  if (settings.error) return <ErrorBox error={settings.error} />

  const current = settings.data.currency
  const choice = picked ?? current
  const target = settings.data.currencies.find((c) => c.code === choice)
  const result = save.data

  return (
    <div className="max-w-3xl space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-fg">Réglages</h1>
        <p className="mt-1 text-sm text-muted">Paramètres de la plateforme, communs à tous les organisateurs.</p>
      </div>

      <section className="card space-y-5 p-5">
        <div>
          <h2 className="font-semibold text-fg">Devise</h2>
          <p className="text-sm text-muted">Les nouveaux événements sont vendus dans cette devise. Les organisateurs ne peuvent pas la changer.</p>
        </div>

        <div className="grid gap-3 sm:grid-cols-3" role="radiogroup" aria-label="Devise">
          {settings.data.currencies.map((c) => (
            <button
              key={c.code}
              type="button"
              role="radio"
              aria-checked={choice === c.code}
              onClick={() => setPicked(c.code)}
              className={`rounded-xl border p-4 text-left transition ${choice === c.code ? 'border-brand-500 bg-brand-500/10' : 'border-line-strong hover:border-fg-soft'}`}
            >
              <span className="flex items-center justify-between">
                <span className="text-2xl font-bold text-fg">{c.symbol}</span>
                {current === c.code && <span className="text-xs font-medium text-brand-400">Actuelle</span>}
              </span>
              <span className="mt-2 block font-medium text-fg">{c.label}</span>
              <span className="text-xs text-muted">
                {c.code} · ex. {money(SAMPLE, c.code)}
              </span>
            </button>
          ))}
        </div>

        {choice !== current && target && (
          <div className="space-y-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200">
            <p>
              Passer en <strong>{target.label}</strong> : les événements <strong>sans aucune commande</strong> basculent en {target.symbol} avec le même montant
              (35 devient 35 {target.symbol}) — pensez à ajuster leurs tarifs. Les événements qui ont déjà des commandes gardent leur devise.
            </p>
            <div className="flex gap-2">
              <button className="btn-primary" disabled={save.isPending} onClick={() => save.mutate(choice)}>
                {save.isPending ? 'Enregistrement…' : `Passer en ${target.symbol}`}
              </button>
              <button className="btn-ghost" onClick={() => setPicked(null)}>
                Annuler
              </button>
            </div>
          </div>
        )}

        {result && result.currency === current && choice === current && (
          <p className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-sm text-emerald-300" role="status">
            Devise enregistrée. {result.switchedEvents ?? 0} événement(s) basculé(s)
            {result.keptEvents ? `, ${result.keptEvents} conservé(s) dans leur devise (commandes existantes)` : ''}.
          </p>
        )}
        {save.error && <ErrorBox error={save.error instanceof ApiError && save.error.violations.length ? new ApiError(422, save.error.violations[0]!.message) : save.error} />}
      </section>
    </div>
  )
}
