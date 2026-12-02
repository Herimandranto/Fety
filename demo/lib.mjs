// Demo-video toolkit: crisp CDP screencast (HiDPI) -> MP4, fake cursor, captions, title cards.
import { chromium } from 'playwright'
import { execFileSync } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join, resolve } from 'node:path'

export const BASE = process.env.DEMO_BASE ?? 'http://localhost:5173'
const OUT = resolve(import.meta.dirname, 'out')

// Injected in every document: cursor, click ripple, caption pill, title card.
const OVERLAY = () => {
  const install = () => {
    if (document.getElementById('__demo_cursor')) return
    const style = document.createElement('style')
    style.textContent = `
      #__demo_cursor{position:fixed;left:0;top:0;width:22px;height:22px;z-index:2147483647;pointer-events:none;transform:translate(-3px,-2px);transition:transform .08s}
      #__demo_cursor.down{transform:translate(-3px,-2px) scale(.85)}
      .__demo_ripple{position:fixed;width:36px;height:36px;margin:-18px 0 0 -18px;border-radius:50%;border:3px solid #ff3d7f;z-index:2147483646;pointer-events:none;animation:__demo_r .5s ease-out forwards}
      @keyframes __demo_r{from{transform:scale(.3);opacity:1}to{transform:scale(1.4);opacity:0}}
      #__demo_caption{position:fixed;left:50%;bottom:28px;transform:translateX(-50%);z-index:2147483645;pointer-events:none;
        max-width:80vw;padding:12px 22px;border-radius:14px;background:rgba(12,10,9,.88);color:#fff;font:600 17px/1.35 Inter,system-ui,sans-serif;
        box-shadow:0 10px 40px rgba(0,0,0,.5);border:1px solid rgba(255,255,255,.12);text-align:center;transition:opacity .25s}
      #__demo_caption b{color:#ff3d7f}
      #__demo_caption:empty{opacity:0}
      #__demo_card{position:fixed;inset:0;z-index:2147483644;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:14px;
        background:radial-gradient(ellipse at center,#1c1917 0%,#0a0a0b 70%);color:#fff;font-family:Inter,system-ui,sans-serif;transition:opacity .5s}
      #__demo_card .brand{font-size:64px;font-weight:800;letter-spacing:-2px}
      #__demo_card .brand span{color:#ff3d7f}
      #__demo_card .title{font-size:34px;font-weight:700}
      #__demo_card .sub{font-size:18px;color:#a8a29e;max-width:760px;text-align:center;line-height:1.5}
    `
    document.documentElement.appendChild(style)
    const cursor = document.createElement('div')
    cursor.id = '__demo_cursor'
    cursor.innerHTML = '<svg viewBox="0 0 24 24" width="22" height="22"><path d="M3 2l7.5 19 2.6-7.9L21 10.5z" fill="#fff" stroke="#111" stroke-width="1.6" stroke-linejoin="round"/></svg>'
    const pos = JSON.parse(sessionStorage.getItem('__demo_pos') || '[640,360]')
    cursor.style.left = pos[0] + 'px'
    cursor.style.top = pos[1] + 'px'
    document.documentElement.appendChild(cursor)
    const caption = document.createElement('div')
    caption.id = '__demo_caption'
    caption.innerHTML = sessionStorage.getItem('__demo_caption') || ''
    document.documentElement.appendChild(caption)
    addEventListener('mousemove', (e) => {
      cursor.style.left = e.clientX + 'px'
      cursor.style.top = e.clientY + 'px'
      sessionStorage.setItem('__demo_pos', JSON.stringify([e.clientX, e.clientY]))
    }, true)
    addEventListener('mousedown', (e) => {
      cursor.classList.add('down')
      const r = document.createElement('div')
      r.className = '__demo_ripple'
      r.style.left = e.clientX + 'px'
      r.style.top = e.clientY + 'px'
      document.documentElement.appendChild(r)
      setTimeout(() => r.remove(), 600)
    }, true)
    addEventListener('mouseup', () => cursor.classList.remove('down'), true)
  }
  window.__demoCaption = (html) => {
    sessionStorage.setItem('__demo_caption', html)
    const el = document.getElementById('__demo_caption')
    if (el) el.innerHTML = html
  }
  window.__demoCard = (html) => {
    document.getElementById('__demo_card')?.remove()
    if (!html) return
    const card = document.createElement('div')
    card.id = '__demo_card'
    card.innerHTML = html
    document.documentElement.appendChild(card)
  }
  if (document.readyState === 'loading') addEventListener('DOMContentLoaded', install)
  else install()
}

