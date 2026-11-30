# Annexe B — Aide-mémoire

Toutes les commandes PHP se lancent **depuis `api/`** et **dans le conteneur** (`docker compose exec php …`). Sous Windows, pas de `make` : utilise les commandes complètes ci-dessous.

## 1. Docker Compose

| Besoin | Commande |
|---|---|
| Démarrer API + PostgreSQL + Mailpit | `docker compose up -d --wait` |
| Démarrer aussi le worker Messenger | `docker compose --profile worker up -d` |
| Mailpit sur un autre port | `MAILPIT_PORT=8026 docker compose up -d --wait` |
| Arrêter | `docker compose --profile worker down --remove-orphans` |
| Reconstruire les images | `docker compose build --pull` |
| Shell dans le conteneur | `docker compose exec php bash` |
| Logs | `docker compose logs -f --tail=50` |
| Logs du worker | `docker compose logs -f worker` |
| Copier `vendor/` pour l'IDE | `docker compose cp php:/app/vendor ./` |
| État des conteneurs | `docker compose ps` |

URL : API/Swagger `http://localhost:8000/api`, Mailpit `http://localhost:8025`, PostgreSQL `localhost:55432` (app / app).

## 2. bin/console

Préfixe : `docker compose exec php php bin/console`.

| Besoin | Commande |
|---|---|
| Routes | `debug:router` |
| Services | `debug:container <id>` |
| Messages et handlers | `debug:messenger` |
| Tâches planifiées | `debug:scheduler` |
| Générer une migration | `make:migration` |
| Appliquer les migrations | `doctrine:migrations:migrate -n` |
| Vérifier mapping/base | `doctrine:schema:validate` |
| Charger les fixtures (purge !) | `doctrine:fixtures:load -n` |
| Base de test | `-e APP_ENV=test` avant `php` : `docker compose exec -e APP_ENV=test php php bin/console doctrine:migrations:migrate -n` |
| Consommer les messages | `messenger:consume async scheduler_default -vv` |
| Messages en échec | `messenger:failed:show` / `messenger:failed:retry` |
| Dessiner un workflow | `workflow:dump order` |
| Clés JWT | `lexik:jwt:generate-keypair --skip-if-exists` |
| Purger les refresh tokens | `gesdinet:jwt:clear` |
| Simuler une ruée | `app:checkout:rush` |
| Lint | `lint:yaml config --parse-tags`, `lint:twig templates`, `lint:container` |
| Vider le cache | `cache:clear` |

## 3. Composer, PHPUnit, PHPStan, CS-Fixer

| Besoin | Commande |
|---|---|
| Ajouter un paquet | `docker compose exec php composer require <paquet>` |
| Paquet de dev | `docker compose exec php composer require --dev <paquet>` |
| Valider `composer.json` | `docker compose exec php composer validate --strict --no-check-publish` |
| Failles connues | `docker compose exec php composer audit --locked` |
| Mettre à jour un patch | `docker compose exec php composer update symfony/* --with-dependencies` |
| Tous les tests | `docker compose exec php php bin/phpunit` |
| Un fichier / un test | `docker compose exec php php bin/phpunit tests/Api/Checkout/PlaceOrderTest.php --filter testPromo` |
| Couverture | `docker compose exec -e XDEBUG_MODE=coverage php php bin/phpunit --coverage-text` |
| PHPStan | `docker compose exec php vendor/bin/phpstan analyse` |
| Style (vérifier) | `docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff` |
| Style (corriger) | `docker compose exec php vendor/bin/php-cs-fixer fix` |

## 4. Git

| Besoin | Commande |
|---|---|
| Nouvelle branche | `git switch -c feature/x` |
| Voir un commit de référence | `git show <hash> --stat` |
| Comparer une étape | `git diff <hash>~1 <hash>` |
| Se placer sur une étape | `git switch --detach <hash>` |
| Revenir | `git switch main` |
| Regrouper ses commits | `git reset --soft main` puis `git commit` |
| Double remote | `git remote add github <url>` ; `git push origin main` ; `git push github main` |
| Ranger un travail | `git stash` / `git stash pop` |

## 5. npm (front)

Depuis `front/`.

