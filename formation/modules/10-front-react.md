# Module 10 — Le front React : un client léger mais sérieux

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - créer un projet React 19 + TypeScript avec Vite, et faire passer l'API par le **proxy** de Vite pour n'avoir qu'une seule origine ;
> - écrire un **client API** qui garde le JWT en mémoire, laisse le refresh token dans un cookie httpOnly, et rafraîchit la session une seule fois même quand dix requêtes échouent en même temps (**single flight**) ;
> - restaurer la session au chargement de la page sans te faire piéger par le double montage de React **StrictMode** ;
> - utiliser **TanStack Query** pour le cache, l'invalidation, la pagination sans clignotement et le **polling** ;
> - protéger des routes avec React Router 7 et charger le back-office à la demande (**lazy loading**) ;
> - construire le parcours complet : choix des billets → commande → paiement de démo → attente de la confirmation asynchrone ;
> - afficher les statistiques organisateur avec **Recharts** et un scanner de billets ;
> - te constituer un petit design system avec les `@utility` de **Tailwind CSS 4**.
>
> **Prérequis** : Modules 3 (authentification), 5 (commande), 6 (paiement), 7 (billets), 8 (statistiques) ; Tome 1, Modules React. **Durée estimée** : 8 à 10 heures. **Commit de référence** : `0ee2850`.

## 1. Pourquoi cette étape ?

Jusqu'ici, Fety est une API. Elle est solide : elle refuse la survente, elle encaisse les webhooks deux fois sans payer deux fois, elle produit des PDF et des statistiques. Mais personne n'achète un billet avec `curl`. Un recruteur qui ouvre ton portfolio non plus : il veut **cliquer**. Le front est la vitrine de tout le travail des neuf modules précédents.

Ce module a donc un objectif clair : écrire un **client léger**. Léger veut dire que **la logique métier reste dans Symfony**. Le front n'a jamais le dernier mot sur un prix, un stock ou un statut de commande. Il affiche, il envoie des intentions (« je veux 2 billets Fosse »), et il affiche la réponse du serveur. Si tu retiens une seule phrase de ce module, garde celle-là : *le navigateur est un territoire ennemi*. Tout ce qui s'y exécute peut être modifié par l'utilisateur. Un total calculé en JavaScript est une estimation, jamais une vérité.

> [!ANALOGIE]
> Le front est le guichetier, l'API est le coffre-fort. Le guichetier est aimable, il te montre les places, il prend ta demande. Mais c'est le coffre qui compte l'argent. Si un client glisse un faux billet au guichetier, le coffre le refuse quand même.

Qu'est-ce qui peut mal tourner si on fait « naïvement » ?

1. **Le JWT dans `localStorage`.** C'est ce que montrent la plupart des tutoriels. N'importe quel script injecté dans la page (une faille XSS, une dépendance npm compromise) lit `localStorage` et vole le jeton. Nous allons le garder **en mémoire**, et confier la persistance à un cookie que JavaScript ne peut pas lire.
2. **Le rafraîchissement en rafale.** Le JWT expire au bout de 15 minutes. Si la page lance 4 requêtes à ce moment-là, les 4 reçoivent un 401, et un client naïf lance 4 rafraîchissements. Or nos refresh tokens sont **à usage unique** (Module 3) : le 2e rafraîchissement présente un jeton déjà consommé et la session est perdue. Il faut un **single flight**.
3. **StrictMode qui monte tout deux fois.** En développement, React monte, démonte et remonte chaque composant pour débusquer les effets mal écrits. Si la restauration de session est dans un `useEffect`, elle part deux fois — et on retombe sur le problème précédent.
4. **Le CORS et les cookies.** Si le front est sur `localhost:5173` et l'API sur `localhost:8000`, ce sont deux **origines** différentes. Il faut alors configurer CORS, `credentials: 'include'`, `SameSite=None`… Nous allons éviter tout cela avec un **proxy** : le navigateur ne voit qu'une origine.
5. **Le paiement « synchrone ».** Au Module 6, tu as vu que le paiement est confirmé par un **webhook**, traité par le **worker** Messenger. Quand le client revient sur la page de commande, celle-ci est peut-être encore `pending`. Un front naïf affiche « Paiement échoué ». Il faut **interroger** (polling) jusqu'à ce que le statut change.
6. **Le cache manuel.** Sans bibliothèque, chaque page refait ses requêtes, gère ses `isLoading`, ses erreurs, ses doublons. TanStack Query règle tout cela, à condition de bien choisir ses **clés**.

Au fil du module, tu vas créer le dossier `front/` dans ton dépôt `fety-tuto`, fichier par fichier. Le dépôt de référence (`D:\Projects\fety`, commit `0ee2850`) sert de corrigé :

```bash
cd D:\Projects\fety
git show 0ee2850 --stat
```

Résultat attendu (extrait) :

```text
 front/index.html                              |  ...
 front/package.json                            |  ...
 front/src/components/EventCard.tsx            |  ...
 front/src/lib/api.ts                          |  ...
 front/src/lib/auth.tsx                        |  ...
 front/src/main.tsx                            |  ...
 front/src/pages/OrderPage.tsx                 |  ...
 front/src/pages/organizer/EventDashboard.tsx  |  ...
 ...
```

### 1.1 L'architecture du front en un coup d'œil

```text
front/
├── index.html                 point d'entrée HTML (div#root)
├── vite.config.ts             plugins React + Tailwind, proxy /api
├── tsconfig.json              TypeScript strict
└── src/
    ├── main.tsx               QueryClient, AuthProvider, routes, RequireAuth
    ├── index.css              Tailwind 4 : @theme + @utility (design system)
    ├── lib/
    │   ├── api.ts             client HTTP : JWT en mémoire, refresh single-flight
    │   ├── auth.tsx           contexte d'authentification, restauration de session
    │   ├── types.ts           types des ressources (événements, utilisateur)
    │   ├── orders.ts          types commande/billet + libellés de statut
    │   ├── stats.ts           types des statistiques organisateur
    │   └── format.ts          argent, dates (fuseau de l'événement), pourcentages
    ├── components/            Layout, EventCard, TicketPicker, ui (Spinner…)
    └── pages/                 Catalog, EventPage, AuthPages, OrderPage,
                               FakeCheckout, MyTickets, organizer/…
```

La règle de rangement est simple : `lib/` ne contient **aucun** JSX d'écran (sauf le fournisseur d'authentification), `components/` contient des briques réutilisées, `pages/` contient un écran par fichier. Tu retrouveras cette organisation dans beaucoup de projets professionnels.

## 2. Créer le projet avec Vite

### 2.1 Rappel — Vite et React

> [!NOTE]
> **Rappel — Tome 1, modules React.** **Vite** est un outil de développement : il sert ton code en direct pendant que tu codes (rechargement instantané) et produit, avec `npm run build`, un dossier `dist/` de fichiers statiques (HTML, JS, CSS) prêts à être hébergés n'importe où. React est la bibliothèque d'interface ; un composant est une fonction qui reçoit des props et renvoie du JSX. Les hooks (`useState`, `useEffect`…) donnent un état et des effets aux composants.

Ici, les versions sont récentes : React 19, Vite 8, TypeScript 7, Tailwind 4, React Router 7, TanStack Query 5. Ne t'inquiète pas des numéros : les concepts sont stables.

### 2.2 Le `package.json`

Depuis la racine de `fety-tuto`, crée le dossier `front/` puis le fichier `front/package.json`. Voici le vrai fichier (`front/package.json`) :

```json
{
  "name": "fety-front",
  "private": true,
  "version": "0.1.0",
  "type": "module",
  "scripts": {
    "dev": "vite",
    "build": "tsc --noEmit && vite build",
    "preview": "vite preview",
    "typecheck": "tsc --noEmit"
  },
  "dependencies": {
    "@tanstack/react-query": "^5.108.4",
    "react": "^19.3.1",
    "react-dom": "^19.3.1",
    "react-router": "^7.18.7",
    "recharts": "^3.11.3"
  },
  "devDependencies": {
    "@tailwindcss/vite": "^4.3.5",
    "@types/node": "^26.6.11",
    "@types/react": "^19.3.3",
    "@types/react-dom": "^19.3.0",
    "@vitejs/plugin-react": "^6.3.0",
    "tailwindcss": "^4.3.5",
    "typescript": "^7.0.2",
    "vite": "^8.4.0"
  }
}
```

Quelques remarques :

- `"type": "module"` : les fichiers `.js`/`.ts` sont des **modules ES** (`import`/`export`), pas du CommonJS (`require`).
- Le script `build` lance d'abord `tsc --noEmit` : **TypeScript vérifie les types sans produire de fichiers**. Si un type est faux, le build échoue. C'est voulu : en CI (Module 9) comme sur Vercel (Module 11), un front mal typé ne part pas en production.
- **Cinq dépendances seulement** à l'exécution. Pas de bibliothèque de formulaires, pas d'Axios, pas de Redux. Chaque dépendance est du code que tu n'as pas écrit et que tu dois mettre à jour. `fetch` suffit largement, tu vas le voir.
- `react-router` (sans `-dom`) : depuis la version 7, le paquet unique `react-router` contient tout ce qu'il faut pour le navigateur.

Installe :

```bash
cd D:\Projects\fety-tuto\front
npm install
```

Résultat attendu (la fin) :

```text
added 1xx packages, and audited 1xx packages in 20s
found 0 vulnerabilities
```

> [!ATTENTION]
> Commite `package-lock.json`. Ce fichier fige les versions exactes installées. Sans lui, deux machines (la tienne et Vercel) peuvent installer des versions différentes et tu passeras une soirée à chercher pourquoi « ça marche chez moi ». Par contre, `node_modules/` et `dist/` vont dans `front/.gitignore`.

### 2.3 TypeScript strict

Fichier `front/tsconfig.json` :

```json
{
  "compilerOptions": {
    "target": "ES2022",
    "lib": ["ES2023", "DOM", "DOM.Iterable"],
    "module": "ESNext",
    "moduleResolution": "bundler",
    "jsx": "react-jsx",
    "types": ["vite/client", "node"],
    "strict": true,
    "noUnusedLocals": true,
    "noUnusedParameters": true,
    "noFallthroughCasesInSwitch": true,
    "noUncheckedIndexedAccess": true,
    "verbatimModuleSyntax": true,
    "skipLibCheck": true,
    "noEmit": true
  },
  "include": ["src", "vite.config.ts"]
}
```

Deux options méritent une explication, parce qu'elles vont influencer le code :

- **`noUncheckedIndexedAccess`** : quand tu lis `tableau[0]` ou `objet[cle]`, TypeScript considère que le résultat **peut être `undefined`**. C'est la vérité : un tableau peut être vide. Tu verras donc partout des `found.member[0]?.id` ou `quantities[t.id] ?? 0`. Ce n'est pas de la paranoïa, c'est le compilateur qui t'oblige à traiter le cas vide.
- **`verbatimModuleSyntax`** : un import qui ne sert qu'aux types doit être marqué `type` (`import type { Order } from ...` ou `import { api, type Collection } from ...`). Le bundler peut alors effacer ces imports sans réfléchir.

`"noEmit": true` : TypeScript ne produit rien, il **vérifie**. C'est Vite (via esbuild/Rolldown) qui transforme le TypeScript en JavaScript, beaucoup plus vite.

> [!NOTE]
> C'est l'équivalent front de PHPStan niveau 8 (Module 9). Les deux outils jouent le même rôle : attraper les erreurs avant l'exécution. Un recruteur apprécie d'entendre que tu as activé le mode strict des deux côtés.

### 2.4 Le proxy Vite : une seule origine

Voici le fichier le plus important pour la sécurité du front, alors qu'il fait 15 lignes. Fichier `front/vite.config.ts` :

```ts
import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

// Dev: the API is proxied, so the browser sees ONE origin (localhost:5173).
// The refresh-token cookie (path /api/auth, SameSite=Lax) then works without CORS.
// Prod: same idea with a Vercel rewrite /api/* -> API (see vercel.json).
export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    port: 5173,
    proxy: {
      '/api': { target: process.env.API_URL ?? 'http://localhost:8000', changeOrigin: true },
    },
  },
})
```

Définissons les mots :

- Une **origine** est le triplet *schéma + hôte + port*. `http://localhost:5173` et `http://localhost:8000` sont deux origines différentes, même si c'est la même machine.
- Le **CORS** (*Cross-Origin Resource Sharing*) est le mécanisme par lequel un serveur autorise une page d'une **autre** origine à lire ses réponses. Par défaut, le navigateur bloque.
- Un **proxy** est un intermédiaire : le navigateur parle au serveur Vite, et le serveur Vite relaie la requête vers l'API.

Avec ce proxy, le navigateur appelle `http://localhost:5173/api/events`. Vite reçoit la requête, la transmet à `http://localhost:8000/api/events`, et renvoie la réponse. **Pour le navigateur, tout vient de `localhost:5173`.** Conséquences :

