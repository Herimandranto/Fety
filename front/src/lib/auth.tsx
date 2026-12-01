import { createContext, use, useEffect, useState, type ReactNode } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { api, onSessionExpired, refreshSession, setAccessToken } from './api'
import type { User } from './types'

type Session = { token: string; user: User }

export type Registration = {
  email: string
  password: string
  firstName: string
  lastName: string
  accountType: 'customer' | 'organizer'
  organizationName?: string
}

type Auth = {
  user: User | null
  /** false until the initial silent refresh is done (avoids a login flash). */
  ready: boolean
  isOrganizer: boolean
  isAdmin: boolean
  login: (email: string, password: string) => Promise<User>
  register: (data: Registration) => Promise<User>
  logout: () => Promise<void>
}

const AuthContext = createContext<Auth | null>(null)

// Module-level: the restore runs ONCE per page load, even when React (StrictMode
// in dev) mounts the provider twice. Refresh tokens are single-use.
let restore: ReturnType<typeof refreshSession> | null = null

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null)
  const [ready, setReady] = useState(false)
  const queryClient = useQueryClient()

  function start(session: Session): User {
    setAccessToken(session.token)
    setUser(session.user)
    return session.user
  }

  function clear(): void {
    setAccessToken(null)
    setUser(null)
    queryClient.removeQueries({ predicate: (q) => q.queryKey[0] === 'me' || q.queryKey[0] === 'organizer' })
  }

  useEffect(() => {
    onSessionExpired(clear)
    // Page (re)load: the httpOnly cookie may still hold a valid refresh token.
    restore ??= refreshSession()
    restore
      .then((session) => session && start(session as Session))
      .finally(() => setReady(true))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  async function login(email: string, password: string): Promise<User> {
    return start(await api<Session>('/api/auth/login', { method: 'POST', json: { email, password }, retry: false }))
  }

  async function register(data: Registration): Promise<User> {
    await api('/api/auth/register', { method: 'POST', json: data })
    return login(data.email, data.password)
  }

  async function logout(): Promise<void> {
    try {
      await api('/api/auth/logout', { method: 'POST', retry: false })
    } finally {
      clear()
    }
  }

  const isOrganizer = !!user?.roles.some((r) => r === 'ROLE_ORGANIZER' || r === 'ROLE_ADMIN')
  const isAdmin = !!user?.roles.includes('ROLE_ADMIN')

  return <AuthContext value={{ user, ready, isOrganizer, isAdmin, login, register, logout }}>{children}</AuthContext>
}

export function useAuth(): Auth {
  const auth = use(AuthContext)
  if (!auth) throw new Error('useAuth() outside <AuthProvider>')
  return auth
}
