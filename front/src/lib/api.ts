/**
 * Tiny API client.
 *
 * - The access token (JWT, 15 min) lives in memory only: never in localStorage,
 *   where any injected script could read it.
 * - The refresh token is an httpOnly cookie scoped to /api/auth: JavaScript
 *   never sees it. On a 401 we call /api/auth/refresh once and replay the request.
 * - Several requests failing at the same time share ONE refresh (single flight):
 *   refresh tokens are single-use, a second refresh would be seen as a replay.
 */

export type Violation = { propertyPath: string; message: string }

export class ApiError extends Error {
  readonly status: number
  readonly violations: Violation[]

  constructor(status: number, message: string, violations: Violation[] = []) {
    super(message)
    this.status = status
    this.violations = violations
  }

  /** First violation message for a field, e.g. fieldError('email'). */
  fieldError(path: string): string | undefined {
    return this.violations.find((v) => v.propertyPath === path)?.message
  }
}

export type Collection<T> = { member: T[]; totalItems: number }

type RefreshResult = { token: string } & Record<string, unknown>

let accessToken: string | null = null
let refreshing: Promise<RefreshResult | null> | null = null
let onSessionLost: () => void = () => {}

export function setAccessToken(token: string | null): void {
  accessToken = token
}

/** Called by the auth provider: the refresh failed, the user is logged out. */
export function onSessionExpired(callback: () => void): void {
  onSessionLost = callback
}

export function refreshSession(): Promise<RefreshResult | null> {
  refreshing ??= fetch('/api/auth/refresh', { method: 'POST', headers: { Accept: 'application/json' } })
    .then(async (response) => {
      if (!response.ok) return null
      const data = (await response.json()) as RefreshResult
      accessToken = data.token
      return data
    })
    .catch(() => null)
    .finally(() => {
      refreshing = null
    })

  return refreshing
}

type Options = Omit<RequestInit, 'body'> & { json?: unknown; retry?: boolean }

export async function api<T>(path: string, { json, retry = true, headers, ...init }: Options = {}): Promise<T> {
  const response = await fetch(path, {
    ...init,
    headers: {
      Accept: 'application/ld+json',
      ...(json !== undefined && { 'Content-Type': 'application/ld+json' }),
      ...(accessToken && { Authorization: `Bearer ${accessToken}` }),
      ...headers,
    },
    body: json !== undefined ? JSON.stringify(json) : undefined,
  })

  if (response.status === 401 && retry && accessToken && !path.startsWith('/api/auth/')) {
    if (await refreshSession()) return api<T>(path, { json, retry: false, headers, ...init })
    accessToken = null
    onSessionLost()
  }

  if (!response.ok) throw await toError(response)
  if (response.status === 204) return undefined as T

  return (await response.json()) as T
}

/** PATCH with JSON Merge Patch, the format API Platform expects for partial updates. */
export function patch<T>(path: string, json: unknown): Promise<T> {
  return api<T>(path, { method: 'PATCH', json, headers: { 'Content-Type': 'application/merge-patch+json' } })
}

/** Plain JSON endpoints (seat plans): same auth and errors, no JSON-LD. */
export function apiJson<T>(path: string, options: Options = {}): Promise<T> {
  return api<T>(path, { ...options, headers: { Accept: 'application/json', ...(options.json !== undefined && { 'Content-Type': 'application/json' }), ...options.headers } })
}

/** Downloads a protected file (PDF tickets): the JWT must be sent, so no plain <a href>. */
export async function download(path: string, filename: string): Promise<void> {
  const response = await fetch(path, { headers: accessToken ? { Authorization: `Bearer ${accessToken}` } : {} })
  if (!response.ok) throw await toError(response)

  const url = URL.createObjectURL(await response.blob())
  const link = Object.assign(document.createElement('a'), { href: url, download: filename })
  link.click()
  URL.revokeObjectURL(url)
}

async function toError(response: Response): Promise<ApiError> {
  try {
    const body = (await response.json()) as {
      detail?: string
      description?: string
      message?: string
      violations?: Violation[]
    }
    const message = body.detail ?? body.description ?? body.message ?? response.statusText
    return new ApiError(response.status, message, body.violations ?? [])
  } catch {
    return new ApiError(response.status, response.statusText || 'Erreur réseau')
  }
}