1. Pas de CORS à configurer (pas de `nelmio/cors-bundle`, pas de requête `OPTIONS` préalable).
2. Le cookie de refresh, posé par l'API avec `path=/api/auth`, est stocké pour `localhost:5173` et renvoyé automatiquement sur `/api/auth/refresh`. Pas besoin de `credentials: 'include'` ni de `SameSite=None`.
3. Dans le code, toutes les URL sont **relatives** : `fetch('/api/events')`. Aucune URL d'API en dur, aucune variable `VITE_API_URL` à gérer.

```text
  Navigateur                      Vite (5173)                API (8000)
     │  GET /api/events               │                          │
     │──────────────────────────────►│  GET /api/events         │
     │                                │─────────────────────────►│
     │                                │◄─────────────────────────│
     │◄──────────────────────────────│  200 + Set-Cookie        │
     │  (le cookie est pour 5173)     │                          │
```

`changeOrigin: true` réécrit l'en-tête `Host` de la requête relayée pour qu'il corresponde à la cible. `process.env.API_URL ?? ...` te laisse pointer ailleurs sans toucher au fichier (`API_URL=https://... npm run dev`).

> [!DANS-LE-CODE]
> Le commentaire du fichier annonce déjà la suite : en production, on refera **exactement la même chose** avec une règle de réécriture Vercel (`front/vercel.json`). C'est le sujet du Module 11. Le front ne saura jamais qu'il change d'environnement.

Rappelle-toi la configuration du cookie côté API, vue au Module 3 (fichier `api/config/packages/gesdinet_jwt_refresh_token.yaml`) :

```yaml
    # The refresh token travels in an httpOnly cookie scoped to /api/auth:
    # JavaScript can never read it (XSS-proof), and it is not sent to other endpoints.
    cookie:
        enabled: true
        same_site: lax
        path: /api/auth
        http_only: true
        secure: true
        remove_token_from_body: true
```

Le cookie est `Secure` : il ne voyage normalement qu'en HTTPS. Pourquoi fonctionne-t-il sur `http://localhost:5173` ? Parce que les navigateurs modernes considèrent `localhost` comme un **contexte sécurisé** et acceptent les cookies `Secure` dessus. Sur une autre adresse en HTTP (une IP du réseau local, par exemple `http://192.168.1.20:5173`), le cookie serait refusé et la session ne survivrait pas au rechargement.

> [!ATTENTION]
> Si tu ouvres le front depuis ton téléphone via l'IP de ton PC, tu pourras te connecter, mais au rechargement tu seras déconnecté. Ce n'est pas un bug de ton code : le cookie `Secure` n'a jamais été stocké. Pour tester sur mobile, déploie (Module 11).

### 2.5 `index.html` et le point d'entrée

Vite part d'un vrai fichier HTML, `front/index.html`, qui contient une `div` avec l'identifiant `root` et charge `/src/main.tsx` en module. Voici le vrai fichier :

```xml
<!doctype html>
<html lang="fr">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="description" content="Fety — billetterie événementielle (démo)" />
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🎟️</text></svg>" />
    <title>Fety — Billetterie</title>
  </head>
  <body>
    <div id="root"></div>
    <script type="module" src="/src/main.tsx"></script>
  </body>
</html>
```

`lang="fr"` aide les lecteurs d'écran à prononcer correctement. L'icône est un SVG en ligne contenant un emoji : aucun fichier image à gérer.

Le fichier `main.tsx` sera écrit en section 6, une fois les briques prêtes.

## 3. Tailwind CSS 4 : un mini design system

### 3.1 Ce qui change avec Tailwind 4

> [!NOTE]
> **Rappel — Tome 1.** Tailwind est un framework CSS **utilitaire** : au lieu d'écrire des classes sémantiques (`.carte`), tu composes des petites classes (`rounded-2xl border bg-white shadow-sm`). Le build ne garde que les classes réellement utilisées.

La version 4 a changé la configuration : **plus de `tailwind.config.js`**. Tout se fait dans le CSS, avec des directives. Le plugin Vite `@tailwindcss/vite` (déclaré dans `vite.config.ts`) fait le reste.

Fichier `front/src/index.css` :

```css
@import 'tailwindcss';

@theme {
  --font-sans: 'Inter', ui-sans-serif, system-ui, sans-serif;
  --color-brand-50: #fff7ed;
  --color-brand-100: #ffedd5;
  --color-brand-500: #f97316;
  --color-brand-600: #ea580c;
  --color-brand-700: #c2410c;
  --color-ink: #0f172a;
}

@layer base {
  body {
    @apply bg-slate-50 text-slate-800 antialiased;
  }
}

/* Small design system: custom utilities so they can be composed with @apply. */
@utility btn {
  @apply inline-flex items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition disabled:cursor-not-allowed disabled:opacity-50;
}
@utility btn-primary {
  @apply btn bg-brand-600 text-white hover:bg-brand-700;
}
@utility btn-ghost {
  @apply btn border border-slate-300 bg-white text-slate-700 hover:bg-slate-100;
}
@utility input {
  @apply w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none focus:border-brand-500 focus:ring-2 focus:ring-brand-100;
}
@utility card {
  @apply rounded-2xl border border-slate-200 bg-white shadow-sm;
}
@utility label {
  @apply mb-1 block text-sm font-medium text-slate-700;
}
```

Trois directives à comprendre :

- **`@theme`** déclare des **jetons de design** (*design tokens*) sous forme de variables CSS. `--color-brand-600` crée automatiquement les classes `bg-brand-600`, `text-brand-600`, `border-brand-600`… `--color-ink` crée `text-ink`, `bg-ink`. Changer la couleur de marque, c'est changer une ligne.
- **`@layer base`** applique des styles de base aux éléments HTML (ici le fond et la couleur du texte du `body`).
- **`@utility`** crée une **classe utilitaire personnalisée**. La différence avec une classe CSS ordinaire : Tailwind la traite comme ses propres utilitaires. Elle accepte donc les variantes (`hover:btn-primary`, `md:card`) et peut être **composée** dans une autre `@utility` : regarde `btn-primary`, qui fait `@apply btn` puis ajoute ses couleurs.

> [!ASTUCE]
> Pourquoi pas des composants React `<Button>` ? On aurait pu. Mais un bouton, un lien qui ressemble à un bouton (`<Link className="btn-ghost">`) et un bouton de formulaire partagent le même style sans partager la même balise. Une classe utilitaire marche sur n'importe quelle balise. Le design system tient en 25 lignes de CSS.

### 3.2 Les briques d'interface

Fichier `front/src/components/ui.tsx` (complet) :

