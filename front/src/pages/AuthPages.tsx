import { useState, type FormEvent } from 'react'
import { Link, useLocation, useNavigate } from 'react-router'
import { ApiError } from '../lib/api'
import { useAuth, type Registration } from '../lib/auth'
import { ErrorBox, Field } from '../components/ui'

const DEMO_ACCOUNTS = [
  { email: 'client@fety.test', label: 'Client' },
  { email: 'orga@fety.test', label: 'Organisateur' },
]

function useRedirectAfterAuth() {
  const navigate = useNavigate()
  const from = (useLocation().state as { from?: string } | null)?.from
  return (organizer: boolean) => navigate(from ?? (organizer ? '/organizer' : '/'), { replace: true })
}

export function Login() {
  const { login } = useAuth()
  const redirect = useRedirectAfterAuth()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState<unknown>(null)
  const [busy, setBusy] = useState(false)

  async function submit(e: FormEvent, credentials = { email, password }) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      const user = await login(credentials.email, credentials.password)
      redirect(user.roles.includes('ROLE_ORGANIZER') || user.roles.includes('ROLE_ADMIN'))
    } catch (err) {
      setError(err instanceof ApiError && err.status === 401 ? new ApiError(401, 'E-mail ou mot de passe incorrect.') : err)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="mx-auto max-w-sm space-y-6">
      <h1 className="text-2xl font-bold text-ink">Connexion</h1>
      <form onSubmit={submit} className="card space-y-4 p-6">
        <Field label="E-mail">
          <input className="input" type="email" autoComplete="email" required value={email} onChange={(e) => setEmail(e.target.value)} />
        </Field>
        <Field label="Mot de passe">
          <input className="input" type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} />
        </Field>
        {error ? <ErrorBox error={error} /> : null}
        <button className="btn-primary w-full" disabled={busy}>
          {busy ? 'Connexion…' : 'Se connecter'}
        </button>
      </form>

      <div className="card space-y-3 p-4 text-sm">
        <p className="font-medium text-slate-700">Comptes de démo (mot de passe demo1234)</p>
        <div className="flex flex-wrap gap-2">
          {DEMO_ACCOUNTS.map((a) => (
            <button key={a.email} className="btn-ghost" disabled={busy} onClick={(e) => submit(e, { email: a.email, password: 'demo1234' })}>
              {a.label}
            </button>
          ))}
        </div>
      </div>

      <p className="text-center text-sm text-slate-600">
        Pas de compte ?{' '}
        <Link to="/register" className="font-medium text-brand-700 hover:underline">
          Inscription
        </Link>
      </p>
    </div>
  )
}

export function Register() {
  const { register } = useAuth()
  const redirect = useRedirectAfterAuth()
  const [form, setForm] = useState<Registration>({ email: '', password: '', firstName: '', lastName: '', accountType: 'customer', organizationName: '' })
  const [error, setError] = useState<unknown>(null)
  const [busy, setBusy] = useState(false)

  const set = (key: keyof Registration) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }))
  const fieldError = (path: string) => (error instanceof ApiError ? error.fieldError(path) : undefined)

  async function submit(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      const { organizationName, ...rest } = form
      await register(form.accountType === 'organizer' ? form : rest)
      redirect(form.accountType === 'organizer')
    } catch (err) {
      setError(err)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="mx-auto max-w-md space-y-6">
      <h1 className="text-2xl font-bold text-ink">Créer un compte</h1>
      <form onSubmit={submit} className="card space-y-4 p-6">
        <div className="grid grid-cols-2 gap-2 rounded-lg bg-slate-100 p-1">
          {(['customer', 'organizer'] as const).map((type) => (
            <button
              key={type}
              type="button"
              onClick={() => setForm((f) => ({ ...f, accountType: type }))}
              className={`rounded-md py-2 text-sm font-medium ${form.accountType === type ? 'bg-white text-ink shadow' : 'text-slate-500'}`}
            >
              {type === 'customer' ? 'Je réserve' : "J'organise"}
            </button>
          ))}
        </div>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Prénom" error={fieldError('firstName')}>
            <input className="input" required value={form.firstName} onChange={set('firstName')} />
          </Field>
          <Field label="Nom" error={fieldError('lastName')}>
            <input className="input" required value={form.lastName} onChange={set('lastName')} />
          </Field>
        </div>
        {form.accountType === 'organizer' && (
          <Field label="Organisation" error={fieldError('organizationName')}>
            <input className="input" required value={form.organizationName} onChange={set('organizationName')} />
          </Field>
        )}
        <Field label="E-mail" error={fieldError('email')}>
          <input className="input" type="email" autoComplete="email" required value={form.email} onChange={set('email')} />
        </Field>
        <Field label="Mot de passe" error={fieldError('password')}>
          <input className="input" type="password" autoComplete="new-password" required minLength={8} value={form.password} onChange={set('password')} />
        </Field>
        {error instanceof ApiError && error.violations.length === 0 ? <ErrorBox error={error} /> : null}
        <button className="btn-primary w-full" disabled={busy}>
          {busy ? 'Création…' : 'Créer mon compte'}
        </button>
      </form>
    </div>
  )
}
