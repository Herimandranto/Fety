import { Link, NavLink, Outlet, useNavigate } from 'react-router'
import { useAuth } from '../lib/auth'

const navClass = ({ isActive }: { isActive: boolean }) =>
  `rounded-full px-3.5 py-2 text-sm font-medium transition ${isActive ? 'bg-white/10 text-white' : 'text-muted hover:text-white'}`

export function Logo() {
  return (
    <Link to="/" className="mr-4 flex items-center gap-2 font-display text-xl font-bold tracking-tight text-white">
      fety<span className="-ml-1.5 text-brand-500">.</span>
    </Link>
  )
}

export function Layout() {
  const { user, isOrganizer, isAdmin, logout } = useAuth()
  const navigate = useNavigate()

  return (
    // overflow-x-clip: full-bleed sections use 100vw, which includes the scrollbar width.
    <div className="flex min-h-dvh flex-col overflow-x-clip">
      <header className="sticky top-0 z-30 border-b border-white/5 bg-canvas/75 backdrop-blur-xl">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-2 px-4 py-3">
          <Logo />
          <nav className="flex flex-1 flex-wrap gap-1">
            <NavLink to="/" end className={navClass}>
              Explorer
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
            {isAdmin && (
              <>
                <NavLink to="/admin/venues" className={navClass}>
                  Salles
                </NavLink>
                <NavLink to="/admin/settings" className={navClass}>
                  Réglages
                </NavLink>
              </>
            )}
          </nav>
          {user ? (
            <div className="flex items-center gap-2 text-sm">
              <span className="hidden items-center gap-2 text-fg-soft sm:flex">
                <span className="grid size-8 place-items-center rounded-full bg-surface-3 text-xs font-bold text-white">
                  {user.firstName.charAt(0).toUpperCase()}
                </span>
                {user.firstName}
              </span>
              <button className="rounded-full px-3 py-2 font-medium text-muted hover:text-white" onClick={() => logout().then(() => navigate('/'))}>
                Déconnexion
              </button>
            </div>
          ) : (
            <div className="flex items-center gap-2">
              <Link to="/login" className="rounded-full px-3.5 py-2 text-sm font-medium text-fg-soft hover:text-white">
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
      <footer className="mt-16 border-t border-line">
        <div className="mx-auto flex max-w-6xl flex-col gap-3 px-4 py-8 text-xs text-muted sm:flex-row sm:items-center sm:justify-between">
          <p>
            <span className="font-display text-sm font-bold text-fg">fety.</span> — billetterie de démonstration, paiements fictifs.
          </p>
          <p>Symfony 8 · API Platform 5 · React · Photos Unsplash</p>
        </div>
      </footer>
    </div>
  )
}
