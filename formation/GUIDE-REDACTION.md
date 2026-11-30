# Guide de rédaction — Tome 2 « Symfony pro de A à Z — Fety »

Ce guide fixe les règles communes à TOUS les modules. Chaque rédacteur le lit en entier avant d'écrire.

## 1. Public, objectif, promesse

- Lecteur : francophone (Madagascar), développeur **junior** qui a terminé le **Tome 1**
  (« Devenir développeur full-stack », appli Sakafo : bases Git, Docker, PHP, Symfony, Doctrine,
  API Platform, JWT, React, tests, CI). Il connaît les bases mais **pas** les techniques avancées.
- Promesse du livre : **reconstruire Fety de zéro, étape par étape, comme un tutoriel complet**, et
  comprendre *pourquoi* chaque choix professionnel est fait (concurrence, idempotence, sécurité, cache…).
  À la fin, le lecteur sait refaire seul une API Symfony de niveau production et l'expliquer en entretien.
- Il apprend **seul, hors ligne**. Donc :
  - toute notion avancée est expliquée avant usage ; une notion du Tome 1 est rappelée en 3–6 lignes
    avec renvoi (« rappel — Tome 1, Module 5 ») ;
  - chaque terme technique est défini à sa 1re apparition dans le module (en **gras**) ;
  - commandes complètes, à copier telles quelles, suivies du résultat attendu ;
  - erreurs fréquentes anticipées (« Si tu vois `SQLSTATE[23505]`, c'est que… »).
- Tutoiement, ton chaleureux mais précis. Phrases courtes.

## 2. Le projet de référence

Dépôt : `D:\Projects\fety` (monorepo). Chemins cités **depuis la racine du dépôt** : `api/src/...`, `front/src/...`.

- `api/` : Symfony 8.1, API Platform 5, Doctrine ORM 3, PostgreSQL 16, FrankenPHP (PHP 8.4), Docker Compose,
  Messenger (transport Doctrine), Scheduler, Workflow, Lock, RateLimiter, Lexik JWT + Gesdinet refresh,
  Stripe, dompdf + endroid/qr-code, Foundry, PHPUnit, PHPStan niveau 8, PHP-CS-Fixer.
- `front/` : React 19, TypeScript, Vite, TanStack Query, React Router 7, Tailwind CSS 4, Recharts.
- Racine : `.gitlab-ci.yml`, `.github/workflows/ci.yml`, `render.yaml`, `DEPLOY.md`.
- README utiles : `api/README.md`, `front/README.md`, `DEPLOY.md`.

**Chaque étape du livre correspond à un commit réel.** Le lecteur peut comparer son travail avec
`git show <hash> --stat` / `git diff <hash>~1 <hash>` ou consulter l'état du code à l'étape avec
`git switch --detach <hash>`. Table (à citer dans le module concerné) :

| Étape | Commit | Contenu |
|---|---|---|
| 1 | `e10a826` | Bootstrap Symfony 8.1 + API Platform 5, Docker FrankenPHP, outils qualité |
| 2 | `016fb7a` | Modèle de domaine, workflows, stock atomique, factories |
| 3 | `460b401` | Authentification JWT + refresh token |
| 4 | `39d0fd7` | Catalogue, back-office organisateur, voters, filtres |
| 5 | `ced5a2c` | Commande, blocage des places, expiration, anti-survente |
| 6 | `a2e9b20` | Paiement Stripe / fake, webhooks idempotents, remboursements |
| 7 | `e7c2391` | Billets PDF + QR, e-mail asynchrone, scan |
| 8 | `a9fb5d7` | Statistiques organisateur, cache taggé |
| 9 | `32ac6b2` | CI GitLab + GitHub Actions |
| 10 | `0ee2850` | Front React |
| — | `cced2cd` | Correctif IRI de l'organisateur (bon cas d'étude) |
| 11 | (non commité au moment de la rédaction) | Déploiement Render + Neon + Vercel |

Méthode tutoriel à suivre dans chaque module : le lecteur travaille dans **son propre dépôt**
(`D:\Projects\fety-tuto`, créé au Module 1) et reconstruit l'étape ; le dépôt de référence sert de
corrigé. Indique les fichiers à créer dans l'ordre, avec le code complet (ou par morceaux expliqués
puis le fichier entier), et des **points de contrôle** (« à ce stade, `bin/phpunit` doit afficher OK (23 tests) »).

## 3. Règle d'or : le vrai code d'abord

1. Avant d'expliquer une notion, **lis le vrai fichier** et cite son chemin.
2. Les extraits sont **copiés du vrai fichier** (coupes possibles avec `// ...`), jamais réinventés.
   Relis chaque extrait contre le fichier.
