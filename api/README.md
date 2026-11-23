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

## Stack

- Symfony 8.1, API Platform 5, Doctrine ORM 3, PostgreSQL 16
- Authentification JWT (LexikJWT) + refresh token (Gesdinet)
- Messenger (transport Doctrine), Scheduler, Workflow, Lock, RateLimiter
- Qualité : PHPUnit 13, Foundry, PHPStan niveau 8, PHP-CS-Fixer (`@Symfony:risky`)
