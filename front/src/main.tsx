import { StrictMode, lazy, Suspense, type ReactNode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter, Link, Navigate, Route, Routes, useLocation } from 'react-router'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ApiError } from './lib/api'
import { AuthProvider, useAuth } from './lib/auth'
import { Layout } from './components/Layout'
import { Spinner } from './components/ui'
import { Catalog } from './pages/Catalog'
import { EventPage } from './pages/EventPage'
import { Login, Register } from './pages/AuthPages'
import { OrderPage } from './pages/OrderPage'
import { FakeCheckout } from './pages/FakeCheckout'
import { MyTickets } from './pages/MyTickets'
import './index.css'

// The back-office (charts) is a separate chunk: customers never download it.
const Organizer = lazy(() => import('./pages/organizer/Organizer'))
const AdminVenues = lazy(() => import('./pages/admin/Venues'))
const AdminSettings = lazy(() => import('./pages/admin/Settings'))

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      retry: (count, error) => !(error instanceof ApiError && error.status < 500) && count < 2,
    },
  },
})

function RequireAuth({ organizer = false, admin = false, children }: { organizer?: boolean; admin?: boolean; children: ReactNode }) {
  const { user, ready, isOrganizer, isAdmin } = useAuth()
  const location = useLocation()

  if (!ready) return <Spinner />
  if (!user) return <Navigate to="/login" replace state={{ from: location.pathname + location.search }} />
  if ((organizer && !isOrganizer) || (admin && !isAdmin)) return <Navigate to="/" replace />
  return children
}

function NotFound() {
  return (
    <div className="py-16 text-center">
      <p className="text-5xl font-bold text-muted">404</p>
      <p className="mt-2 text-fg-soft">Page introuvable.</p>
      <Link to="/" className="btn-ghost mt-4">
        Retour au catalogue
      </Link>
    </div>
  )
}

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <QueryClientProvider client={queryClient}>
      <AuthProvider>
        <BrowserRouter>
          <Routes>
            <Route element={<Layout />}>
              <Route index element={<Catalog />} />
              <Route path="e/:slug" element={<EventPage />} />
              <Route path="login" element={<Login />} />
              <Route path="register" element={<Register />} />
              <Route path="orders/:id" element={<RequireAuth><OrderPage /></RequireAuth>} />
              <Route path="fake-checkout/:session" element={<RequireAuth><FakeCheckout /></RequireAuth>} />
              <Route path="me/tickets" element={<RequireAuth><MyTickets /></RequireAuth>} />
              <Route
                path="organizer/*"
                element={
                  <RequireAuth organizer>
                    <Suspense fallback={<Spinner />}>
                      <Organizer />
                    </Suspense>
                  </RequireAuth>
                }
              />
              <Route
                path="admin/venues"
                element={
                  <RequireAuth admin>
                    <Suspense fallback={<Spinner />}>
                      <AdminVenues />
                    </Suspense>
                  </RequireAuth>
                }
              />
              <Route
                path="admin/settings"
                element={
                  <RequireAuth admin>
                    <Suspense fallback={<Spinner />}>
                      <AdminSettings />
                    </Suspense>
                  </RequireAuth>
                }
              />
              <Route path="*" element={<NotFound />} />
            </Route>
          </Routes>
        </BrowserRouter>
      </AuthProvider>
    </QueryClientProvider>
  </StrictMode>,
)