3. Les commandes s'exécutent **dans le conteneur** : `docker compose exec php bin/console ...`
   (depuis `api/`). Sous Windows, pas de `make` : donner la commande docker compose complète.
4. Notion absente du code : exemple inventé dans un encadré `[!EXEMPLE]`, dans l'univers billetterie.
5. Ne modifie AUCUN fichier du dépôt hors de ton fichier de module. Tu peux lire tout le dépôt,
   `git log`, `git show`. N'exécute pas de commande qui modifie le dépôt, la base ou Docker.
6. Les **pièges réels rencontrés** pendant la construction sont de l'or pédagogique : utilise-les
   (liste au §7).

## 4. Structure obligatoire d'un module

Fichier : `formation/modules/NN-slug.md`. Squelette :

```markdown
# Module N — Titre

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - ...
>
> **Prérequis** : Modules X, Y (+ Tome 1 Module Z). **Durée estimée** : N heures. **Commit de référence** : `hash`.

## 1. Pourquoi cette étape ? (le besoin métier, les risques si on fait naïvement)
## 2. ... construction pas à pas (sections numérotées)
## N. Tester ce qu'on a construit
## Ce qu'un recruteur peut te demander      ← 4 à 8 questions d'entretien + réponse courte
## Résumé du module
## Mémo des commandes                       ← si le module en introduit
## Exercices
### Exercice N.1 — Titre ⭐
**Objectif** / **Consignes** (étapes) / **Indice** (facultatif) / **Vérification**
## Corrigés
### Corrigé N.1
```

- ⭐ application directe, ⭐⭐ réfléchir/combiner, ⭐⭐⭐ mini-projet. **6 à 10 exercices**, dont ≥1 ⭐⭐⭐,
  réalisés sur `fety-tuto` (branche `git switch -c exo/N-1`).
- `## Corrigés` écrit **exactement** ainsi (le build les déplace en annexe).
- Longueur : **7 000 à 12 000 mots par module** hors code. Complet plutôt que court.

## 5. Markdown autorisé

- Titres `#` (titre du module uniquement), `##`, `###`, `####`.
- Code avec langage : `php`, `ts`, `tsx`, `bash`, `yaml`, `json`, `sql`, `dockerfile`, `text` (schémas ASCII),
  `http`, `ini`, `twig`, `xml`. Sortie attendue : « Résultat attendu : » + bloc `text`.