```tsx
import type { ReactNode } from 'react'
import { ApiError } from '../lib/api'

export function Spinner({ label = 'Chargement…' }: { label?: string }) {
  return (
    <div className="flex items-center justify-center gap-3 py-16 text-slate-500" role="status">
      <span className="size-5 animate-spin rounded-full border-2 border-slate-300 border-t-brand-600" />
      {label}
    </div>
  )
}

export function ErrorBox({ error }: { error: unknown }) {
  const message = error instanceof ApiError ? error.message : 'Une erreur est survenue.'
  return <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{message}</div>
}

export function Field({ label, error, children }: { label: string; error?: string; children: ReactNode }) {
  return (
    <label className="block">
      <span className="label">{label}</span>
      {children}
      {error && <span className="mt-1 block text-xs text-red-600">{error}</span>}
    </label>
  )
}

export function Badge({ children, tone = 'slate' }: { children: ReactNode; tone?: 'slate' | 'green' | 'amber' | 'red' | 'brand' }) {
  const tones = {
    slate: 'bg-slate-100 text-slate-700',
    green: 'bg-emerald-100 text-emerald-800',
    amber: 'bg-amber-100 text-amber-800',
    red: 'bg-red-100 text-red-700',
    brand: 'bg-brand-100 text-brand-700',
  }
  return <span className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold ${tones[tone]}`}>{children}</span>
}
```

Note deux détails d'accessibilité : `role="status"` sur le spinner (un lecteur d'écran annonce « Chargement… »), et `<label>` qui **enveloppe** le champ dans `Field` (cliquer sur le libellé donne le focus au champ, sans `htmlFor` ni `id`).

`ErrorBox` reçoit `unknown` : en TypeScript, une erreur attrapée est de type inconnu (elle peut venir de n'importe où). On n'affiche le message que si c'est une `ApiError`, c'est-à-dire un message rédigé par **notre** API. Une erreur JavaScript interne (« Cannot read properties of undefined ») ne doit jamais s'afficher à un client.

### 3.3 Le formatage : argent et fuseaux horaires

Fichier `front/src/lib/format.ts` (extrait) :

```ts
export function money(cents: number, currency = 'EUR'): string {
  return new Intl.NumberFormat('fr-FR', { style: 'currency', currency }).format(cents / 100)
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
// ...
export function percent(rate: number): string {
  return new Intl.NumberFormat('fr-FR', { style: 'percent', maximumFractionDigits: 1 }).format(rate)
}
```

Deux décisions professionnelles :

1. **L'argent voyage en centimes entiers** (`priceCents`, `totalCents`), comme dans la base (Module 2). On ne divise par 100 **qu'à l'affichage**. Jamais de calcul en flottants sur de l'argent : `0.1 + 0.2` vaut `0.30000000000000004` en JavaScript.
2. **Les dates d'un événement s'affichent dans le fuseau de l'événement**, pas celui du navigateur. L'API stocke tout en UTC (Module 2) et expose `timezone` (par exemple `Europe/Paris` ou `Indian/Antananarivo`). Un concert à Paris commence à 21 h pour tout le monde, même pour un client qui consulte depuis Antananarivo (où il est alors 23 h). `Intl.DateTimeFormat` gère le fuseau avec l'option `timeZone`, sans aucune bibliothèque.

`Intl` est l'API d'internationalisation **intégrée** au navigateur. Elle connaît les formats français (`12,50 €`, espace insécable avant le symbole, `samedi 14 mars 2026 à 21:00`).

## 4. Le client API : le cœur du module

C'est la partie la plus dense. Prends ton temps. On va construire `front/src/lib/api.ts` en quatre morceaux, puis tu auras le fichier entier.

### 4.1 Où ranger le JWT ? Le grand débat

> [!NOTE]
> **Rappel — Module 3.** À la connexion (`POST /api/auth/login`), l'API renvoie un **JWT d'accès** valable 15 minutes (`token_ttl: 900` dans `lexik_jwt_authentication.yaml`) et pose un **refresh token** dans un cookie httpOnly. Le refresh token vit 30 jours, il est **à usage unique** : chaque `POST /api/auth/refresh` le consomme et en pose un nouveau. Présenter un refresh token déjà utilisé déclenche la **détection de réutilisation** : toute la famille de jetons est révoquée.

Il y a trois endroits possibles pour le JWT d'accès :

| Stockage | Lisible par un script injecté (XSS) ? | Survit au rechargement ? | Verdict |
|---|---|---|---|
| `localStorage` | **Oui** | Oui | Pratique, dangereux |
| Cookie httpOnly | Non | Oui | Il faut alors gérer le CSRF |
| **Variable en mémoire** | Difficilement | **Non** | Notre choix, + refresh par cookie |

Définitions :

- **XSS** (*Cross-Site Scripting*) : un attaquant réussit à exécuter son JavaScript dans ta page (champ mal échappé, dépendance npm vérolée, extension de navigateur). Ce script a les mêmes droits que ton code.
- **httpOnly** : attribut de cookie qui interdit à JavaScript de le lire (`document.cookie` ne le voit pas). Le navigateur l'envoie quand même aux requêtes vers le bon chemin.
- **CSRF** (*Cross-Site Request Forgery*) : un autre site fait envoyer par ton navigateur une requête à notre API, cookie compris. `SameSite=Lax` bloque ce cas pour les requêtes `POST` venant d'un autre site.

Notre combinaison :

- Le **JWT d'accès** est dans une variable du module `api.ts`. Il disparaît au rechargement de la page. Un script injecté *pourrait* l'intercepter en espionnant `fetch`, mais il ne peut pas aller le chercher à froid dans un stockage, et le jeton meurt au bout de 15 minutes.
- Le **refresh token** est dans un cookie **httpOnly**, `Secure`, `SameSite=Lax`, `path=/api/auth`. JavaScript ne le voit jamais. Il n'est envoyé qu'aux URL sous `/api/auth` : pas à `/api/events`, pas à `/api/orders`. Sa surface d'exposition est minimale.
- Au **rechargement**, on appelle `POST /api/auth/refresh` : le cookie part tout seul, l'API renvoie un nouveau JWT. La session est restaurée sans que le JavaScript ait jamais touché le refresh token.

> [!ATTENTION]
> Aucune solution n'est magique. Si un attaquant exécute du JavaScript dans ta page, il peut appeler l'API **pendant** que la victime a l'onglet ouvert. Ce que l'on gagne : il ne peut pas **emporter** une session valable 30 jours. La vraie défense contre le XSS reste de ne pas en avoir : React échappe tout le texte par défaut, et on n'utilise jamais `dangerouslySetInnerHTML`.

### 4.2 Morceau 1 : l'erreur typée

```ts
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
```

API Platform renvoie ses erreurs au format **Problem Details** (RFC 7807) : un JSON avec `detail` (le message lisible) et, pour une erreur de validation 422, un tableau `violations` (`propertyPath` + `message`). `ApiError` capture le **statut HTTP**, le message et les violations. `fieldError('email')` permet d'afficher l'erreur sous le bon champ d'un formulaire.

`Collection<T>` décrit une collection JSON-LD (Hydra) d'API Platform 5 : `member` (les éléments) et `totalItems`. Avec API Platform 5 les clés n'ont plus le préfixe `hydra:` par défaut, d'où `member` tout court.

### 4.3 Morceau 2 : l'état du module et le refresh single-flight

```ts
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
```

Les trois `let` sont des **variables de module** : elles existent une seule fois pour toute l'application, en dehors de React. C'est là que vit le JWT. Il n'est pas dans un `useState` : il n'a pas besoin de provoquer un nouveau rendu quand il change, et il doit être lisible depuis n'importe quelle fonction, même hors d'un composant.

Le cœur du **single flight** tient en un opérateur : `??=` (« affecte seulement si la variable est `null` ou `undefined` »).

- Premier appel : `refreshing` vaut `null`, on lance le `fetch` et on range la **promesse** dans `refreshing`.
- Appels suivants, pendant que le premier est en vol : `refreshing` n'est pas `null`, on ne lance rien, on renvoie **la même promesse**. Tous les appelants attendent le même résultat.
- À la fin (`finally`), on remet `refreshing` à `null` : le prochain refresh, dans 15 minutes, repartira proprement.

```text
t=0  requête A → 401 ─┐
t=1  requête B → 401 ─┼─► refreshSession() ──► UN SEUL POST /api/auth/refresh
t=2  requête C → 401 ─┘         │
                                ▼
t=3                     nouveau JWT ; A, B, C sont rejouées avec lui
```

Sans cela, trois `POST /api/auth/refresh` partiraient avec **le même** cookie. Le premier réussit et consomme le jeton. Le deuxième présente un jeton déjà consommé : l'API y voit une tentative de vol (Module 3, détection de réutilisation), révoque la famille, et l'utilisateur est déconnecté. C'est un bug très réel et très déroutant, parce qu'il n'apparaît que lorsque plusieurs requêtes expirent **en même temps** — typiquement, en revenant sur un onglet resté ouvert 20 minutes.

Remarque aussi :

- `.catch(() => null)` : un problème réseau pendant le refresh n'explose pas, il est traité comme « pas de session ».
- `onSessionLost` est un **rappel** (*callback*) injecté par le fournisseur d'authentification. `api.ts` ne connaît pas React ; il signale juste « la session est perdue » et c'est `auth.tsx` qui décide quoi faire (vider l'utilisateur, vider le cache). C'est une **inversion de dépendance** à petite échelle : la couche basse ne dépend pas de la couche haute.

### 4.4 Morceau 3 : la fonction `api()` et le rejeu

```ts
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
```

Lis-la ligne par ligne :

1. **La signature.** `api<T>` est **générique** : l'appelant dit quel type il attend (`api<Order>(...)`). `Options` reprend les options de `fetch` (`method`, `headers`…) sauf `body`, et ajoute `json` (l'objet à envoyer) et `retry` (rejouer après refresh ? vrai par défaut).
2. **Les en-têtes.** `Accept: application/ld+json` demande le format JSON-LD d'API Platform. Le `Content-Type` n'est ajouté que s'il y a un corps. Le `Authorization: Bearer ...` n'est ajouté que si on a un jeton. L'astuce `...(condition && { ... })` : si la condition est fausse, on étale `false`, ce qui n'ajoute rien.
3. **Le 401.** Quatre conditions doivent être vraies pour tenter un refresh : le statut est 401, on a le droit de rejouer (`retry`), on **avait** un jeton (un anonyme qui reçoit 401 n'a pas de session à rafraîchir), et ce n'est pas une route `/api/auth/` (un 401 sur le login veut dire « mauvais mot de passe », pas « jeton expiré »).
4. **Le rejeu.** Si le refresh réussit, on rappelle `api()` avec **`retry: false`**. Ce `false` est un garde-fou : si la requête rejouée reçoit encore 401, on ne boucle pas à l'infini.
5. **L'échec.** Si le refresh échoue, on oublie le jeton et on prévient le fournisseur d'authentification. Puis on continue : le `!response.ok` lève une `ApiError` 401, que la page affichera.
6. **Le 204.** `No Content` n'a pas de corps : `response.json()` planterait.

> [!NOTE]
> Le `as T` final est un **mensonge assumé** : TypeScript ne vérifie rien à l'exécution, il croit sur parole que l'API renvoie bien un `Order`. Pour un client léger qui parle à **notre** API, c'est acceptable. Une application plus exigeante validerait la réponse avec une bibliothèque de schémas (Zod, Valibot). C'est une bonne question d'entretien.

### 4.5 Morceau 4 : téléchargement protégé et conversion d'erreur

```ts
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
```

Le PDF des billets (Module 7) est protégé par le JWT. Un simple `<a href="/api/orders/.../tickets.pdf">` ne marcherait pas : un lien ne peut pas ajouter d'en-tête `Authorization`. Alors on télécharge le fichier avec `fetch`, on en fait un **blob** (un fichier binaire en mémoire), on crée une URL temporaire (`blob:...`) et on clique sur un lien invisible. `revokeObjectURL` libère la mémoire.

`toError` lit le corps de l'erreur en essayant plusieurs clés, parce que toutes les erreurs ne viennent pas d'API Platform : `detail` (Problem Details), `description` (format Hydra), `message` (Lexik renvoie `{"code":401,"message":"Invalid credentials."}`). Si le corps n'est pas du JSON (une page d'erreur HTML d'un proxy, par exemple), le `catch` construit une erreur avec le texte du statut.

### 4.6 Le fichier entier

Assemble les quatre morceaux dans `front/src/lib/api.ts`, en tête duquel le vrai fichier place ce commentaire qui résume tout :

```ts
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
```

L'ordre dans le fichier : commentaire, `Violation`, `ApiError`, `Collection`, `RefreshResult`, les trois `let`, `setAccessToken`, `onSessionExpired`, `refreshSession`, `Options`, `api`, `download`, `toError`. Compare avec `front/src/lib/api.ts` du dépôt de référence : ce doit être identique.

> [!DANS-LE-CODE]
> 120 lignes, zéro dépendance. Beaucoup de projets embarquent Axios et ses « intercepteurs » pour faire exactement cela. Savoir l'écrire à la main avec `fetch` prouve que tu comprends ce que font les intercepteurs.

## 5. L'authentification côté React

### 5.1 Les types

Fichier `front/src/lib/types.ts` (extrait) :

```ts
export type Role = 'ROLE_USER' | 'ROLE_ORGANIZER' | 'ROLE_ADMIN'

export type User = {
  id: string
  email: string
  firstName: string
  lastName: string
  organizationName: string | null
  roles: Role[]
}
```

D'où vient cet objet `user` ? De l'API. Au Module 3, tu as écrit `api/src/EventListener/JwtListener.php`, qui ajoute l'utilisateur à la réponse de connexion :

```php
    #[AsEventListener(event: Events::AUTHENTICATION_SUCCESS)]
    public function onAuthenticationSuccess(AuthenticationSuccessEvent $event): void
    {
        // ...
        $data = $event->getData();
        $data['user'] = [
            'id' => $user->getId()->toRfc4122(),
            'email' => $user->getEmail(),
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'organizationName' => $user->getOrganizationName(),
            'roles' => $user->getRoles(),
        ];
        $event->setData($data);
    }
```

Cet événement est déclenché à la connexion **et** au rafraîchissement. Donc `POST /api/auth/login` comme `POST /api/auth/refresh` renvoient `{ "token": "...", "user": {...} }` : le front affiche l'utilisateur sans requête supplémentaire vers `/api/me`. Une requête de moins à chaque chargement de page.

Le reste de `types.ts` décrit les événements (`EventSummary`, `EventDetail`, `TicketType`, `Venue`, `Category`, avec la table `CATEGORIES` des libellés français). Copie-le depuis le dépôt de référence : ce ne sont que des déclarations, calquées sur les groupes de sérialisation du Module 4.

### 5.2 Le contexte d'authentification

Fichier `front/src/lib/auth.tsx`. D'abord les types et le contexte :

```tsx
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
  login: (email: string, password: string) => Promise<User>
  register: (data: Registration) => Promise<User>
  logout: () => Promise<void>
}

const AuthContext = createContext<Auth | null>(null)
```

Un **contexte** React rend une valeur accessible à tous les composants descendants sans la passer de prop en prop. Ici, il expose l'utilisateur, un drapeau `ready`, un booléen `isOrganizer` et trois actions.

`ready` est essentiel. Au chargement de la page, on ne sait pas encore si l'utilisateur est connecté : le refresh silencieux est en cours. Si on affichait tout de suite « Connexion » dans l'en-tête puis « Déconnexion » une demi-seconde plus tard, ce serait le fameux **flash de déconnexion**. Pire : une route protégée redirigerait vers `/login` un utilisateur qui était bel et bien connecté. Avec `ready`, on attend.

### 5.3 Le piège StrictMode

Voici le passage le plus subtil du module :

```tsx
// Module-level: the restore runs ONCE per page load, even when React (StrictMode
// in dev) mounts the provider twice. Refresh tokens are single-use.
let restore: ReturnType<typeof refreshSession> | null = null
```

Et dans le fournisseur :

```tsx
  useEffect(() => {
    onSessionExpired(clear)
    // Page (re)load: the httpOnly cookie may still hold a valid refresh token.
    restore ??= refreshSession()
    restore
      .then((session) => session && start(session as Session))
      .finally(() => setReady(true))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])
```

**StrictMode** est un mode de développement de React (on l'active dans `main.tsx`). Il exécute volontairement certains codes deux fois : il monte chaque composant, le démonte, puis le remonte. But : te faire remarquer les effets qui ne savent pas se nettoyer. En production, il ne fait rien.

Avec un `useEffect(() => { refreshSession()... }, [])` naïf, que se passe-t-il en développement ?

```text
montage 1   → useEffect → POST /api/auth/refresh (cookie R1)  ─┐ en même temps
démontage                                                       │
montage 2   → useEffect → POST /api/auth/refresh (cookie R1)  ─┘
                         ↓
            le 1er consomme R1 et pose R2 ; le 2e présente R1 déjà consommé
            → détection de réutilisation → famille révoquée → déconnecté
```

« Mais `refreshSession()` a déjà un single flight ! » Oui, et dans beaucoup de cas il suffit : le deuxième appel arrive pendant que le premier est en vol et récupère la même promesse. Mais il y a une fenêtre où il ne suffit pas : si le premier refresh est **terminé** (le `finally` a remis `refreshing` à `null`) avant le deuxième montage. Et surtout, la **restauration** est une opération qui doit se faire **une fois par chargement de page**, point. On le dit explicitement avec une seconde variable de module, `restore`, qui **n'est jamais remise à `null`** : le deuxième montage réutilise la promesse du premier, quelle que soit sa date.

> [!ATTENTION]
> Ce bug n'existe qu'en développement (StrictMode) et seulement avec des refresh tokens à usage unique. C'est exactement le genre de bug qui fait perdre une journée : « Je me reconnecte, je recharge, je suis déconnecté. Une fois sur deux. » Si tu le vois, ouvre l'onglet Réseau des outils de développement et compte les `refresh`.

Une variable au niveau du module est-elle une mauvaise pratique ? Normalement, on préfère l'état React. Mais ici, l'information « la session a-t-elle déjà été restaurée pour ce chargement de page ? » appartient **à la page**, pas à un composant. Une variable de module a exactement cette durée de vie : elle naît au chargement du script et meurt au rechargement.

### 5.4 Le fournisseur complet

```tsx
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
    // ... (vu ci-dessus)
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

  return <AuthContext value={{ user, ready, isOrganizer, login, register, logout }}>{children}</AuthContext>
}

