/** Amounts are stored in hundredths of the unit: money(4500000, 'MGA') → "45 000 Ar", money(1250, 'EUR') → "12,50 €". */
export function money(cents: number, currency = 'EUR'): string {
  return new Intl.NumberFormat('fr-FR', { style: 'currency', currency, currencyDisplay: 'narrowSymbol' }).format(cents / 100)
}

/** "€", "Ar", "$". */
export function currencySymbol(currency: string): string {
  return new Intl.NumberFormat('fr-FR', { style: 'currency', currency, currencyDisplay: 'narrowSymbol' }).formatToParts(0).find((p) => p.type === 'currency')?.value ?? currency
}

/** Dates are shown in the EVENT's time zone: a concert in Paris starts at 21:00 for everyone. */
export function eventDate(iso: string, timeZone: string): string {
  return new Intl.DateTimeFormat('fr-FR', {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZone,
  }).format(new Date(iso))
}

export function shortDate(iso: string, timeZone?: string): string {
  return new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short', timeZone }).format(new Date(iso))
}

/** "sam. 14 déc. · 20:00", in the event's time zone (cards, hero). */
export function dayAndTime(iso: string, timeZone: string): string {
  const date = new Date(iso)
  const day = new Intl.DateTimeFormat('fr-FR', { weekday: 'short', day: 'numeric', month: 'short', timeZone }).format(date)
  const time = new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit', timeZone }).format(date)
  return `${day} · ${time}`
}

/** Card price label: "Gratuit", "dès 22,00 €" or "—" when no ticket type yet. */
export function fromPrice(cents: number | null, currency: string): string {
  if (cents === null) return '—'
  return cents === 0 ? 'Gratuit' : `dès ${money(cents, currency)}`
}

export function dateTime(iso: string): string {
  return new Intl.DateTimeFormat('fr-FR', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso))
}

export function percent(rate: number): string {
  return new Intl.NumberFormat('fr-FR', { style: 'percent', maximumFractionDigits: 1 }).format(rate)
}
