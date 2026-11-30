import { Link, NavLink, Outlet, useNavigate } from 'react-router'
import { useAuth } from '../lib/auth'

const navClass = ({ isActive }: { isActive: boolean }) =>
  `rounded-lg px-3 py-2 text-sm font-medium transition ${isActive ? 'bg-white/15 text-white' : 'text-slate-300 hover:text-white'}`

export function Layout() {
  const { user, isOrganizer, logout } = useAuth()
  const navigate = useNavigate()

  return (
    <div className="flex min-h-dvh flex-col">
      <header className="sticky top-0 z-20 bg-ink">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-2 px-4 py-3">
          <Link to="/" className="mr-4 flex items-center gap-2 text-lg font-bold text-white">
            <span aria-hidden>🎟️</span> Fety
          </Link>
          <nav className="flex flex-1 flex-wrap gap-1">
            <NavLink to="/" end className={navClass}>
              Événements
            </NavLink>
            {user && (
              <NavLink to="/me/tickets" className={navClass}>
                Mes billets
              </NavLink>
            )}
            {isOrganizer && (
              <NavLink to="/organizer" className={navClass}>
                Espace organisateur
              </NavLink>
            )}
          </nav>
          {user ? (
            <div className="flex items-center gap-3 text-sm text-slate-300">
              <span className="hidden sm:inline">{user.firstName}</span>
              <button
                className="rounded-lg px-3 py-2 font-medium text-slate-300 hover:text-white"
                onClick={() => logout().then(() => navigate('/'))}
              >
                Déconnexion
              </button>
            </div>
          ) : (
            <div className="flex gap-2">
              <Link to="/login" className="rounded-lg px-3 py-2 text-sm font-medium text-slate-300 hover:text-white">
                Connexion
              </Link>
              <Link to="/register" className="btn-primary">
                Créer un compte
              </Link>
            </div>
          )}
        </div>
      </header>
      <main className="mx-auto w-full max-w-6xl flex-1 px-4 py-8">
        <Outlet />
      </main>
      <footer className="border-t border-slate-200 py-6 text-center text-xs text-slate-500">
        Fety — projet de démonstration · Symfony 8 / API Platform 5 · React · paiements fictifs
      </footer>
    </div>
  )
}
