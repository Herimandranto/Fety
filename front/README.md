# Fety — front de démonstration

React 19 + TypeScript + Vite, TanStack Query, React Router, Tailwind CSS 4, Recharts.
Client léger de l'API (`../api`) : il montre le parcours complet, la logique métier reste côté Symfony.

## Démarrer

```bash
# l'API doit tourner (voir ../api/README.md), worker compris pour les paiements
npm install
npm run dev          # http://localhost:5173
```

Vite proxifie `/api` vers `http://localhost:8000` (`API_URL=... npm run dev` pour changer) :
le navigateur ne voit qu'une origine, le cookie de refresh (httpOnly, `path=/api/auth`) fonctionne sans CORS.

## Parcours

| Écran | API |
|---|---|
| Catalogue (recherche, catégories, pagination dans l'URL) | `GET /api/events` |
| Page événement + choix des billets / code promo | `GET /api/events/{id}`, `POST /api/orders` |
| Commande : compte à rebours de 15 min, paiement, annulation | `GET /api/orders/{id}`, `/checkout`, `/cancel` |
| Page de paiement de démo (remplace Stripe Checkout) | `POST /api/orders/{id}/fake-payment` → confirmé par le worker, la page interroge jusqu'à « payée » |
| Mes billets / commandes, PDF | `GET /api/me/tickets`, `/api/me/orders`, `/api/orders/{id}/tickets.pdf` |
| Espace organisateur : synthèse, événements, graphe des ventes, remplissage, entrées en direct, scan | `/api/organizer/stats`, `/api/organizer/events`, `/api/organizer/events/{id}/stats`, `POST /api/events/{id}/scan` |

## Authentification

- JWT (15 min) **en mémoire uniquement**, jamais dans `localStorage`.
- Au chargement, `POST /api/auth/refresh` restaure la session depuis le cookie httpOnly.
- Sur un 401, un seul refresh partagé par les requêtes en échec (les refresh tokens sont à usage unique), puis rejeu.

Comptes de démo (boutons sur l'écran de connexion) : `client@fety.test`, `orga@fety.test` — `demo1234`.

## Scripts

`npm run dev` · `npm run build` (type check + build) · `npm run typecheck` · `npm run preview`