| Besoin | Commande |
|---|---|
| Installer | `npm ci` |
| Serveur de dev (proxy vers l'API) | `npm run dev` |
| Vérifier TypeScript | `npm run typecheck` |
| Build de production | `npm run build` |
| Prévisualiser le build | `npm run preview` |

## 6. Recettes Symfony / API Platform utilisées dans Fety

| Besoin | Recette | Exemple dans Fety |
|---|---|---|
| Identifiant | `Uuid::v7()` dans le constructeur, colonne `UuidType::NAME` | `Entity/Order.php` |
| Dates créées/modifiées | `use TimestampableTrait` + `#[ORM\HasLifecycleCallbacks]` | `Entity/Trait/TimestampableTrait.php` |
| Dates en UTC | type `datetime_immutable` remplacé | `Doctrine/Type/UtcDateTimeImmutableType.php` |
| Statut + transitions | workflow `state_machine`, `marking_store: method` | `config/packages/workflow.yaml` |
| Réagir à une transition | `#[AsTransitionListener(workflow: 'order', transition: 'pay')]` | `EventListener/IssueTicketsListener.php` |
| Stock sans survente | `UPDATE … WHERE sold + :q <= quota` | `TicketTypeRepository::reserve()` |
| Règle en base | `ADD CONSTRAINT … CHECK (…)` dans la migration | `migrations/Version20261123161122.php` |
| Écriture via DTO | `input: Dto::class, processor: X::class` | `Order` / `PlaceOrderProcessor` |
| Action sans corps | `read: true, deserialize: false, validate: false, status: 200` | `/orders/{id}/cancel` |
| Propriétaire auto | processor qui compose `PersistProcessor` | `State/AssignOwnerProcessor.php` |
| Droits sur un objet | Voter + `security: "is_granted('X', object)"` | `Security/Voter/OrderVoter.php` |
| Droit après dénormalisation | `securityPostDenormalize` | `TicketType` (Post) |
| « Mes » éléments | extension `QueryCollectionExtensionInterface` ciblée par `name:` | `Doctrine/Extension/OrderOwnerExtension.php` |
| Visibilité publique | extension Doctrine | `Doctrine/Extension/EventVisibilityExtension.php` |
| Erreur métier 422 | `CheckoutViolation::at('champ', 'message')` | `Checkout/CheckoutViolation.php` |
| Conflit 409 | `throw new ConflictHttpException(...)` | `PlaceOrderProcessor` |
| Transaction sûre | `$connection->beginTransaction()` / `commit()` / `rollBack()` | `Checkout/OrderPlacer.php` |
| Relire + verrouiller | `$em->refresh($order, LockMode::PESSIMISTIC_WRITE)` | `Checkout/OrderLifecycle.php` |
| Verrou applicatif | `LockFactory::createLock('checkout.'.$id, ttl: 30)` | `PlaceOrderProcessor` |
| Tâche asynchrone | message + `#[AsMessageHandler]` + routage `async` | `config/packages/messenger.yaml` |
| Tâche récurrente | `RecurringMessage::every('1 minute', …)` | `Schedule.php` |
| Plusieurs implémentations | `#[AutowireLocator]` | `Payment/PaymentGateways.php` |
| Variable d'env dans un service | `#[Autowire('%env(FRONT_URL)%')]` | `StartCheckoutProcessor` |
| E-mail HTML | `TemplatedEmail` + `{% apply inline_css %}` | `SendOrderConfirmationHandler` |
| Read model | DTO `#[ApiResource]` + provider | `ApiResource/EventStats.php` |
| Cache taggé | `TagAwareCacheInterface`, tags par événement/organisateur | `Stats/StatsCache.php` |
| Invalider après commit | listener Doctrine + `kernel.response` + middleware | `Stats/StatsCacheInvalidator.php` |
| Rate limiting | `rate_limiter.yaml` + `RateLimiterFactory` | `RegisterUserProcessor` |
| Horloge testable | `ClockInterface`, `Clock::get()`, `mockTime()` | `tests/Integration/Checkout/OrderExpiryTest.php` |
| Jouer le worker en test | `runWorker()` juste après la requête | `tests/Api/Checkout/CheckoutTestCase.php` |

## 7. Checklist « nouvelle ressource API »

1. Entité : UUID v7, trait de dates, relations obligatoires au constructeur, pas de setter pour ce qui ne doit pas changer.
2. Index pour les requêtes fréquentes ; contraintes `CHECK` ajoutées à la main dans la migration.
3. Migration générée, **relue**, description renseignée ; appliquée en dev **et** en test ; `doctrine:schema:validate` vert.
4. Opérations explicites (`operations: [...]`), jamais toutes par défaut.
5. Groupes de lecture/écriture ; aucun champ calculé par le serveur n'est écrivable.
6. Écriture complexe → DTO d'entrée + processor (attention au piège des groupes de dénormalisation).
7. `security` sur chaque opération ; voter pour les droits sur l'objet ; extension Doctrine pour les collections.
8. 403 = pas le droit ; 422 = règle métier ; 409 = conflit d'état ; 404 = n'existe pas ou invisible.
9. Effets de bord lents → message Messenger routé `async`, dispatché dans la transaction.
10. Concurrence : se demander « et si deux requêtes arrivent en même temps ? » (UPDATE atomique, verrou, contrainte).
11. Cache : la nouvelle entité change-t-elle des statistiques ? → `StatsCacheInvalidator`.
12. Tests API (droits, validation, cas nominal) et intégration (temps, concurrence) ; tests existants relancés.
13. PHPStan 8, CS-Fixer, `lint:container` ; Swagger relu ; README mis à jour.

## 8. Checklist « mise en prod »

1. CI verte sur la branche principale (lint, PHPStan, tests, `composer audit`, build de l'image).
2. Migrations prêtes et **compatibles** avec l'ancienne version du code (déploiement sans coupure).
3. Variables d'environnement à jour sur Render (`DATABASE_URL` Neon **directe, sans `-pooler`**, `FRONT_URL`, `MAILER_DSN`, nouvelles variables).
4. Secrets jamais commités ; clés JWT générées au démarrage.
5. `APP_ENV=prod`, `APP_DEBUG=0`, trusted proxies configurés.
6. Mémoire : `FRANKENPHP_WORKER_CONFIG=num 2` pour tenir dans 512 Mo.
7. Worker Messenger lancé dans le conteneur ; `messenger:failed:show` surveillé.
8. Front : `front/vercel.json` pointe vers la bonne URL Render (rewrite `/api/*` → même origine pour le cookie).
9. Vérification après déploiement : `GET /api/events` → 200, connexion, commande de bout en bout, e-mail.
10. Surveillance : UptimeRobot sur `/api/events` toutes les 5 minutes.
11. Plan de retour arrière : redéployer le commit précédent ; ne jamais lancer de migration destructive sans sauvegarde.