- Tableaux, listes, **gras**, *italique*, `code`. Schémas en ASCII dans ` ```text ` (≤ 90 colonnes).
- Encadrés (1re ligne de la citation) :
  `> [!OBJECTIFS]` `> [!NOTE]` `> [!ASTUCE]` `> [!ATTENTION]` `> [!EXEMPLE]` `> [!DANS-LE-CODE]` `> [!ANALOGIE]`
- Pas de HTML brut, pas d'images, pas de Mermaid.

## 6. Plan du livre (pour les renvois)

| N | Module | Contenu |
|---|---|---|
| 00 | Bienvenue & architecture | le projet Fety (fonctionnel : client, organisateur, admin), architecture (schéma), stack et pourquoi, comment suivre le livre, `fety-tuto`, table des commits, rappels Tome 1 nécessaires |
| 01 | Environnement pro | Docker FrankenPHP (`api/Dockerfile` multi-stage dev/prod, worker mode), `api/compose.yaml`, volumes nommés vendor/var (perf Windows), entrypoint, PostgreSQL, Mailpit, Symfony 8 + API Platform 5 via Flex, PHPStan 8, CS-Fixer, Makefile, `.env` |
| 02 | Modèle de domaine | entités (User, Venue, Event, TicketType, Order, OrderItem, Ticket, PromoCode), UUID v7, enums, Workflow `state_machine` (`config/packages/workflow.yaml`), réservation atomique `reserve()/release()`, contraintes CHECK en migration, type UTC, listener de slug, Foundry factories + stories, premiers tests |
| 03 | Authentification | Lexik JWT, Gesdinet refresh (single use, hash, reuse detection, cookie httpOnly Secure SameSite, path), firewalls, json_login, login throttling, inscription DTO + processor + rate limiter, `/me` provider, changement de mot de passe + révocation, JwtListener, ApiTestCase |
| 04 | Catalogue & back-office | `#[ApiResource]` avancé, groupes de sérialisation, QueryParameter filters (FreeText/Or/Partial/Exact/Comparison/Sort), voters, extensions Doctrine (visibilité), processors (AssignOwner, transitions workflow), guard listener, contrainte de validation custom, N+1 / 2 requêtes |
| 05 | Commande & concurrence | OrderPlacer (transaction DBAL manuelle), anti-survente, verrous (UPDATE atomique, PESSIMISTIC_WRITE, LockFactory), 409 vs 422, expiration via Scheduler, Messenger async + retry + failed, commande `app:checkout:rush` |
| 06 | Paiement | interface PaymentGateway + locator (`AutowireLocator`), Stripe Checkout, FakeGateway, webhooks et signature, PaymentInbox (inbox/outbox-lite), idempotence, cas tordus (paiement tardif, montant faux, doublon → remboursement), listeners de suivi |
| 07 | Billets | QR (endroid), PDF (dompdf + Twig), e-mail Twig asynchrone avec pièce jointe, Mailpit, scan atomique (`TicketRepository::admit`), ScanResult, contrôleurs Symfony classiques à côté d'API Platform |
| 08 | Statistiques & cache | read model (DTO `ApiResource` + provider), SQL agrégé DBAL (FILTER, generate_series, fuseaux, date_bin), cache Symfony taggé sur PostgreSQL, invalidation APRÈS commit (listener Doctrine + kernel.response + middleware Messenger), live vs caché, correctif IRI `cced2cd` |
| 09 | Qualité, tests & CI/CD | stratégie de tests (unit/intégration/API), DAMA + Foundry, astuces de test (runWorker, clients partagés), PHPStan/CS-Fixer, `composer audit`, `.gitlab-ci.yml` (image registry, services, coverage), `.github/workflows/ci.yml` (setup-php, pcov, GHCR), double remote Git |
| 10 | Front React | Vite + proxy, client API (JWT en mémoire, refresh single-flight), AuthProvider, TanStack Query, routes protégées, parcours commande + polling, page paiement démo, back-office avec Recharts, scan, lazy loading, Tailwind 4 `@utility` |
| 11 | Déploiement | image prod FrankenPHP worker mode, mémoire (num workers), worker Messenger dans le conteneur, `render.yaml`, Neon (URL directe), trusted proxies, Vercel rewrites (même origine → cookie), fixtures en prod, UptimeRobot, secrets, limites du gratuit |
| 12 | Projet final | ajouter une fonctionnalité complète de bout en bout (ex. liste d'attente quand un événement est complet : entité, migration, API, voter, Messenger, e-mail, stats, tests, front, CI) en étapes guidées + corrigé |

Annexes (écrites séparément) : glossaire, aide-mémoire, questions d'entretien.

## 7. Pièges réels rencontrés pendant la construction (à exploiter)

- Bind mount Windows/macOS → 5 s/requête ; `vendor/` et `var/` en volumes nommés → 0,2 s.
- `wrapInTransaction` ferme l'EntityManager en cas d'exception → transaction DBAL manuelle.
- `find($id, LockMode::PESSIMISTIC_WRITE)` ne recharge pas une entité déjà gérée → `refresh($entity, PESSIMISTIC_WRITE)`.
- Filtre de recherche sur plusieurs champs sans `OrFilter` → conditions en ET.
- DTO d'entrée sur une ressource aux groupes de dénormalisation par défaut → il lui faut son propre groupe.
- Client de test API Platform = service partagé : `clientAs()` change l'identité de toutes les variables Client.
- Cache `array` vidé au reboot du kernel entre deux requêtes de test → `cache.global_clearer` en setUp.
- Transport Messenger in-memory vidé au reboot → exécuter le worker (`runWorker()`) juste après la requête.
- `detach()` laisse les items gérés → `clear()`.
- Stripe : `expires_at` ≥ 30 min.
- Refresh token cookie `Secure` → tests en `https://localhost`.
- API Platform : la **première** opération `Get` d'une ressource fabrique l'IRI de ses objets → `/me` en premier donnait `/api/me` à tous les utilisateurs (`cced2cd`).
- Invalidation de cache avant COMMIT → fenêtre où des chiffres périmés sont remis en cache.
- `composer audit` en CI a trouvé de vraies CVE (Symfony 8.1.11, Twig 3.30) → mise à jour de patch.
- Healthcheck de l'image (Caddy) inadapté au worker → désactivé dans compose.
- FrankenPHP lance 1 worker PHP par CPU → `FRANKENPHP_WORKER_CONFIG=num 2` pour tenir dans 512 Mo.
- Port 8025 déjà pris par un autre Mailpit → `MAILPIT_PORT`.
- React StrictMode monte deux fois → restauration de session une seule fois (promesse au niveau module), refresh tokens à usage unique.

## 8. Vérification avant de rendre

- Chaque chemin cité existe ; chaque extrait correspond au fichier réel ; chaque hash de commit est correct.
- Chaque exercice a son corrigé sous `## Corrigés`, numérotation cohérente.
- Renvois de modules corrects. Encadrés au bon format. Le fichier se termine par le dernier corrigé
  (aucune coupure, aucun marqueur `@@SUITE@@`).
