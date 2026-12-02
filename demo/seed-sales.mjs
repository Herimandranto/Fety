// Demo-only sales history (run right after `make fixtures`): real orders through the API,
// paid with the fake provider, then paid_at spread over the last weeks so the charts have a shape.
import { execFileSync } from 'node:child_process'

const API = process.env.DEMO_API ?? 'http://localhost:5173'
const PLAN = {
  'festival-des-lumieres-electro': { orders: 34, seats: [1, 4], general: [0, 3] },
  'nuit-salegy-afro-house': { orders: 22, seats: [0, 0], general: [1, 4] },
  'stand-up-rire-en-pentes': { orders: 16, seats: [1, 3], general: [0, 0] },
}

async function call(path, { token, method = 'GET', json } = {}) {
  const res = await fetch(API + path, {
    method,
    headers: { Accept: 'application/ld+json', ...(json && { 'Content-Type': 'application/ld+json' }), ...(token && { Authorization: `Bearer ${token}` }) },
    body: json && JSON.stringify(json),
  })
  const body = res.status === 204 ? null : await res.json().catch(() => null)
  if (!res.ok) throw new Error(`${method} ${path} -> ${res.status} ${JSON.stringify(body)?.slice(0, 300)}`)
  return body
}
const rand = (a, b) => a + Math.floor(Math.random() * (b - a + 1))
const sql = (q) => execFileSync('docker', ['compose', 'exec', '-T', 'php', 'bin/console', 'dbal:run-sql', q], { cwd: new URL('../api', import.meta.url) }).toString()

// Buyers: the fixture customers (Faker names, password "password"). Registration is rate limited.
const emails = sql("SELECT email FROM users WHERE roles::text IN ('[]', '[\"ROLE_USER\"]') AND email <> 'client@fety.test'").match(/[\w.+-]+@[\w.-]+/g)
const tokens = []
for (const email of emails) tokens.push((await call('/api/auth/login', { method: 'POST', json: { email, password: 'password' } })).token)

for (const [slug, plan] of Object.entries(PLAN)) {
  const { id } = (await call(`/api/events?slug=${slug}`)).member[0]
  const event = await call(`/api/events/${id}`)
  const general = event.ticketTypes.filter((t) => t.kind !== 'seated')
  for (let n = 0; n < plan.orders; n++) {
    const token = tokens[n % tokens.length]
    let seats = []
    const wanted = rand(...plan.seats)
    if (wanted) {
      const map = await call(`/api/events/${id}/seat_map`)
      const free = map.sections.flatMap((s) => s.rows.flatMap((r) => r.seats)).filter((s) => s.eventSeatId && s.ticketTypeId && !s.taken)
      const start = rand(0, Math.max(0, free.length - wanted - 1))
      seats = free.slice(start, start + wanted).map((s) => s.eventSeatId)
    }
    const items = general.length && rand(...plan.general) ? [{ ticketType: general[rand(0, general.length - 1)]['@id'], quantity: rand(1, 3) }] : []
    if (!seats.length && !items.length) continue
    const order = await call('/api/orders', { token, method: 'POST', json: { items, seats } })
    await call(`/api/orders/${order.id}/checkout`, { token, method: 'POST' })
    await call(`/api/orders/${order.id}/fake-payment`, { token, method: 'POST' })
  }
  console.log(slug, 'ok')
}

// Wait for the worker to confirm the payments, then spread them over the last 3 weeks (more sales lately).
for (let i = 0; i < 30 && !sql("SELECT count(*) FROM orders WHERE status = 'pending'").includes(' 0 '); i++) await new Promise((r) => setTimeout(r, 1000))
sql(`UPDATE orders SET paid_at = now() - (power(random(), 1.8) * interval '21 days') - (random() * interval '10 hours'), created_at = paid_at WHERE status = 'paid' AND paid_at > now() - interval '1 hour'`)
sql(`UPDATE orders SET created_at = paid_at - interval '3 minutes' WHERE status = 'paid'`)
console.log(sql("SELECT status, count(*) FROM orders GROUP BY status"))