export function useAuth(): Auth {
  const auth = use(AuthContext)
  if (!auth) throw new Error('useAuth() outside <AuthProvider>')
  return auth
}
```

Points à retenir :

- **`start()`** range le jeton dans `api.ts` (pour les requêtes) **et** l'utilisateur dans l'état React (pour l'affichage). Deux mondes, deux rangements.
- **`clear()`** vide aussi le **cache** TanStack Query des clés qui commencent par `'me'` ou `'organizer'`. Sinon, si Alice se déconnecte et que Bob se connecte sur le même ordinateur, Bob verrait pendant un instant les billets d'Alice sortis du cache. Les données **personnelles** sont rangées sous des clés reconnaissables précisément pour pouvoir les effacer d'un coup. Les données publiques (le catalogue, clé `'events'`) restent : elles sont les mêmes pour tous.
- **`register()`** enchaîne inscription puis connexion : l'inscription (Module 3) ne renvoie pas de jeton.
- **`logout()`** appelle l'API (qui invalide le refresh token et efface le cookie) dans un `try` et nettoie dans le `finally` : même si l'appel échoue (réseau coupé), l'utilisateur est déconnecté localement.
- **`isOrganizer`** : un administrateur a aussi accès au back-office.
- **React 19** : `<AuthContext value={...}>` s'utilise directement comme fournisseur (plus besoin de `.Provider`), et `use(AuthContext)` remplace `useContext`.

> [!ATTENTION]
> `isOrganizer` sert à **l'affichage** (montrer le lien « Espace organisateur »), jamais à la sécurité. Un utilisateur peut modifier ce booléen dans les outils de développement en deux secondes. La vraie protection, ce sont les voters et `security:` côté API (Module 4). Si un client force l'accès au back-office, il verra une page… remplie d'erreurs 403.

### 5.5 Point de contrôle

À ce stade, `npm run typecheck` doit passer sans erreur (il n'y a pas encore de `main.tsx`, mais `lib/` est complet) :

```bash
cd D:\Projects\fety-tuto\front
npm run typecheck
```

Résultat attendu : aucune sortie, code de retour 0. Si TypeScript se plaint de `'ApiError' is declared but never used` dans `ui.tsx`, vérifie que `ErrorBox` l'utilise bien.

## 6. TanStack Query et le routage

### 6.1 Pourquoi une bibliothèque de « server state » ?

Distinguons deux sortes d'état :

- **L'état client** : ce qui n'existe que dans le navigateur (l'onglet sélectionné, le texte en cours de saisie). `useState` suffit.
- **L'état serveur** (*server state*) : une **copie** locale de données qui vivent sur le serveur (la liste des événements, une commande). Cette copie peut être périmée, elle doit être chargée, mise en cache, rafraîchie, partagée entre composants.

**TanStack Query** (anciennement React Query) gère l'état serveur. Tu lui donnes une **clé** et une **fonction de chargement** ; il s'occupe du reste : cache, déduplication (deux composants demandent la même clé → une seule requête), états `isPending`/`error`, rechargement en arrière-plan, nouvelles tentatives.

Le vocabulaire :

- **`queryKey`** : un tableau qui identifie la donnée, par exemple `['me', 'order', id]`. Deux composants avec la même clé partagent la même entrée de cache.
- **`staleTime`** : durée pendant laquelle une donnée est considérée **fraîche**. Tant qu'elle est fraîche, on ne la recharge pas. Après, elle est **périmée** (*stale*) : on l'affiche quand même, et on la recharge en arrière-plan à la prochaine occasion (remontage du composant, retour sur l'onglet).
- **`invalidateQueries`** : déclare périmées les entrées dont la clé **commence par** un préfixe. Celles qui sont affichées se rechargent aussitôt.
- **`useMutation`** : pour les actions qui **modifient** (POST, PUT…). Pas de cache, mais des états `isPending`/`error` et des rappels `onSuccess`/`onSettled`.

### 6.2 Le `QueryClient`

Dans `front/src/main.tsx` :

```tsx
const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      retry: (count, error) => !(error instanceof ApiError && error.status < 500) && count < 2,
    },
  },
})
```

- **`staleTime: 30_000`** : 30 secondes. Par défaut, TanStack Query considère tout comme périmé immédiatement (`0`), ce qui provoque beaucoup de rechargements quand on navigue. Pour un catalogue d'événements, 30 secondes de fraîcheur sont parfaitement acceptables. Les données critiques (la commande en cours de paiement) ont leur propre stratégie, on le verra.
- **`retry`** : par défaut, une requête en échec est retentée 3 fois. C'est utile pour une erreur réseau ou un 503 passager, **absurde** pour un 404 ou un 403 : le serveur ne changera pas d'avis. Notre règle : on ne retente **jamais** une `ApiError` de statut < 500 (erreurs client), et on retente au plus 2 fois les autres (erreurs serveur, réseau).

> [!ASTUCE]
> Sans ce réglage, une page sur un événement inexistant affiche le spinner pendant plusieurs secondes (trois tentatives avec délai croissant) avant le message d'erreur. C'est le genre de détail qu'on remarque en démo.

### 6.3 Les routes et `RequireAuth`

Toujours dans `main.tsx`, la garde des routes protégées :

```tsx
function RequireAuth({ organizer = false, children }: { organizer?: boolean; children: ReactNode }) {
  const { user, ready, isOrganizer } = useAuth()
  const location = useLocation()

  if (!ready) return <Spinner />
  if (!user) return <Navigate to="/login" replace state={{ from: location.pathname + location.search }} />
  if (organizer && !isOrganizer) return <Navigate to="/" replace />
  return children
}
```

Trois cas, dans cet ordre :

1. **Pas encore prêt** (refresh silencieux en cours) → spinner. C'est ici que `ready` évite la mauvaise redirection.
2. **Pas connecté** → redirection vers `/login`, en **mémorisant d'où l'on venait** dans l'état de navigation (`state.from`). Après connexion, on y retournera. `location.search` est inclus : la page de commande a des paramètres (`?payment=success`) qu'il ne faut pas perdre.
3. **Connecté mais pas organisateur** sur une route organisateur → retour à l'accueil.

`replace` remplace l'entrée courante de l'historique au lieu d'en ajouter une : le bouton « Précédent » ne ramène pas sur la page protégée qui redirigerait à nouveau (boucle).

Le rendu de l'application :

```tsx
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
              <Route path="*" element={<NotFound />} />
            </Route>
          </Routes>
        </BrowserRouter>
      </AuthProvider>
    </QueryClientProvider>
  </StrictMode>,
)
```

L'**ordre des fournisseurs** n'est pas arbitraire : `AuthProvider` appelle `useQueryClient()` (pour vider le cache à la déconnexion), il doit donc être **à l'intérieur** de `QueryClientProvider`.

`<Route element={<Layout />}>` sans `path` est une **route de mise en page** : toutes les routes enfants s'affichent dans l'`<Outlet />` du `Layout` (en-tête + pied de page communs).

`organizer/*` : l'étoile délègue tout ce qui suit `/organizer/` au composant `Organizer`, qui a ses propres `<Routes>`. Le back-office gère ses sous-routes lui-même.

### 6.4 Le lazy loading du back-office

```tsx
// The back-office (charts) is a separate chunk: customers never download it.
const Organizer = lazy(() => import('./pages/organizer/Organizer'))
```

`import()` avec des parenthèses est un **import dynamique** : Vite le voit et place `Organizer` et tout ce qu'il importe (Recharts, qui pèse lourd) dans un **chunk** séparé, un autre fichier JavaScript. `lazy()` dit à React de charger ce fichier au premier affichage du composant. Pendant le chargement, `<Suspense fallback={<Spinner />}>` affiche le spinner.

Résultat : un client qui achète un billet ne télécharge **jamais** Recharts. Pour vérifier, lance `npm run build` et regarde la sortie : tu verras un fichier `Organizer-xxxx.js` nettement plus gros que les autres.

> [!NOTE]
> `lazy()` exige un **export par défaut**. C'est pourquoi `pages/organizer/Organizer.tsx` fait `export default function Organizer()`, alors que tous les autres composants du projet utilisent des exports nommés.

### 6.5 Le `Layout`

Fichier `front/src/components/Layout.tsx` (extrait) :

```tsx
export function Layout() {
  const { user, isOrganizer, logout } = useAuth()
  const navigate = useNavigate()

  return (
    <div className="flex min-h-dvh flex-col">
      <header className="sticky top-0 z-20 bg-ink">
        // ...
          <nav className="flex flex-1 flex-wrap gap-1">
            <NavLink to="/" end className={navClass}>
              Événements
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
          </nav>
          {user ? (
            // ... bouton Déconnexion : logout().then(() => navigate('/'))
          ) : (
            // ... liens Connexion / Créer un compte
          )}
        // ...
      <main className="mx-auto w-full max-w-6xl flex-1 px-4 py-8">
        <Outlet />
      </main>
      // ...
```

`NavLink` est un `Link` qui sait s'il est **actif** : `className` peut être une fonction qui reçoit `{ isActive }` (voir `navClass` dans le fichier). L'attribut `end` sur le lien `/` évite qu'il soit actif sur toutes les pages (toutes les URL commencent par `/`).

### 6.6 Point de contrôle

Crée des composants vides provisoires pour les pages qui manquent encore (`export function Catalog() { return <p>Catalogue</p> }`, etc.), lance l'API (Module 1) puis le front :

```bash
cd D:\Projects\fety-tuto\api
docker compose up -d --wait
cd ..\front
npm run dev
```

Résultat attendu :

```text
  VITE v8.x  ready in 300 ms

  ➜  Local:   http://localhost:5173/
```

Ouvre `http://localhost:5173/me/tickets` sans être connecté : tu dois être redirigé vers `/login`. Ouvre `http://localhost:5173/api/events` : tu dois voir le JSON de l'API — preuve que le proxy fonctionne.

## 7. Le catalogue et la page événement

### 7.1 Les filtres dans l'URL

Fichier `front/src/pages/Catalog.tsx` (extrait) :

```tsx
const PER_PAGE = 9

export function Catalog() {
  // Filters live in the URL: shareable, and the back button works.
  const [params, setParams] = useSearchParams()
  const q = params.get('q') ?? ''
  const category = params.get('category') ?? ''
  const page = Number(params.get('page') ?? 1)
  const [search, setSearch] = useState(q)

  // Debounced search: one request when the user stops typing, not one per key.
  useEffect(() => {
    const timer = setTimeout(() => update({ q: search }), 300)
    return () => clearTimeout(timer)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [search])

  function update(changes: Record<string, string>) {
    setParams((current) => {
      const next = new URLSearchParams(current)
      for (const [key, value] of Object.entries(changes)) value ? next.set(key, value) : next.delete(key)
      if (!('page' in changes)) next.delete('page')
      return next
    }, { replace: true })
  }
  // ...
```

Décision de conception : **les filtres vivent dans l'URL** (`/?q=jazz&category=concert&page=2`), pas dans un `useState`. Avantages : l'URL se partage (« regarde ces concerts »), le rechargement conserve la recherche, le bouton Précédent fonctionne. La source de vérité est l'URL ; le composant la **lit**.

Seul le texte en cours de frappe (`search`) est dans un `useState`, parce qu'il change à chaque touche. Un **debounce** (anti-rebond) le recopie dans l'URL 300 ms après la dernière frappe : taper « festival » déclenche **une** requête, pas huit. Le mécanisme : chaque frappe relance l'effet, dont le nettoyage (`return () => clearTimeout(timer)`) annule le minuteur précédent.

`update()` a une règle discrète mais importante : **changer un filtre remet la page à 1** (`next.delete('page')`), sauf si c'est justement la page qu'on change. Sinon, en étant page 3 des concerts et en cliquant sur « Théâtre » (qui n'a qu'une page), on afficherait une page 3 vide.

### 7.2 La requête et `keepPreviousData`

```tsx
  const query = new URLSearchParams({ itemsPerPage: String(PER_PAGE), page: String(page) })
  if (q) query.set('q', q)
  if (category) query.set('category', category)

  const { data, isPending, error, isPlaceholderData } = useQuery({
    queryKey: ['events', query.toString()],
    queryFn: () => api<Collection<EventSummary>>(`/api/events?${query}`),
    placeholderData: keepPreviousData,
  })
```

La clé contient la chaîne de requête complète : chaque combinaison de filtres a sa propre entrée de cache. Revenir à la page 1 après la page 2 est **instantané** (cache).

`placeholderData: keepPreviousData` : quand la clé change (page suivante), au lieu d'afficher un spinner et de faire « sauter » la mise en page, TanStack Query **garde l'ancienne liste affichée** pendant le chargement de la nouvelle. `isPlaceholderData` vaut alors `true`, et le composant grise légèrement la grille :

```tsx
          <div className={`grid gap-6 sm:grid-cols-2 lg:grid-cols-3 ${isPlaceholderData ? 'opacity-60' : ''}`}>
```

Les paramètres `q` et `category` correspondent aux filtres `QueryParameter` que tu as écrits au Module 4 (recherche plein texte sur titre, salle, ville avec `OrFilter`). `itemsPerPage` est accepté parce que la pagination client est activée sur la ressource.

### 7.3 La page événement : du slug à l'identifiant

Les URL publiques utilisent le **slug** (`/e/festival-de-jazz-2026`), plus lisible et meilleur pour le référencement. Mais l'API identifie les événements par UUID. Fichier `front/src/pages/EventPage.tsx` :

```tsx
  const { data: event, isPending, error } = useQuery({
    queryKey: ['event', slug],
    queryFn: async () => {
      const found = await api<Collection<{ id: string }>>(`/api/events?slug=${encodeURIComponent(slug)}`)
      const id = found.member[0]?.id
      return id ? api<EventDetail>(`/api/events/${id}`) : null
    },
  })
```

Deux requêtes : la collection filtrée par slug (filtre exact du Module 4) pour trouver l'identifiant, puis le détail. Si aucun événement ne correspond, la fonction renvoie `null` et la page affiche « Cet événement n'existe pas ou n'est plus en vente ». `encodeURIComponent` protège contre un slug contenant des caractères spéciaux.

> [!NOTE]
> Deux requêtes là où une suffirait si l'API exposait `GET /api/events/by-slug/{slug}`. C'est un compromis : on a préféré ne pas ajouter d'opération à l'API pour le confort du front. Dans l'exercice 10.6, tu peux discuter l'autre choix.

La page n'affiche le sélecteur de billets que si l'événement est `published`. Sinon, elle explique pourquoi (annulé avec sa raison, ou billetterie fermée).

### 7.4 Le sélecteur de billets

Fichier `front/src/components/TicketPicker.tsx` :

```tsx
/**
 * Quantities per ticket type + optional promo code, then POST /api/orders.
 * Prices shown here are indicative: the server recomputes every amount.
 */
