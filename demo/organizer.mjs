import { execFileSync } from 'node:child_process'
import { record } from './lib.mjs'

const sql = (q) => execFileSync('docker', ['compose', 'exec', '-T', 'php', 'bin/console', 'dbal:run-sql', q], { cwd: new URL('../api', import.meta.url) }).toString()
// A valid ticket of the festival, to show the door control.
const code = sql(`SELECT t.code FROM tickets t JOIN order_items oi ON oi.id = t.order_item_id JOIN orders o ON o.id = oi.order_id JOIN events e ON e.id = o.event_id
  WHERE e.slug = 'festival-des-lumieres-electro' AND t.status = 'valid' ORDER BY t.number LIMIT 1`).match(/\b[0-9A-Z]{12,}\b/)[0]
const COVER = 'https://images.unsplash.com/photo-1501386761578-eac5c94b800a?auto=format&fit=crop&w=1600&h=900&q=80'

await record('2-organisateur', async (d) => {
  const p = d.page
  await d.goto('/login')
  await d.start()
  await d.card('Parcours organisateur', 'Suivre ses ventes, contrôler les entrées, puis créer un événement avec ses tarifs et son plan de salle.')

  await d.caption('Connexion avec le compte de démo <b>Organisateur</b>', 1000)
  await d.click(p.getByRole('button', { name: 'Organisateur', exact: true }), { after: 2000 })
  await d.caption('<b>Espace organisateur</b> : chiffre d\'affaires, billets vendus, événements en vente', 3000)
  await d.scroll(450)
  await d.caption('Prochains événements et liste complète, avec leur statut', 2200)
  await d.scroll(450)
  await d.wait(1000)

  await d.caption('Ouvrons les statistiques du <b>Festival des Lumières Électro</b>')
  const row = p.locator('tr', { hasText: 'Festival des Lumières Électro' })
  await d.click(row.getByRole('link', { name: 'Stats' }), { after: 2000 })
  await d.caption('CA net, remplissage, panier moyen et ventes jour par jour', 3000)
  await d.click(p.getByRole('button', { name: /Chiffre d'affaires|CA/ }).first(), { after: 1800 }).catch(() => {})
  await d.show(p.getByRole('heading', { name: 'Par type de billet' }))
  await d.caption('Détail par tarif : vendus, en attente de paiement, disponibles', 2800)

  await d.show(p.getByRole('heading', { name: "Contrôle d'accès" }))
  await d.caption('<b>Contrôle d\'accès</b> le jour J : on saisit (ou scanne) le code du billet')
  await d.type(p.getByLabel('Code du billet'), code, { delay: 70 })
  await d.click(p.getByRole('button', { name: 'Valider' }), { after: 1500 })
  await d.caption('Billet valide : entrée enregistrée, avec le nom du titulaire', 2400)
  await d.type(p.getByLabel('Code du billet'), code, { delay: 30 })
  await d.click(p.getByRole('button', { name: 'Valider' }), { after: 1500 })
  await d.caption('Le même billet présenté une seconde fois est <b>refusé</b>', 2600)

  await d.scrollTop()
  await d.click(p.getByRole('link', { name: /Catégories/ }).first(), { after: 1500 })
  await d.caption('Catégories de billets réutilisables : <b>VVIP, VIP, Or, Fan zone…</b> avec leur couleur', 3000)

  await d.click(p.getByRole('link', { name: /Espace organisateur/ }).first(), { after: 1500 }).catch(() => d.goto('/organizer'))
  await d.caption('Créons un nouvel événement')
  await d.click(p.getByRole('link', { name: /Nouvel événement/ }).first(), { after: 1500 })
  await d.type(p.getByLabel('Titre'), 'Nuit du Jazz Malgache', { delay: 60 })
  await d.type(p.getByLabel('Description'), 'Une soirée entre jazz et rythmes de la Grande Île, avec trois formations live.', { delay: 18 })
  await d.select(p.getByLabel('Genre'), 'concert')
  await d.select(p.getByLabel('Salle'), { label: (await p.getByLabel('Salle').locator('option', { hasText: 'Cabaret' }).textContent()).trim() })
  await d.caption('La salle choisie a un <b>plan numéroté</b> : on pourra y placer les tarifs assis', 1500)
  await p.getByLabel('Début').fill('2027-02-20T20:30')
  await d.hover(p.getByLabel('Début'))
  await d.wait(500)
  await p.getByLabel('Fin').fill('2027-02-20T23:30')
  await d.hover(p.getByLabel('Fin'))
  await d.wait(500)
  await d.type(p.getByLabel('Image de couverture (URL)'), COVER, { delay: 8 })
  await d.wait(1200)
  await d.click(p.getByRole('button', { name: "Créer l'événement" }), { after: 2000 })

  await d.caption('Onglet <b>Tarifs</b> : places assises et placement libre')
  await d.click(p.getByRole('button', { name: 'Tarifs', exact: true }), { after: 1000 })
  const addTariff = async (category, kind, price, quota) => {
    await d.select(p.getByLabel('Catégorie'), { label: category })
    await d.click(p.getByRole('button', { name: kind === 'seated' ? /Places assises/ : /Placement libre/ }), { after: 300 })
    await d.type(p.getByLabel(/^Prix/), price, { delay: 80 })
    if (quota) await d.type(p.getByLabel('Nombre de billets'), quota, { delay: 80 })
    await d.click(p.getByRole('button', { name: 'Ajouter le tarif' }), { after: 1200 })
  }
  await addTariff('VVIP', 'seated', '90')
  await addTariff('Or', 'seated', '45')
  await addTariff('Argent', 'seated', '29')
  await addTariff('Fan zone', 'general', '20', '80')
  await d.caption('<b>VVIP</b>, <b>Or</b> et <b>Argent</b> à placer sur le plan, <b>Fan zone</b> avec un quota', 2400)

  await d.click(p.getByRole('button', { name: 'Plan de salle', exact: true }), { after: 1500 })
  await d.caption('<b>Plan de salle</b> : on « peint » les sièges avec un tarif. Un clic sur un bloc le peint en entier')
  const map = p.locator('svg[aria-label="Plan de salle"]')
  const brush = (name) => d.click(p.getByRole('button', { name: new RegExp(`^${name} ·`) }), { after: 500 })
  await brush('Or')
  await d.click(map.locator('text', { hasText: /^Parterre/ }).first(), { after: 1000 })
  await brush('Argent')
  await d.click(map.locator('text', { hasText: /^Balcon/ }).first(), { after: 1000 })
  await d.caption('…ou rangée par rangée : les trois premiers rangs passent en <b>VVIP</b>')
  await brush('VVIP')
  const parterre = map.locator('g:has(> text:text-matches("^Parterre"))')
  for (const n of [0, 1, 2]) await d.click(parterre.locator('> g > text').nth(n), { after: 600 })
  await d.wait(600)
  await d.click(p.getByRole('button', { name: 'Enregistrer le plan' }), { after: 1500 })
  await d.caption('Plan enregistré : les quotas suivent les sièges peints, dans la limite de la capacité de la salle', 2600)

  await d.click(p.getByRole('button', { name: 'Publication', exact: true }), { after: 1200 })
  await d.caption('Dernière étape : <b>publier</b>. Les contrôles bloquent un événement incomplet')
  await d.click(p.getByRole('button', { name: /^Publier/ }), { after: 2000 })
  await d.caption('L\'événement est en vente : voyons la page publique', 1500)
  await d.click(p.getByRole('link', { name: /Voir la page publique/ }).first(), { after: 2500 })
  await d.show(p.getByRole('heading', { name: 'Choisissez vos places' }), 'start')
  await d.caption('Les acheteurs voient le plan aux couleurs des tarifs choisis', 3000)
  await d.caption('')
  await d.card('fety.', 'Billetterie en ligne — Symfony 8 · API Platform · React', 2500)
})
