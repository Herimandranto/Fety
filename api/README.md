# Fety API — billetterie événementielle

API REST construite avec **Symfony 8.1** et **API Platform 5**, servie par **FrankenPHP** (PHP 8.4).

## Démarrer

Prérequis : Docker Desktop.

```bash
docker compose up -d --wait                  # API + PostgreSQL + Mailpit
docker compose --profile worker up -d        # + consommateur Messenger
```

| Service       | URL                          |
|---------------|------------------------------|
| API / Swagger | http://localhost:8000/api    |
| Mailpit       | http://localhost:8025        |
| PostgreSQL    | localhost:55432 (app / app)  |

Port 8025 déjà pris (autre projet) : `MAILPIT_PORT=8026 docker compose up -d --wait`.

## Commandes utiles

Toutes les commandes PHP s'exécutent **dans le conteneur** (`vendor/` et `var/` vivent
dans des volumes Docker : beaucoup plus rapide sous Windows/macOS).

```bash
docker compose exec php composer require <paquet>
docker compose exec php php bin/console <commande>
docker compose exec php php bin/phpunit
docker compose exec php vendor/bin/phpstan analyse
docker compose exec php vendor/bin/php-cs-fixer fix
```

Sous Linux/WSL, un `Makefile` fournit les raccourcis (`make help`).

Pour l'autocomplétion de l'IDE, copier `vendor/` du conteneur vers l'hôte :

```bash
docker compose cp php:/app/vendor ./
```

## Authentification

| Endpoint                   | Rôle                                                        |
|----------------------------|-------------------------------------------------------------|
| `POST /api/auth/register`  | Création de compte client ou organisateur (5/h par IP)      |
| `POST /api/auth/login`     | JWT 15 min + refresh token en cookie httpOnly (5 essais/min) |
| `POST /api/auth/refresh`   | Nouveau JWT ; le refresh token est renouvelé à chaque usage  |
| `POST /api/auth/logout`    | Invalide le refresh token et met le JWT en liste noire      |
| `GET/PATCH /api/me`        | Profil de l'utilisateur connecté                            |
| `POST /api/me/password`    | Changement de mot de passe, déconnecte toutes les sessions  |

Refresh tokens : stockés hachés, usage unique, détection de rejeu (un token volé
et rejoué révoque toute la session), 10 appareils max, session de 90 jours max.

Comptes de démo (`make fixtures`) : `admin@fety.test`, `orga@fety.test`,
`orga2@fety.test`, `client@fety.test` — mot de passe `demo1234`.

## Catalogue et back-office organisateur

| Endpoint                                   | Qui                       |
|--------------------------------------------|---------------------------|
| `GET /api/events`                          | Public : publiés, à venir |
| `GET /api/events/{id}`                     | Public (brouillon : 404 sauf organisateur/admin) |
| `POST/PATCH/DELETE /api/events…`           | Organisateur propriétaire (DELETE : brouillons) |
| `POST /api/events/{id}/publish`            | Workflow + règles (billets, capacité, date) |
| `POST /api/events/{id}/cancel`             | Workflow, raison obligatoire |
| `GET /api/organizer/events[/{id}]`         | Ses événements, tous statuts, avec ventes |
| `POST/PATCH/DELETE /api/ticket_types…`     | Quotas ≤ capacité de la salle, quota ≥ vendus |
| `/api/promo_codes`                         | Organisateur, ses événements uniquement |
| `/api/venues`                              | Lecture publique, écriture par le créateur |

Filtres du catalogue : `q` (titre, salle, ville), `category`, `city`, `slug`,
`startsAt[gte|lte|between]`, `order[startsAt|title|publishedAt]`, `page`, `itemsPerPage`.

## Statistiques organisateur

| Endpoint                                | Contenu |
|-----------------------------------------|---------|
| `GET /api/organizer/events/{id}/stats`  | Ventes (vendus / bloqués / dispo, remplissage), CA brut / remboursé / net, détail par type de billet, ventes par jour (fuseau de l'événement, jours vides inclus), entrées scannées en direct par tranche de 15 min |
| `GET /api/organizer/stats`              | Synthèse : événements par statut, billets vendus, CA par devise, 5 prochains événements avec remplissage |

Agrégats SQL (`App\Stats\StatsQueries`), mis en cache dans PostgreSQL (pool
`stats.cache`, tags par événement et par organisateur). Toute modification d'une
commande, d'un type de billet ou d'un événement invalide les tags concernés
**après commit** (fin de requête, fin de message du worker). Les entrées
(`attendance`) ne sont jamais en cache.

## Intégration continue (GitLab CI)

`.gitlab-ci.yml` à la racine du dépôt :

| Étape     | Job          | Ce qu'il vérifie |
|-----------|--------------|------------------|
| `image`   | `php-image`  | Construit l'image PHP de dev depuis ce `Dockerfile` (cache registre) : la CI tourne dans le même environnement qu'en local |
| `quality` | `lint`       | `composer validate`, PHP-CS-Fixer, lint YAML/Twig/conteneur, PHPStan niveau 8, mapping Doctrine |
| `quality` | `security`   | `composer audit` (non bloquant) |
| `test`    | `test`       | Migrations ↔ mapping synchronisés, PHPUnit sur PostgreSQL 16, couverture (rapport JUnit + Cobertura dans les MR) |
| `build`   | `api-image`  | Image de production FrankenPHP ; poussée sur le registre GitLab depuis `main` uniquement |

Miroir GitHub Actions : `.github/workflows/ci.yml` (mêmes contrôles ; PHP via
`setup-php` au lieu de l'image dev, couverture pcov, image prod poussée sur
GHCR depuis `main`).

## Stack

- Symfony 8.1, API Platform 5, Doctrine ORM 3, PostgreSQL 16
- Authentification JWT (LexikJWT) + refresh token (Gesdinet)
- Messenger (transport Doctrine), Scheduler, Workflow, Lock, RateLimiter
- Qualité : PHPUnit 13, Foundry, PHPStan niveau 8, PHP-CS-Fixer (`@Symfony:risky`)
