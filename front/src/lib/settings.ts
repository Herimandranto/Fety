import { useQuery } from '@tanstack/react-query'
import { api } from './api'

export type CurrencyOption = { code: string; label: string; symbol: string }
export type PlatformSettings = { currency: string; currencies: CurrencyOption[]; switchedEvents?: number | null; keptEvents?: number | null }

/** Platform settings (currency of new events), chosen by the admins. */
export function useSettings() {
  return useQuery({ queryKey: ['settings'], queryFn: () => api<PlatformSettings>('/api/settings'), staleTime: 5 * 60_000 })
}