export async function record(name, scenario, { width = 1280, height = 720, scale = 1.5, fps = 30 } = {}) {
  const browser = await chromium.launch({ channel: 'chrome', args: ['--hide-scrollbars', '--force-color-profile=srgb'] })
  const context = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: scale, locale: 'fr-FR', timezoneId: 'Europe/Paris', acceptDownloads: true })
  await context.addInitScript(OVERLAY)
  const page = await context.newPage()
  if (process.env.DEMO_DEBUG) {
    page.on('response', (r) => r.url().includes('/api/') && console.log(r.status(), r.request().method(), r.url().replace(BASE, '')))
    page.on('framenavigated', (f) => f === page.mainFrame() && console.log('NAV', f.url()))
  }

  const frames = []
  const cdp = await context.newCDPSession(page)
  cdp.on('Page.screencastFrame', async ({ data, sessionId }) => {
    frames.push({ data, at: Date.now() })
    cdp.send('Page.screencastFrameAck', { sessionId }).catch(() => {})
  })
  const startCapture = () =>
    cdp.send('Page.startScreencast', { format: 'jpeg', quality: 92, maxWidth: Math.round(width * scale), maxHeight: Math.round(height * scale), everyNthFrame: 1 })

  const demo = new Demo(page, startCapture)
  let failed = null
  try {
    await scenario(demo)
  } catch (e) {
    failed = e
    await page.screenshot({ path: join(OUT, `${name}-error.png`) }).catch(() => {})
  }
  const end = Date.now()
  await cdp.send('Page.stopScreencast').catch(() => {})
  await browser.close()
  if (failed) throw failed

  // Variable-rate frames -> constant-rate H.264 via an ffconcat list with durations.
  const dir = join(OUT, `${name}-frames`)
  rmSync(dir, { recursive: true, force: true })
  mkdirSync(dir, { recursive: true })
  const lines = ['ffconcat version 1.0']
  frames.forEach((f, i) => {
    const file = `${String(i).padStart(6, '0')}.jpg`
    writeFileSync(join(dir, file), Buffer.from(f.data, 'base64'))
    const next = frames[i + 1]?.at ?? end
    lines.push(`file '${file}'`, `duration ${Math.max(0.001, (next - f.at) / 1000).toFixed(3)}`)
  })
  lines.push(`file '${String(frames.length - 1).padStart(6, '0')}.jpg'`)
  writeFileSync(join(dir, 'list.txt'), lines.join('\n'))
  const mp4 = join(OUT, `${name}.mp4`)
  execFileSync('ffmpeg', ['-v', 'error', '-y', '-f', 'concat', '-safe', '0', '-i', join(dir, 'list.txt'),
    '-vf', `fps=${fps},scale=1920:1080:flags=lanczos,format=yuv420p`, '-c:v', 'libx264', '-preset', 'slow', '-crf', '18', '-movflags', '+faststart', mp4])
  rmSync(dir, { recursive: true, force: true })
  console.log(`${name}: ${frames.length} frames, ${((end - frames[0].at) / 1000).toFixed(1)}s -> ${mp4}`)
}

class Demo {
  constructor(page, startCapture) {
    this.page = page
    this.startCapture = startCapture
    this.mouse = { x: 640, y: 360 }
  }

  async start() {
    await this.startCapture()
  }

  wait(ms) {
    return this.page.waitForTimeout(ms)
  }

  async goto(path) {
    await this.page.goto(BASE + path, { waitUntil: 'networkidle' })
    await this.page.mouse.move(this.mouse.x, this.mouse.y)
  }

  async caption(html, hold = 0) {
    await this.page.evaluate((h) => window.__demoCaption(h), html)
    if (hold) await this.wait(hold)
  }

  async card(title, sub, hold = 3200) {
    await this.page.evaluate(([t, s]) => window.__demoCard(`<div class="brand">fety<span>.</span></div><div class="title">${t}</div><div class="sub">${s}</div>`), [title, sub])
    await this.wait(hold)
    await this.page.evaluate(() => {
      const c = document.getElementById('__demo_card')
      if (c) c.style.opacity = '0'
    })
    await this.wait(600)
    await this.page.evaluate(() => window.__demoCard(null))
  }

  async moveTo(x, y) {
    const dist = Math.hypot(x - this.mouse.x, y - this.mouse.y)
    const steps = Math.max(8, Math.min(45, Math.round(dist / 18)))
    await this.page.mouse.move(x, y, { steps })
    this.mouse = { x, y }
  }

  /** Scrolls the element to the middle of the screen (smoothly) and returns it. */
  async show(target, block = 'center') {
    const loc = typeof target === 'string' ? this.page.locator(target).first() : target
    await loc.waitFor({ state: 'visible', timeout: 15000 })
    const before = await this.page.evaluate(() => scrollY)
    await loc.evaluate((el, b) => el.scrollIntoView({ behavior: 'smooth', block: b }), block)
    await this.wait(150)
    if ((await this.page.evaluate(() => scrollY)) !== before) await this.wait(650)
    return loc
  }

  async hover(target, { dx = 0.5, dy = 0.5 } = {}) {
    const loc = await this.show(target)
    const box = await loc.boundingBox()
    await this.moveTo(box.x + box.width * dx, box.y + box.height * dy)
    return loc
  }

  async click(target, { pause = 350, after = 700, ...opts } = {}) {
    await this.hover(target, opts)
    await this.wait(pause)
    await this.page.mouse.down()
    await this.wait(70)
    await this.page.mouse.up()
    await this.wait(after)
  }

  async type(target, text, { delay = 55, clear = true } = {}) {
    await this.click(target, { after: 200 })
    if (clear) {
      await this.page.keyboard.press('Control+A')
      await this.page.keyboard.press('Backspace')
    }
    await this.page.keyboard.type(text, { delay })
    await this.wait(300)
  }

  async select(target, option) {
    const loc = await this.hover(target)
    await this.wait(300)
    await loc.selectOption(option)
    await this.wait(600)
  }

  async scroll(dy, { steps = 12, after = 400 } = {}) {
    for (let i = 0; i < steps; i++) {
      await this.page.mouse.wheel(0, dy / steps)
      await this.wait(28)
    }
    await this.wait(after)
  }

  async scrollTop() {
    await this.page.evaluate(() => scrollTo({ top: 0, behavior: 'smooth' }))
    await this.wait(800)
  }

  async login(label) {
    await this.goto('/login')
    await this.click(this.page.getByRole('button', { name: label, exact: true }), { after: 1200 })
  }
}