export function TicketPicker({ event }: { event: EventDetail }) {
  const { user } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const [quantities, setQuantities] = useState<Record<string, number>>({})
  const [promoCode, setPromoCode] = useState('')

  const lines = event.ticketTypes.filter((t) => (quantities[t.id] ?? 0) > 0)
  const total = lines.reduce((sum, t) => sum + t.priceCents * (quantities[t.id] ?? 0), 0)

  const order = useMutation({
    mutationFn: () =>
      api<Order>('/api/orders', {
        method: 'POST',
        json: {
          items: lines.map((t) => ({ ticketType: `/api/ticket_types/${t.id}`, quantity: quantities[t.id] })),
          ...(promoCode.trim() && { promoCode: promoCode.trim() }),
        },
      }),
    onSuccess: (created) => navigate(`/orders/${created.id}`),
  })
  // ...
```

Relis le commentaire : *les prix affichés ici sont indicatifs, le serveur recalcule chaque montant*. Le front envoie **uniquement** des intentions : un type de billet (par son **IRI**, `/api/ticket_types/{id}`, comme l'attend API Platform pour une relation) et une quantité. Il n'envoie **aucun prix**. L'`OrderPlacer` du Module 5 relit les prix en base, applique le code promo, réserve les places atomiquement. Si un petit malin modifie `priceCents` dans les outils de développement, il ne change que le total **affiché**.

Un client anonyme peut choisir ses billets. Au clic, s'il n'est pas connecté, on l'envoie sur `/login` en mémorisant la page :

```tsx
  function submit() {
    if (!user) {
      navigate('/login', { state: { from: location.pathname } })
      return
    }
    order.mutate()
  }
```

Le plus intéressant est la gestion des erreurs **422** :

```tsx
  // 422 errors point at "items[2].quantity": map them back to the ticket type.
  const error = order.error instanceof ApiError ? order.error : null
  const lineError = (id: string) => {
    const index = lines.findIndex((t) => t.id === id)
    return index < 0 ? undefined : error?.violations.find((v) => v.propertyPath.startsWith(`items[${index}]`))?.message
  }
```

Quand la validation échoue côté API (quantité au-delà du maximum par commande, par exemple), la violation désigne `items[1].quantity` : l'index dans le tableau **envoyé**. Or le tableau envoyé (`lines`) ne contient que les types dont la quantité est > 0, alors que l'écran affiche **tous** les types. `lineError` refait la correspondance : pour un type de billet affiché, quel était son index dans `lines` ? C'est un détail, mais c'est ce qui permet d'afficher l'erreur **sous la bonne ligne**.

Et un **409** (plus assez de places : le stock a été pris entre-temps, Module 5) n'a pas de violations : il tombe dans l'`ErrorBox` générale, avec le message de l'API.

```tsx
      {order.error && !(error && error.violations.length) && <ErrorBox error={order.error} />}
```

La quantité maximale proposée dans la liste déroulante est `Math.min(t.maxPerOrder ?? 10, t.remaining)`. Encore une fois, c'est du **confort** : le serveur vérifie de toute façon.

## 8. Le parcours commande → paiement → confirmation

C'est le scénario qu'un recruteur va jouer. Il traverse quatre modules de l'API. Rappelons-le :

```text
TicketPicker ── POST /api/orders ─────────────► commande "pending", places bloquées 15 min
     │                                              (Module 5)
     ▼
OrderPage ──── POST /api/orders/{id}/checkout ─► URL de paiement (Stripe ou démo)
     │                                              (Module 6)
     ▼  window.location.assign(url)
FakeCheckout ─ POST /api/orders/{id}/fake-payment ─► PaymentInbox ─► file Messenger
     │                                                                  │
     ▼  navigate(/orders/{id}?payment=success)                          ▼ worker
OrderPage ──── GET /api/orders/{id} toutes les 1,5 s ◄──── commande "paid", billets,
               tant que "pending"                          e-mail (Modules 6 et 7)
```

### 8.1 Les types de commande

Fichier `front/src/lib/orders.ts` (extrait) :

```ts
export type OrderStatus = 'pending' | 'paid' | 'cancelled' | 'expired' | 'refunded'
// ...
export const ORDER_STATUS: Record<OrderStatus, { label: string; tone: 'amber' | 'green' | 'slate' | 'red' }> = {
  pending: { label: 'En attente de paiement', tone: 'amber' },
  paid: { label: 'Payée', tone: 'green' },
  cancelled: { label: 'Annulée', tone: 'slate' },
  expired: { label: 'Expirée', tone: 'slate' },
  refunded: { label: 'Remboursée', tone: 'red' },
}
```

Les statuts sont les **places** du workflow `order` (Module 2). Le type `Record<OrderStatus, ...>` est une garantie : si tu ajoutes un statut à l'union sans l'ajouter à la table, TypeScript refuse de compiler. Le front ne peut pas « oublier » un statut.

### 8.2 La page de commande et le polling

Fichier `front/src/pages/OrderPage.tsx` :

```tsx
export function OrderPage() {
  const { id = '' } = useParams()
  const [params] = useSearchParams()
  const queryClient = useQueryClient()
  const returnedFromPayment = params.get('payment') === 'success'

  const { data: order, isPending, error } = useQuery({
    queryKey: ['me', 'order', id],
    queryFn: () => api<Order>(`/api/orders/${id}`),
    // Payment is confirmed by the worker (webhook -> queue): poll until it lands.
    refetchInterval: (q) => (returnedFromPayment && q.state.data?.status === 'pending' ? 1500 : false),
  })
```

Le **polling** (interrogation périodique) est une option de `useQuery` : **`refetchInterval`**. On peut lui donner un nombre (toujours interroger) ou, comme ici, une **fonction** qui décide à chaque fois. Notre règle : on interroge toutes les 1,5 seconde **seulement si** on revient du paiement (`?payment=success`) **et** que la commande est encore `pending`. Dès que le worker a fait passer la commande à `paid`, la fonction renvoie `false` et le polling s'arrête tout seul.

Pourquoi ne pas interroger tout le temps ? Une commande `pending` sur laquelle on n'a pas encore payé n'a aucune raison de changer d'elle-même (sauf expiration, gérée autrement). Interroger dans le vide, c'est charger le serveur pour rien. Le polling est **ciblé** sur le moment où l'on sait qu'un changement asynchrone arrive.

> [!NOTE]
> Alternatives au polling : **WebSocket** ou **Server-Sent Events** (le serveur pousse l'info), par exemple avec **Mercure**, que FrankenPHP intègre. C'est plus réactif, mais c'est une infrastructure en plus. Pour une attente de quelques secondes, le polling est le bon outil : simple, robuste, sans état côté serveur. Savoir dire *pourquoi* on n'a pas pris Mercure est un bon point en entretien.

Pendant l'attente, la page rassure le client :

```tsx
      {order.status === 'pending' && returnedFromPayment && (
        <div className="flex items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
          <span className="size-4 animate-spin rounded-full border-2 border-amber-300 border-t-amber-700" />
          Paiement reçu, confirmation en cours…
        </div>
      )}
```

Et si le worker ne tourne pas ? Le message reste affiché indéfiniment. C'est l'erreur n°1 en développement : **lance le worker** (Module 5). Au Module 11, tu verras qu'en production, il tourne dans le même conteneur que l'API.

### 8.3 Les mutations : payer, annuler, télécharger

```tsx
  const refresh = (updated: Order) => {
    queryClient.setQueryData(['me', 'order', id], updated)
    queryClient.invalidateQueries({ queryKey: ['me'] })
  }

  const checkout = useMutation({
    mutationFn: () => api<{ url: string }>(`/api/orders/${id}/checkout`, { method: 'POST' }),
    onSuccess: ({ url }) => {
      // Stripe (or the demo page) lives on another URL: full navigation.
      window.location.assign(url)
    },
  })
  const cancel = useMutation({ mutationFn: () => api<Order>(`/api/orders/${id}/cancel`, { method: 'POST' }), onSuccess: refresh })
  const pdf = useMutation({ mutationFn: (o: Order) => download(`/api/orders/${o.id}/tickets.pdf`, `billets-${o.reference}.pdf`) })
```

Trois techniques de mise à jour du cache, à bien distinguer :

1. **`setQueryData`** : on **écrit directement** dans le cache. L'annulation renvoie la commande à jour ; plutôt que de la recharger, on la range. Affichage immédiat, zéro requête.
2. **`invalidateQueries({ queryKey: ['me'] })`** : on déclare périmé **tout ce qui commence par `'me'`** : la liste des commandes (`['me', 'orders']`), les billets (`['me', 'tickets']`)… Ils se rechargeront la prochaine fois qu'ils seront affichés. C'est là que le choix des clés paie : un préfixe commun pour « mes données » permet de tout invalider d'un coup.
3. **Navigation complète** (`window.location.assign`) pour aller payer : Stripe Checkout est sur un autre domaine, on quitte l'application. Avec le paiement de démo, l'URL renvoyée par l'API pointe vers `FRONT_URL/fake-checkout/...` : on recharge notre propre application. C'est ce qu'il faut : le code est le même pour les deux fournisseurs, le front ne sait pas lequel est actif.

D'où vient cette URL ? De `api/src/Payment/Gateway/FakeGateway.php` (Module 6) :

```php
    public function startCheckout(Order $order, string $successUrl, string $cancelUrl): CheckoutRedirect
    {
        $reference = 'fake_cs_'.bin2hex(random_bytes(8));

        return new CheckoutRedirect('fake', $reference, \sprintf(
            '%s/fake-checkout/%s?order=%s',
            rtrim($this->frontUrl, '/'),
            $reference,
            $order->getId(),
        ));
    }
```

D'où l'importance de la variable `FRONT_URL` côté API : en local `http://localhost:5173`, en production l'URL Vercel (Module 11). Une mauvaise valeur, et le bouton « Payer » envoie le client vers une page inexistante.

### 8.4 Le compte à rebours

La commande bloque les places 15 minutes (Module 5). La page l'affiche :

```tsx
function Countdown({ until, onExpired }: { until: string; onExpired: () => void }) {
  const [now, setNow] = useState(Date.now())
  const left = Math.max(0, new Date(until).getTime() - now)

  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(timer)
  }, [])

  useEffect(() => {
    // The scheduler expires the order server-side (every minute): refetch a bit later.
    if (left === 0) {
      const timer = setTimeout(onExpired, 5000)
      return () => clearTimeout(timer)
    }
  }, [left === 0]) // eslint-disable-line react-hooks/exhaustive-deps
  // ...
```

Le compte à rebours est **un affichage**. Ce n'est pas lui qui expire la commande : c'est le **Scheduler** côté serveur (Module 5), qui passe toutes les minutes. Quand le compteur atteint zéro, on attend 5 secondes puis on invalide la commande pour la recharger (`onExpired`). Si le Scheduler n'est pas encore passé, la commande est toujours `pending` ; le texte « Délai de paiement dépassé : les places vont être remises en vente » reste juste.

Le second effet dépend de `left === 0` (un booléen) et non de `left` : il ne se relance qu'au **passage** à zéro, pas à chaque seconde.

> [!ASTUCE]
> `new Date(until)` lit une date ISO avec fuseau (`2026-03-14T20:15:00+00:00`). L'horloge du navigateur peut être décalée de quelques secondes ou minutes par rapport au serveur. Pour un compte à rebours indicatif, ce n'est pas grave. Pour une vente aux enchères, on calculerait le décalage à partir de l'en-tête `Date` de la réponse.

### 8.5 La page de paiement de démo

Fichier `front/src/pages/FakeCheckout.tsx` :

```tsx
/**
 * Stand-in for Stripe Checkout (PAYMENT_PROVIDER=fake). "Pay" calls
 * /fake-payment, which feeds the SAME inbox as a real webhook: the order
 * becomes "paid" asynchronously, through the worker.
 */
export function FakeCheckout() {
  const { session = '' } = useParams()
  const [params] = useSearchParams()
  const orderId = params.get('order') ?? ''
  const navigate = useNavigate()

  const { data: order, isPending, error } = useQuery({
    queryKey: ['me', 'order', orderId],
    queryFn: () => api<Order>(`/api/orders/${orderId}`),
  })

  const pay = useMutation({
    mutationFn: () => api(`/api/orders/${orderId}/fake-payment`, { method: 'POST' }),
    onSuccess: () => navigate(`/orders/${orderId}?payment=success`, { replace: true }),
  })
  // ...
```

Cette page imite Stripe Checkout pour que la démo soit jouable **sans compte Stripe**. Le point clé est dans le commentaire : `/fake-payment` alimente **la même boîte de réception** (`PaymentInbox`, Module 6) qu'un vrai webhook. Le paiement de démo emprunte donc exactement le même chemin asynchrone que le vrai : inbox → message Messenger → worker → transition `pay` → billets → e-mail. Ce n'est pas un raccourci qui contourne la logique : c'est la logique, alimentée par une autre source.

Note la clé de cache : `['me', 'order', orderId]`, **la même** que dans `OrderPage`. Quand on revient sur la page de commande, la donnée est déjà en cache : affichage immédiat, puis polling.

`replace: true` dans la navigation : la page de paiement est retirée de l'historique. Un clic sur « Précédent » depuis la commande payée ne ramène pas sur une page qui propose de payer à nouveau.

> [!ATTENTION]
> Le vrai fichier contient ce commentaire : `{/* Deliberately no card fields: this demo never asks for payment details. */}`. C'est volontaire et important. Une page de démo qui afficherait des champs « numéro de carte » ressemblerait à un formulaire d'hameçonnage. Une démo publique ne demande **jamais** de données de paiement.

### 8.6 Mes billets

Fichier `front/src/pages/MyTickets.tsx` : deux onglets (billets / commandes), chacun avec sa requête.

```tsx
function Tickets() {
  const { data, isPending, error } = useQuery({
    queryKey: ['me', 'tickets'],
    queryFn: () => api<Collection<Ticket>>('/api/me/tickets?itemsPerPage=100'),
  })
  // ...
```

Les deux composants `Tickets` et `Orders` ne sont montés que quand leur onglet est actif : la requête de l'onglet « Commandes » ne part qu'au premier clic. Puis le cache la garde : revenir sur l'onglet est instantané.

### 8.7 Les pages de connexion

Fichier `front/src/pages/AuthPages.tsx`. Le hook de redirection après connexion :

```tsx
function useRedirectAfterAuth() {
  const navigate = useNavigate()
  const from = (useLocation().state as { from?: string } | null)?.from
  return (organizer: boolean) => navigate(from ?? (organizer ? '/organizer' : '/'), { replace: true })
}
```

Il relit le `state.from` déposé par `RequireAuth` (ou par `TicketPicker`). S'il n'y en a pas, l'organisateur va vers son espace et le client vers le catalogue.

Le formulaire de connexion traduit le 401 en un message clair :

```tsx
    } catch (err) {
      setError(err instanceof ApiError && err.status === 401 ? new ApiError(401, 'E-mail ou mot de passe incorrect.') : err)
    }
```

Pourquoi ? Lexik renvoie `Invalid credentials.` en anglais. Et surtout, on ne dit **jamais** si c'est l'e-mail ou le mot de passe qui est faux : ce serait révéler quels e-mails ont un compte (**énumération de comptes**).

Les **boutons de comptes de démo** (« Client », « Organisateur ») connectent en un clic avec `demo1234`. C'est un détail de portfolio qui change tout : un recruteur pressé ne crée pas de compte.

L'inscription affiche les erreurs 422 sous chaque champ avec `fieldError` :

```tsx
  const fieldError = (path: string) => (error instanceof ApiError ? error.fieldError(path) : undefined)
```

Si l'e-mail est déjà pris, la contrainte `UniqueEntity` (Module 3) renvoie une violation sur `email`, qui s'affiche sous le bon champ. Le rate limiter d'inscription (Module 3) renvoie un 429 sans violations, affiché dans l'`ErrorBox`.

### 8.8 Point de contrôle : le parcours complet

API démarrée **avec le worker**, fixtures chargées (Module 2), front lancé :

```bash
cd D:\Projects\fety-tuto\api
docker compose exec php bin/console messenger:consume async scheduler_default -vv
```

Dans le navigateur :

1. Catalogue → un événement publié → 2 billets → « Se connecter pour réserver ».
2. Bouton « Client » → retour sur la page de l'événement → « Réserver ».
3. Page de commande : compte à rebours de 15 min → « Payer ».
4. Page de démo → « Payer » → retour sur la commande : « Paiement reçu, confirmation en cours… ».
5. Dans le terminal du worker, tu vois passer le message ; la page bascule sur « Payée » en 1 à 3 secondes.
6. « Télécharger les billets (PDF) » → un PDF avec QR codes (Module 7). Mailpit (`http://localhost:8025`) contient l'e-mail.

Résultat attendu dans le terminal du worker (extrait) :

```text
[messenger] Received message App\Message\ProcessPaymentEvent
[messenger] Message App\Message\ProcessPaymentEvent handled by App\MessageHandler\ProcessPaymentEventHandler::__invoke
[messenger] Received message App\Message\SendOrderConfirmation
...
```

> [!NOTE]
> Le format exact des lignes dépend de la version de Symfony. L'important est de voir `ProcessPaymentEvent` (Module 6) puis `SendOrderConfirmation` (Module 7) reçus et traités, et la page basculer.

## 9. Le back-office organisateur

### 9.1 La structure

Fichier `front/src/pages/organizer/Organizer.tsx` :

```tsx
export default function Organizer() {
  return (
    <Routes>
      <Route index element={<Home />} />
      <Route path="events/:id" element={<EventDashboard />} />
    </Routes>
  )
}
```

`Home` affiche la synthèse (`Overview`, alimentée par `GET /api/organizer/stats`) et la liste des événements de l'organisateur (`GET /api/organizer/events`). Les deux requêtes ont des clés sous le préfixe `'organizer'` : à la déconnexion, `clear()` les efface.

Les types sont dans `front/src/lib/stats.ts`, calqués sur les **read models** du Module 8 (`EventStats`, `OrganizerDashboard`). Le composant `Stat` (`pages/organizer/Stat.tsx`) est une simple carte « libellé + valeur + indice ».

Dans la synthèse, une subtilité métier : le chiffre d'affaires est **par devise**. On ne peut pas additionner des euros et des ariary.

```tsx
  const eur = data.revenue.find((r) => r.currency === 'EUR') ?? data.revenue[0]
```

On met en avant l'euro (ou la première devise) et on liste les autres en dessous.

Les barres de remplissage des prochains événements sont du **CSS pur** : une `div` dont la largeur est `fillRate × 100 %`. Pas besoin d'une bibliothèque de graphiques pour une jauge.

### 9.2 Le tableau de bord d'un événement

Fichier `front/src/pages/organizer/EventDashboard.tsx` :

```tsx
// One hue for single-series charts; brand-600 keeps >= 3:1 against the white card.
const MARK = '#ea580c'
const AXIS = { fontSize: 12, fill: '#64748b' }

export function EventDashboard() {
  const { id = '' } = useParams()
  const { data, isPending, error } = useQuery({
    queryKey: ['organizer', 'event-stats', id],
    queryFn: () => api<EventStats>(`/api/organizer/events/${id}/stats`),
    // Attendance is live during the event (sales come from the server cache anyway).
    refetchInterval: 10_000,
  })
```

Ici, polling **permanent** toutes les 10 secondes. Pourquoi est-ce raisonnable, alors qu'on l'a évité pour la commande ? Relis le commentaire et souviens-toi du Module 8 : les chiffres de **ventes** sont servis par le **cache taggé** côté serveur (invalidé après chaque commande), donc les interroger souvent coûte presque rien ; les chiffres d'**entrées** sont calculés en direct, et le jour de l'événement, l'organisateur veut voir les entrées défiler. Un écran de contrôle d'accès est par nature un écran « live ».

> [!ASTUCE]
> TanStack Query suspend par défaut le `refetchInterval` quand l'onglet est en arrière-plan (`refetchIntervalInBackground: false`). Un organisateur qui laisse 20 onglets ouverts ne bombarde pas l'API.

### 9.3 Recharts : un graphique honnête

**Recharts** est une bibliothèque de graphiques pour React : on décrit le graphique avec des composants (`<BarChart>`, `<XAxis>`, `<Bar>`…). Le graphique des ventes par jour :

```tsx
function DailySales({ stats }: { stats: EventStats }) {
  // One measure at a time (never two y-axes): the toggle switches the series.
  const [measure, setMeasure] = useState<'tickets' | 'revenue'>('tickets')
  const rows = stats.sales.salesByDay.map((d) => ({
    ...d,
    label: new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short' }).format(new Date(`${d.date}T12:00:00`)),
    value: measure === 'tickets' ? d.tickets : d.revenueCents / 100,
  }))
  const format = (v: number) => (measure === 'tickets' ? `${v} billet(s)` : money(v * 100, stats.currency))
  // ...
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={rows} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
                <CartesianGrid vertical={false} stroke="#e2e8f0" />
                <XAxis dataKey="label" tick={AXIS} tickLine={false} axisLine={{ stroke: '#cbd5e1' }} />
                <YAxis tick={AXIS} tickLine={false} axisLine={false} allowDecimals={false} width={56} />
                <Tooltip cursor={{ fill: '#f1f5f9' }} formatter={(v) => [format(Number(v)), measure === 'tickets' ? 'Billets' : 'CA']} />
                <Bar dataKey="value" fill={MARK} radius={[4, 4, 0, 0]} maxBarSize={36} />
              </BarChart>
            </ResponsiveContainer>
```

Les choix de visualisation sont aussi importants que le code :

- **Une seule mesure à la fois.** Billets *ou* chiffre d'affaires, avec un sélecteur. Jamais deux axes Y sur le même graphique : le lecteur compare des hauteurs qui n'ont pas la même échelle et tire de fausses conclusions.
- **Des barres pour des quantités par jour** (des catégories discrètes), pas une courbe qui suggérerait une continuité entre les jours.
- **Une seule couleur**, celle de la marque, contrastée sur fond blanc (le commentaire le précise : au moins 3:1, seuil d'accessibilité pour les éléments graphiques).
- **`allowDecimals={false}`** : on ne vend pas 2,5 billets.
- **`new Date(\`${d.date}T12:00:00\`)`** : `d.date` est une date sans heure (`2026-03-14`) produite par le SQL du Module 8 dans le fuseau de l'événement. `new Date('2026-03-14')` serait interprété à **minuit UTC**, et dans un fuseau négatif (Amériques) cela deviendrait le 13 mars. Midi met à l'abri de tous les décalages.
- **`ResponsiveContainer`** adapte le graphique à la taille de son parent. Le parent doit avoir une **hauteur** (`h-64`), sinon le graphique fait 0 pixel de haut — un piège classique.

Et sous le graphique, un tableau repliable :

```tsx
          <details className="mt-3 text-sm">
            <summary className="cursor-pointer text-slate-500">Voir le tableau</summary>
            // ... tableau Jour / Commandes / Billets / CA
          </details>
```

C'est de l'**accessibilité** : un lecteur d'écran ne sait pas lire un graphique SVG, mais il sait lire un tableau. Et c'est utile à tout le monde : on veut parfois le chiffre exact.

Le remplissage par type de billet n'utilise pas Recharts mais deux barres CSS sur la même piste : vendus (couleur pleine) puis en attente de paiement (couleur claire), avec les chiffres exacts en texte. Les **places en attente** (`held`) sont celles des commandes `pending` : elles ne sont ni vendues ni disponibles. Les montrer distinctement évite à l'organisateur de croire à une erreur de comptage.

### 9.4 Le scanner de billets

À droite des entrées, le contrôle d'accès :

```tsx
type ScanResponse = { result: string; message: string; ticket: { holderName: string | null; ticketType: string; usedAt: string | null } | null }

/** Door control: type the code, or use a USB/Bluetooth scanner (it types + Enter). */
function Scanner({ eventId }: { eventId: string }) {
  const [code, setCode] = useState('')
  const queryClient = useQueryClient()

  const scan = useMutation({
    mutationFn: (value: string) => api<ScanResponse>(`/api/events/${eventId}/scan`, { method: 'POST', json: { code: value } }),
    onSettled: () => {
      setCode('')
      queryClient.invalidateQueries({ queryKey: ['organizer', 'event-stats', eventId] })
    },
  })
  // ...
  // Refusals (409 / 422 / 404) carry the same JSON body as a success.
  const refused = scan.error instanceof ApiError ? scan.error : null
  const admitted = scan.data
```

Une astuce matérielle : une **douchette** (lecteur de codes-barres/QR USB ou Bluetooth) se comporte comme un **clavier** : elle tape le code puis appuie sur Entrée. Un simple formulaire avec `autoFocus` suffit donc à faire un poste de contrôle. Pas besoin d'accès caméra.

`onSettled` (et non `onSuccess`) : que le billet soit accepté ou refusé, on vide le champ pour le suivant et on invalide les statistiques pour que le compteur d'entrées se mette à jour sans attendre les 10 secondes.

Côté API (Module 7), `TicketRepository::admit()` fait l'admission **atomiquement** : deux portes qui scannent le même billet au même instant ne peuvent pas l'admettre deux fois. Un refus est une réponse HTTP d'erreur (409 déjà utilisé, 404 inconnu, 422 mauvais événement) dont le message s'affiche en rouge. Le front n'a aucune logique : il affiche le verdict du serveur.

## 10. Tester ce qu'on a construit

Le dépôt de référence n'a pas de tests automatisés pour le front : c'est un **client léger**, et toute la logique (prix, stock, statuts, droits) est testée côté API (Module 9). Le filet de sécurité du front est le **typage strict** et le **build**. Voici la routine de vérification.

### 10.1 Vérification des types et build

```bash
cd D:\Projects\fety-tuto\front
npm run build
```

Résultat attendu (les tailles varient) :

```text
vite v8.x building for production...
✓ 1xx modules transformed.
dist/index.html                     0.6 kB
dist/assets/index-xxxx.css         2x kB
dist/assets/Organizer-xxxx.js     3xx kB   ← Recharts, chargé à la demande
dist/assets/index-xxxx.js         2xx kB
✓ built in 2s
```

Si tu ne vois pas de fichier `Organizer-*.js` séparé, ton `lazy()` ne fonctionne pas : vérifie qu'aucun autre fichier n'importe `Organizer` **statiquement** (un seul `import { EVENT_STATUS } from './pages/organizer/Organizer'` depuis une page client suffirait à tout ramener dans le paquet principal).

`npm run preview` sert le dossier `dist/` pour vérifier le build. Attention : le proxy n'est configuré que pour `server`, pas pour `preview` ; les appels `/api` y échoueront. C'est normal.

### 10.2 Scénarios manuels à rejouer

| Scénario | Ce qu'on vérifie | Attendu |
|---|---|---|
| Recharger une page connectée | Restauration par cookie | Toujours connecté, pas de flash |
| Onglet Réseau, rechargement | StrictMode | **Un seul** `POST /api/auth/refresh` |
| Attendre 16 min puis cliquer | Refresh + rejeu | Ça marche, un `refresh` puis la requête rejouée |
| `/organizer` en client | Garde de route | Redirection vers `/` |
| Paiement de démo, worker arrêté | Polling | « Confirmation en cours… » indéfiniment |
| Relancer le worker | Polling | Bascule sur « Payée » sans recharger |
| Déconnexion puis autre compte | Nettoyage du cache | Aucune donnée du compte précédent |
| Scanner deux fois le même code | Admission atomique | 2e scan refusé en rouge |

> [!ASTUCE]
> Pour tester l'expiration sans attendre 15 minutes, ouvre les outils de développement, onglet Console, et ne fais rien… ou plus simplement : réduis temporairement `token_ttl` à 60 secondes dans `api/config/packages/lexik_jwt_authentication.yaml` de **ton** dépôt `fety-tuto` (et le `ttl` du cookie en conséquence), puis remets les valeurs.

### 10.3 Les erreurs fréquentes

- **`Failed to fetch` / 502 sur `/api/...`** : l'API n'est pas démarrée, ou pas sur le port 8000. Vérifie `docker compose ps` dans `api/`.
- **Déconnecté à chaque rechargement** : le cookie n'est pas stocké. Causes : tu n'es pas sur `localhost` (cookie `Secure`), ou tu appelles l'API directement sur `localhost:8000` au lieu de passer par le proxy (URL absolue dans le code).
- **Déconnecté une fois sur deux en dev** : double refresh (StrictMode ou rafale de 401). Relis 4.3 et 5.3.
- **Le graphique ne s'affiche pas** : le parent de `ResponsiveContainer` n'a pas de hauteur.
- **`Type 'undefined' is not assignable...`** : c'est `noUncheckedIndexedAccess`. Traite le cas vide (`?.`, `??`).
- **La commande reste « en attente »** : le worker ne tourne pas.

## Ce qu'un recruteur peut te demander

1. **« Où stockes-tu le JWT, et pourquoi ? »** — En mémoire (variable de module). Pas dans `localStorage`, lisible par tout script injecté. La persistance passe par un refresh token en cookie httpOnly, Secure, SameSite=Lax, limité à `/api/auth`. Au rechargement, un `POST /api/auth/refresh` silencieux restaure la session.
2. **« Que se passe-t-il si dix requêtes reçoivent un 401 en même temps ? »** — Elles partagent une seule promesse de refresh (single flight, `refreshing ??= fetch(...)`), puis chacune est rejouée une fois avec le nouveau jeton. Indispensable parce que nos refresh tokens sont à usage unique avec détection de réutilisation.
3. **« Pourquoi pas de CORS ? »** — Le front et l'API sont servis depuis la même origine : proxy Vite en développement, rewrite Vercel en production. Pas de requêtes préliminaires, et le cookie fonctionne en `SameSite=Lax`.
4. **« Qu'apporte TanStack Query par rapport à `useEffect` + `fetch` ? »** — Le cache par clé, la déduplication, les états de chargement/erreur, l'invalidation par préfixe, `keepPreviousData` pour la pagination, le polling conditionnel, les retries réglables. On a choisi des clés préfixées `me`/`organizer` pour tout vider à la déconnexion.
5. **« Comment le front sait-il que le paiement est confirmé ? »** — Il ne le sait pas tout de suite : la confirmation est asynchrone (webhook → inbox → Messenger → worker). La page de commande interroge toutes les 1,5 s tant que la commande est `pending` et qu'on revient du paiement, puis s'arrête. Mercure (SSE) serait une alternative plus réactive mais plus lourde.
6. **« Un utilisateur peut-il modifier le prix dans le navigateur ? »** — Il peut modifier l'affichage, pas le prix payé : le front n'envoie que des types de billets et des quantités. Le serveur recalcule tout.
7. **« Comment as-tu réduit le poids du bundle ? »** — Lazy loading du back-office (`lazy(() => import(...))`) : Recharts n'est téléchargé que par les organisateurs. Et peu de dépendances : `fetch` à la place d'Axios, pas de gestionnaire d'état global.
8. **« Qu'est-ce que StrictMode t'a appris ? »** — Qu'un effet peut s'exécuter deux fois. La restauration de session doit être idempotente par chargement de page : on garde sa promesse dans une variable de module.

## Résumé du module

- Le front est un **client léger** : il affiche et envoie des intentions ; l'API décide de tout (prix, stock, statut, droits).
- Le **proxy Vite** donne une seule origine au navigateur : pas de CORS, cookie de refresh fonctionnel, URL relatives partout.
- Le **JWT vit en mémoire** ; le **refresh token** dans un cookie httpOnly limité à `/api/auth`. Au rechargement, refresh silencieux.
- Le **single flight** (`refreshing ??= ...`) garantit un seul refresh pour N requêtes en 401 ; le rejeu se fait une fois (`retry: false`).
- La **restauration de session** est mémorisée au niveau du module (`restore ??= ...`) pour survivre au double montage de **StrictMode**.
- **TanStack Query** : `staleTime` de 30 s, pas de retry sur les erreurs 4xx, clés préfixées (`me`, `organizer`, `events`) pour invalider et nettoyer par groupe.
- **`RequireAuth`** attend `ready`, mémorise `from`, filtre les organisateurs — pour l'ergonomie ; la sécurité est côté API.
- Le parcours **commande → paiement démo → polling** suit exactement le chemin asynchrone réel ; `refetchInterval` conditionnel arrête l'interrogation dès que la commande est payée.
- Le **back-office** est chargé à la demande, rafraîchi toutes les 10 s, avec des graphiques **honnêtes** (une mesure, une couleur, tableau accessible).
- **Tailwind 4** : `@theme` pour les jetons, `@utility` pour un mini design system composable.

## Mémo des commandes

| Commande | Rôle |
|---|---|
| `npm install` | Installer les dépendances (depuis `front/`) |
| `npm run dev` | Serveur de développement sur `http://localhost:5173`, proxy `/api` |
| `API_URL=http://... npm run dev` | Proxifier vers une autre API (shell bash) |
| `npm run typecheck` | Vérifier les types sans build |
| `npm run build` | Types + build de production dans `dist/` |
| `npm run preview` | Servir `dist/` localement (sans proxy) |
| `docker compose exec php bin/console messenger:consume async scheduler_default -vv` | Worker (depuis `api/`), indispensable au paiement |

## Exercices

### Exercice 10.1 — Compter les refresh ⭐

**Objectif** : constater le single flight et la protection StrictMode.

**Consignes** :
1. Branche `git switch -c exo/10-1` dans `fety-tuto`.
2. Connecte-toi, ouvre les outils de développement (onglet Réseau, filtre `refresh`), recharge la page trois fois.
3. Dans `auth.tsx`, remplace `restore ??= refreshSession()` par un appel direct `const restore = refreshSession()` dans l'effet. Recharge plusieurs fois.
4. Note ce que tu observes, puis annule la modification.

**Vérification** : tu sais expliquer pourquoi tu vois un ou deux `refresh`, et ce qui se passe ensuite.

### Exercice 10.2 — Un badge « Complet » dans le sélecteur ⭐

**Objectif** : manipuler les types et les composants d'interface.

**Consignes** :
1. Dans `TicketPicker`, si **tous** les types de billets sont indisponibles, remplace la liste par un message « Cet événement est complet » et masque le bouton.
2. Utilise la propriété `soldOut` de l'événement plutôt que de recalculer.

**Vérification** : `npm run typecheck` passe ; un événement complet des fixtures (ou un dont tu as vendu tous les billets) affiche le message.

### Exercice 10.3 — Arrêter le polling au bout de 30 secondes ⭐⭐

**Objectif** : maîtriser `refetchInterval` et prévoir le cas où le worker est en panne.

**Consignes** :
1. Dans `OrderPage`, après 30 secondes de polling sans changement, arrête d'interroger.
2. Affiche alors : « La confirmation prend plus de temps que prévu. Vous recevrez un e-mail ; vous pouvez actualiser cette page. » avec un bouton « Actualiser ».

**Indice** : `q.state.dataUpdateCount` ou une date de début mémorisée dans un `useState` initialisé une seule fois.

**Vérification** : worker arrêté, le message apparaît après 30 s et l'onglet Réseau ne montre plus de requêtes ; relance le worker puis clique « Actualiser » : la commande est payée.

### Exercice 10.4 — Un hook `useOrder` ⭐⭐

**Objectif** : factoriser une requête partagée.

**Consignes** :
1. `OrderPage` et `FakeCheckout` construisent la même requête (`['me', 'order', id]`). Crée `front/src/lib/useOrder.ts` qui exporte `useOrder(id, options?)`.
2. Utilise-le dans les deux pages.

**Vérification** : comportement identique, une seule définition de la clé de cache.

### Exercice 10.5 — Annulation optimiste ⭐⭐

**Objectif** : comprendre les mises à jour optimistes et leur retour arrière.

**Consignes** :
1. Rends l'annulation **optimiste** : la commande s'affiche « Annulée » **avant** la réponse du serveur.
2. Si le serveur refuse (par exemple, la commande vient d'être payée), restaure l'ancien état et affiche l'erreur.
3. Explique en deux phrases pourquoi on ne ferait **pas** cela pour le paiement.

**Indice** : `onMutate` (sauvegarder et écrire), `onError` (restaurer), `onSettled` (invalider).

**Vérification** : en coupant l'API (`docker compose stop php`), l'annulation s'affiche puis revient à « En attente » avec un message d'erreur.

### Exercice 10.6 — Le slug en une requête ⭐⭐

**Objectif** : peser un compromis front/API.

**Consignes** :
1. Liste les avantages et inconvénients de la double requête actuelle de `EventPage`.
2. Propose une alternative côté API (opération supplémentaire, ou identifiant d'IRI basé sur le slug) et ses conséquences (cache HTTP, IRI, Module 4).
3. Bonus : implémente la solution la plus simple dans ton `fety-tuto`.

**Vérification** : un paragraphe argumenté ; si bonus, `/e/{slug}` ne fait plus qu'une requête dans l'onglet Réseau.

### Exercice 10.7 — Un graphique des ventes cumulées ⭐⭐

**Objectif** : utiliser Recharts en respectant les règles de visualisation.

**Consignes** :
1. Ajoute au sélecteur de `DailySales` une troisième mesure « Cumul » : billets vendus cumulés jour après jour.
2. Pour cette mesure, utilise une **courbe** (`LineChart` / `Line`) : un cumul est une évolution continue.
3. Le tableau accessible doit montrer la colonne de cumul.

**Vérification** : le cumul du dernier jour est égal à `summary.sold` (aux billets remboursés près — explique l'éventuel écart).

### Exercice 10.8 — Mini-projet : la page « Mes événements » de l'organisateur ⭐⭐⭐

**Objectif** : construire un écran complet de bout en bout avec mutations et invalidation.

**Consignes** :
1. Dans le back-office, ajoute à chaque ligne de `EventList` un bouton « Publier » (si brouillon) et « Annuler » (si publié, avec une raison saisie dans une boîte de dialogue).
2. Ces boutons appellent les opérations de transition du workflow que tu as exposées au Module 4 (consulte `api/src` pour leurs URL exactes).
3. Après succès, invalide **les bonnes clés** : la liste, la synthèse, et le catalogue public.
4. Gère les erreurs : 409/422 (transition impossible, par exemple publier sans type de billet) affichées sur la ligne.
5. Le bouton est désactivé pendant la requête.

**Indice** : `useMutation` avec une variable (`mutate({ id, action })`), et `invalidateQueries` appelé trois fois — ou avec un `predicate`.

**Vérification** : publier un brouillon le fait apparaître dans le catalogue public sans recharger la page ; annuler un événement affiche sa raison sur la page publique.

## Corrigés

### Corrigé 10.1

Avec le code d'origine, tu vois **un seul** `POST /api/auth/refresh` par rechargement, même en développement : le premier montage crée la promesse `restore`, le second la réutilise.

Avec `const restore = refreshSession()` dans l'effet, le comportement dépend du minutage :

- souvent, tu vois encore **un seul** refresh : le second montage survient pendant que le premier refresh est en vol, et le single flight de `refreshSession()` (`refreshing ??= ...`) renvoie la même promesse ;
- parfois, tu vois **deux** refresh : le premier est déjà terminé (son `finally` a remis `refreshing` à `null`) quand le second part. Le second présente le cookie déjà consommé. L'API détecte la réutilisation (Module 3), répond 401 et révoque la famille ; au rechargement suivant, tu es déconnecté.

Conclusion à écrire : le single flight protège contre les appels **simultanés** ; la variable `restore` protège contre les appels **successifs** d'une même opération qui ne doit avoir lieu qu'une fois par page. Les deux sont nécessaires. Annule avec `git checkout -- src/lib/auth.tsx`.

### Corrigé 10.2

Dans `TicketPicker.tsx`, juste après la déclaration de `order` et des fonctions, avant le `return` principal :

```tsx
  if (event.soldOut) {
    return <p className="py-4 text-center text-sm font-medium text-slate-600">Cet événement est complet.</p>
  }
```

Attention à l'ordre : ce `return` anticipé doit venir **après** tous les appels de hooks (`useState`, `useMutation`, `useAuth`…). Les hooks doivent être appelés dans le même ordre à chaque rendu ; un `return` placé avant l'un d'eux provoquerait l'erreur « Rendered fewer hooks than expected ».

`soldOut` est calculé par l'API (Module 4) : on réutilise la vérité du serveur plutôt que de refaire `event.ticketTypes.every((t) => !t.available)`, qui donnerait un résultat différent si la règle métier change (par exemple, des types non encore en vente).

### Corrigé 10.3

```tsx
  const [pollingSince] = useState(() => Date.now())
  const pollingExpired = (now: number) => now - pollingSince > 30_000

  const { data: order, isPending, error, refetch } = useQuery({
    queryKey: ['me', 'order', id],
    queryFn: () => api<Order>(`/api/orders/${id}`),
    refetchInterval: (q) =>
      returnedFromPayment && q.state.data?.status === 'pending' && !pollingExpired(Date.now()) ? 1500 : false,
  })
  const [, forceRender] = useState(0)
  useEffect(() => {
    if (!returnedFromPayment) return
    const timer = setTimeout(() => forceRender((n) => n + 1), 30_500)
    return () => clearTimeout(timer)
  }, [returnedFromPayment])

  const slow = returnedFromPayment && order?.status === 'pending' && pollingExpired(Date.now())
```

Puis dans le JSX, à la place du bandeau « confirmation en cours » quand `slow` est vrai :

```tsx
      {slow && (
        <div className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
          La confirmation prend plus de temps que prévu. Vous recevrez un e-mail ; vous pouvez actualiser cette page.
          <button className="btn-ghost ml-3" onClick={() => refetch()}>Actualiser</button>
        </div>
      )}
```

Et afficher le bandeau d'origine seulement si `!slow`. Explications :

- `useState(() => Date.now())` initialise la date **une seule fois** (initialiseur paresseux) ;
- `refetchInterval` est réévalué après chaque requête : une fois les 30 s passées, il renvoie `false` et le polling s'arrête ;
- le minuteur de 30,5 s force un rendu pour que le message apparaisse même si aucune requête n'a modifié l'état ;
- `refetch()` relance une requête manuellement, indépendamment de l'intervalle.

Pourquoi c'est utile : si le worker est tombé en production, le client ne reste pas devant un spinner éternel, et on n'interroge pas le serveur indéfiniment.

### Corrigé 10.4

Fichier `front/src/lib/useOrder.ts` :

```ts
import { useQuery } from '@tanstack/react-query'
import { api } from './api'
import type { Order } from './orders'

export const orderKey = (id: string) => ['me', 'order', id] as const

export function useOrder(id: string, refetchInterval?: (order: Order | undefined) => number | false) {
  return useQuery({
    queryKey: orderKey(id),
    queryFn: () => api<Order>(`/api/orders/${id}`),
    refetchInterval: refetchInterval ? (q) => refetchInterval(q.state.data) : undefined,
  })
}
```

Dans `OrderPage` :

```tsx
  const { data: order, isPending, error } = useOrder(id, (o) => (returnedFromPayment && o?.status === 'pending' ? 1500 : false))
```

Dans `FakeCheckout` : `const { data: order, isPending, error } = useOrder(orderId)`. Et `refresh` utilise `queryClient.setQueryData(orderKey(id), updated)`.

Le bénéfice principal est `orderKey` : la clé n'est écrite qu'à un endroit. Une faute de frappe dans une clé (`['me', 'orders', id]`) est un bug silencieux : deux caches séparés, et l'un n'est jamais invalidé.

### Corrigé 10.5

```tsx
  const cancel = useMutation({
    mutationFn: () => api<Order>(`/api/orders/${id}/cancel`, { method: 'POST' }),
    onMutate: async () => {
      await queryClient.cancelQueries({ queryKey: ['me', 'order', id] })
      const previous = queryClient.getQueryData<Order>(['me', 'order', id])
      if (previous) queryClient.setQueryData(['me', 'order', id], { ...previous, status: 'cancelled' as const })
      return { previous }
    },
    onError: (_error, _vars, context) => {
      if (context?.previous) queryClient.setQueryData(['me', 'order', id], context.previous)
    },
    onSettled: () => queryClient.invalidateQueries({ queryKey: ['me'] }),
  })
```

- `cancelQueries` empêche une requête en vol d'écraser notre écriture optimiste ;
- `onMutate` renvoie un **contexte** (l'ancienne valeur) que `onError` reçoit pour restaurer ;
- `onSettled` resynchronise avec le serveur dans tous les cas.

Pourquoi pas pour le paiement : le paiement est confirmé **de façon asynchrone par un tiers** (Stripe, puis le worker). Afficher « Payée » avant la confirmation, c'est promettre des billets qui n'existent peut-être pas ; si le paiement échoue, le client a peut-être déjà fermé l'onglet en croyant avoir payé. L'optimisme convient aux actions **réversibles, à faible enjeu et quasi certaines** ; pas à l'argent.

### Corrigé 10.6

Double requête actuelle — avantages : aucune opération en plus dans l'API ; l'IRI reste `/api/events/{uuid}` (stable même si le titre et donc le slug changent) ; le filtre `slug` existe déjà (Module 4). Inconvénients : deux allers-retours (latence doublée, sensible avec Render en Europe et un client à Madagascar) ; la première réponse est une collection, plus lourde.

Alternatives :

1. Une opération `GetCollection`/`Get` dédiée, par exemple `/api/events/by-slug/{slug}` avec un provider qui cherche par slug. Conséquence : une 2e opération `Get` sur la ressource. **Attention au piège `cced2cd`** (Module 8) : API Platform fabrique l'IRI d'une ressource avec sa **première** opération `Get`. Il faut que `/api/events/{id}` reste déclarée en premier, sinon tous les événements auraient une IRI en `by-slug`.
2. Faire du slug l'identifiant d'API (`#[ApiProperty(identifier: true)]` sur `slug`). Conséquence : l'IRI change quand le slug change, ce qui casse les liens et les relations stockées par les clients. Déconseillé si le slug peut changer.

Bonus (solution 1) : ajouter l'opération après la `Get` principale et, côté front, `queryFn: () => api<EventDetail>(\`/api/events/by-slug/${encodeURIComponent(slug)}\`)` en traitant le 404 comme « inexistant » (`error.status === 404` → `null`).

### Corrigé 10.7

```tsx
  const [measure, setMeasure] = useState<'tickets' | 'revenue' | 'cumulative'>('tickets')
  let running = 0
  const rows = stats.sales.salesByDay.map((d) => {
    running += d.tickets
    return {
      ...d,
      cumulative: running,
      label: new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short' }).format(new Date(`${d.date}T12:00:00`)),
      value: measure === 'tickets' ? d.tickets : measure === 'revenue' ? d.revenueCents / 100 : running,
    }
  })
```

Puis, dans le rendu, choisir le graphique :

```tsx
{measure === 'cumulative' ? (
  <LineChart data={rows} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
    <CartesianGrid vertical={false} stroke="#e2e8f0" />
    <XAxis dataKey="label" tick={AXIS} tickLine={false} axisLine={{ stroke: '#cbd5e1' }} />
    <YAxis tick={AXIS} tickLine={false} axisLine={false} allowDecimals={false} width={56} />
    <Tooltip formatter={(v) => [`${v} billet(s)`, 'Cumul']} />
    <Line type="monotone" dataKey="value" stroke={MARK} strokeWidth={2} dot={false} />
  </LineChart>
) : ( /* BarChart existant */ )}
```

Importer `Line` et `LineChart` depuis `recharts`, ajouter le libellé du troisième bouton et une colonne « Cumul » (`d.cumulative`) au tableau. `ResponsiveContainer` n'accepte qu'un enfant : le ternaire doit être **à l'intérieur**.

Écart possible avec `summary.sold` : selon la requête du Module 8, `salesByDay` peut compter les billets des commandes payées **puis remboursées** (vendues ce jour-là) alors que `sold` ne compte que les places actuellement vendues. Un écart égal au nombre de billets remboursés est donc normal ; c'est une bonne occasion de relire ta requête SQL et de documenter la définition de chaque indicateur.

### Corrigé 10.8

Les URL de transition dépendent de ton Module 4. Dans le dépôt de référence, regarde `api/src/Entity/Event.php` (attributs `#[ApiResource]`) pour les opérations `publish`/`cancel` et leur corps attendu. Le schéma de solution :

```tsx
type Action = { id: string; action: 'publish' | 'cancel'; reason?: string }

function useEventTransition() {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: ({ id, action, reason }: Action) =>
      api(`/api/events/${id}/${action}`, { method: 'POST', json: action === 'cancel' ? { reason } : {} }),
    onSuccess: () =>
      queryClient.invalidateQueries({
        predicate: (q) => q.queryKey[0] === 'organizer' || q.queryKey[0] === 'events' || q.queryKey[0] === 'event',
      }),
  })
}
```

Dans `EventList`, une mutation par tableau suffit si l'on mémorise **quelle ligne** est en cours : `transition.isPending && transition.variables?.id === e.id` désactive seulement le bouton concerné. Pour l'erreur, même principe : `transition.error && transition.variables?.id === e.id`.

Pour la raison d'annulation, un `window.prompt('Raison de l’annulation')` est acceptable pour un exercice ; un vrai `<dialog>` HTML (`ref.current.showModal()`) est plus propre et accessible.

Points à vérifier dans ta solution :

- le `predicate` invalide trois familles : `organizer` (liste + synthèse + statistiques), `events` (catalogue paginé, toutes pages et tous filtres confondus) et `event` (pages de détail par slug) ;
- un 422 « au moins un type de billet requis » (validation custom du Module 4) apparaît **sur la ligne**, pas en haut de page ;
- le serveur reste seul juge : même si tu affiches le bouton « Publier » sur un événement terminé par erreur, l'API refuse la transition (guard du workflow, Module 4) et ton front affiche le refus.
