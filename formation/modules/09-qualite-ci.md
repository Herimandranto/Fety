# Module 9 — Qualité, tests & CI/CD

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - organiser une suite de tests en trois niveaux (unitaires, intégration, API) et choisir le bon niveau pour chaque règle ;
> - expliquer comment DAMA et Foundry donnent une base propre à chaque test, et pourquoi c'est rapide ;
> - utiliser les astuces de test réelles de Fety : `runWorker()`, client partagé, cache vidé en `setUp`, HTTPS ;
> - configurer PHPUnit strict, PHPStan niveau 8 et PHP-CS-Fixer, et lancer `composer audit` ;
> - écrire un pipeline GitLab CI complet (`.gitlab-ci.yml`) : image Docker en registre, services PostgreSQL, couverture, image de production ;
> - écrire son miroir GitHub Actions (`.github/workflows/ci.yml`) : `setup-php`, pcov, GHCR ;
> - pousser un même dépôt vers GitLab **et** GitHub, et te sortir d'un push refusé sans rien casser.
>
> **Prérequis** : Modules 1 à 8 (+ Tome 1, modules Git, tests et CI). **Durée estimée** : 6 heures. **Commit de référence** : `32ac6b2` (le fichier `.gitlab-ci.yml` est arrivé un commit plus tôt, dans `a9fb5d7`).

## 1. Pourquoi cette étape ?

Fety contient maintenant des choses délicates : une réservation atomique anti-survente (Module 5), des webhooks idempotents (Module 6), un scan à usage unique (Module 7), un cache invalidé après commit (Module 8). Chacune de ces règles a été vérifiée **une fois**, au moment où tu l'as écrite. La question professionnelle est : **qui vérifiera qu'elles marchent encore dans six mois**, quand un collègue (ou toi, fatigué, un vendredi soir) modifiera `OrderPlacer` ?

La réponse a trois étages :

1. **Les tests automatisés** : ils rejouent chaque règle en quelques secondes. Fety en a environ une centaine.
2. **Les outils d'analyse** : PHPStan trouve les bugs de types sans exécuter le code ; PHP-CS-Fixer impose un style unique ; `composer audit` signale les dépendances vulnérables.
3. **L'intégration continue** (**CI**, *Continuous Integration*) : un serveur qui lance **tout cela à chaque push**, sur une machine propre, et refuse (en rouge) ce qui casse. « Ça marche sur ma machine » ne suffit plus : il faut que ça marche sur une machine neutre.

Rappel — Tome 1, module CI : tu as déjà écrit un petit pipeline GitHub Actions pour Sakafo (installer, lancer les tests). Ici on passe au niveau pro : une vraie base PostgreSQL en service, l'image Docker du projet réutilisée en CI, des rapports de couverture lisibles dans les merge requests, une image de production construite à chaque commit, et **deux** plateformes (GitLab et GitHub) qui font la même chose.

### 1.1 Ce que coûte l'absence de CI : un vrai exemple

Pendant la construction de Fety, le job `security` (qui lance `composer audit`) a trouvé dès son premier passage de **vraies failles** publiées dans des dépendances : Symfony 8.1.11 et Twig 3.30 avaient des avis de sécurité. Personne ne lit les bulletins de sécurité tous les matins. La CI, si. La correction a été une simple mise à jour de version corrective (*patch*), faite en cinq minutes. Sans CI, l'application serait partie en production avec des CVE connues (**CVE** : *Common Vulnerabilities and Exposures*, l'identifiant public d'une faille, par exemple `CVE-2026-12345`).

### 1.2 Les fichiers de l'étape

```bash
git show 32ac6b2 --stat
```

Résultat attendu :

```text
 .github/workflows/ci.yml | 152 +++++++++++++++++++++++++++++++++++++++++++++++
 api/README.md            |   4 ++
 2 files changed, 156 insertions(+)
```

Et le fichier GitLab, arrivé avec le commit précédent :

```bash
git show a9fb5d7 --stat -- .gitlab-ci.yml .gitignore
```

Résultat attendu :

```text
 .gitignore     |   4 +
 .gitlab-ci.yml | 151 +++++
 2 files changed, 155 insertions(+)
```

> [!NOTE]
> Pourquoi `.gitlab-ci.yml` est-il dans le commit des statistiques ? Parce qu'il a été écrit en même temps et commité avec lui. Ce n'est pas un modèle à suivre : un commit devrait faire **une** chose. Dans ton dépôt `fety-tuto`, fais un commit dédié à la CI. Savoir repérer ce genre d'écart dans un historique réel fait aussi partie du métier.

Les autres fichiers de ce module existent depuis le Module 1 (`api/phpunit.dist.xml`, `api/phpstan.dist.neon`, `api/.php-cs-fixer.dist.php`) et se sont enrichis au fil des modules (`api/tests/...`). On va les relire **en entier**, comme un auditeur.

Dans ton dépôt :

```bash
cd D:\Projects\fety-tuto
git switch -c etape-09-ci
```

## 2. La stratégie de tests : trois niveaux

### 2.1 La structure du dossier `api/tests`

```text
api/tests/
├── bootstrap.php                 charge l'autoload et le .env
├── object-manager.php            pour PHPStan (pas un test)
├── Unit/                         PHP pur, sans Symfony ni base
│   └── Entity/
│       ├── OrderTest.php
│       ├── TicketAndPromoCodeTest.php
│       └── TicketTypeTest.php
├── Integration/                  noyau Symfony + vraie base, sans HTTP
│   ├── Checkout/OrderExpiryTest.php
│   ├── Repository/TicketTypeRepositoryTest.php
│   └── WorkflowAndSlugTest.php
└── Api/                          requêtes HTTP à travers toute la pile
    ├── ApiTestCase.php           classe de base (client, clientAs)
    ├── Auth/        AuthenticationTest, ProfileTest, RegistrationTest
    ├── Catalog/     EventCatalogTest, EventManagementTest, PromoCodeAndVenueTest
    ├── Checkout/    CheckoutTestCase (base), OrderAccessAndCancelTest, PlaceOrderTest
    ├── Payment/     PaymentTest
    ├── Stats/       StatsTest
    └── Ticket/      TicketTest
```

Les dossiers suivent les **niveaux** de test, puis les **domaines** (les mêmes que `src/`). Quand tu cherches les tests du paiement, tu sais où regarder.

### 2.2 Les trois niveaux

| Niveau | Classe de base | Ce qui tourne | Vitesse | Exemple Fety |
|---|---|---|---|---|
| **Unitaire** | `PHPUnit\Framework\TestCase` | une classe PHP seule | ~1 ms | `TicketTypeTest` : `isOnSale()` selon les dates |
| **Intégration** | `KernelTestCase` | noyau Symfony, services, vraie base | ~50 ms | `TicketTypeRepositoryTest` : `reserve()` en SQL |
| **API** (fonctionnel) | `ApiTestCase` | requête HTTP complète : routing, sécurité, sérialisation, base | ~100–300 ms | `StatsTest`, `PlaceOrderTest` |

Un **test unitaire** vérifie une règle **pure** : pas de base, pas de conteneur. Exemple réel, `api/tests/Unit/Entity/TicketTypeTest.php` :

```php
final class TicketTypeTest extends TestCase
{
    private const string NOW = '2026-06-01 12:00';

    /**
     * @return iterable<string, array{EventStatus, ?string, ?string, string, bool}>
     */
    public static function saleWindows(): iterable
    {
        // status, salesStartAt, salesEndAt, event startsAt, expected
        yield 'published, no window' => [EventStatus::Published, null, null, '2026-07-01 20:00', true];
        yield 'draft event' => [EventStatus::Draft, null, null, '2026-07-01 20:00', false];
        // ...
        yield 'event already started' => [EventStatus::Published, null, null, '2026-06-01 11:00', false];
    }

    #[DataProvider('saleWindows')]
    public function testIsOnSale(EventStatus $status, ?string $salesStart, ?string $salesEnd, string $eventStart, bool $expected): void
    {
        // ...
        self::assertSame($expected, $ticketType->isOnSale(new \DateTimeImmutable(self::NOW)));
    }
```

Deux techniques à retenir :

- **`#[DataProvider]`** : un seul test, sept jeux de données. Chaque `yield` a une **clé lisible** (`'sales not open yet'`) : si un cas échoue, PHPUnit affiche ce nom, pas « data set #3 ». Le provider est `static` (obligatoire depuis PHPUnit 10).
- **L'heure est passée en paramètre** (`isOnSale($now)`) au lieu d'être lue dans la méthode : la méthode est **déterministe**, donc testable sans horloge.

Un **test d'intégration** vérifie qu'un morceau de code fonctionne **avec** ses vraies dépendances. `reserve()` est une requête `UPDATE ... WHERE sold + :qty <= quota` (Module 2) : la tester avec un faux repository ne prouverait rien. Extrait de `api/tests/Integration/Repository/TicketTypeRepositoryTest.php` :

```php
final class TicketTypeRepositoryTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testReserveTakesSeatsOnlyWhenEnoughRemain(): void
    {
        $ticketType = TicketTypeFactory::createOne(['quota' => 5]);
        $repository = self::getContainer()->get(TicketTypeRepository::class);

        self::assertTrue($repository->reserve($ticketType, 3));
        self::assertSame(3, $ticketType->getSold());

        self::assertFalse($repository->reserve($ticketType, 3), 'only 2 seats left');
        self::assertSame(3, $ticketType->getSold(), 'a refused reservation changes nothing');
```

Un **test API** traverse tout : la requête HTTP passe par le pare-feu JWT, API Platform, le voter, le processor, Doctrine, la base, et revient en JSON. C'est le plus proche de ce que vit un vrai client. Tu en as écrit dans tous les modules précédents (par exemple `StatsTest` au Module 8).

### 2.3 Quel niveau pour quelle règle ?

On parle souvent de **pyramide des tests** : beaucoup de tests unitaires (rapides), moins d'intégration, encore moins de tests de bout en bout. Fety s'en écarte un peu, et c'est assumé : une API dont la valeur est dans **les règles d'accès, la concurrence et les transactions** a besoin de beaucoup de tests API. Un test unitaire ne peut pas prouver qu'un client ne voit pas la commande d'un autre : seul un test qui passe par la sécurité le peut.

La règle de choix pratique :

- **logique de calcul isolée** (total d'une commande, arrondi d'une remise, fenêtre de vente) → **unitaire** ;
- **requête SQL, verrou, workflow, configuration Symfony** → **intégration** ;
- **contrat HTTP** (codes 201/401/403/404/409/422, forme du JSON, droits d'accès, effets de bord comme l'e-mail ou l'invalidation de cache) → **API**.

Compte les tests du dépôt de référence :

```bash
cd D:\Projects\fety\api
grep -rc "public function test" tests | grep -v ":0"
```

Tu verras qu'il y a une vingtaine de méthodes de test unitaires et d'intégration, et un peu plus de 75 méthodes de test API. Avec les jeux de données des `DataProvider`, PHPUnit exécute un peu plus d'une centaine de tests.

## 3. La configuration PHPUnit et la base de test

### 3.1 `api/phpunit.dist.xml`, en mode strict

```xml
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         colors="true"
         failOnDeprecation="true"
         failOnNotice="true"
         failOnWarning="true"
         bootstrap="tests/bootstrap.php"
         cacheDirectory=".phpunit.cache"
>
    <php>
        <ini name="display_errors" value="1" />
        <ini name="error_reporting" value="-1" />
        <server name="APP_ENV" value="test" force="true" />
        <server name="SHELL_VERBOSITY" value="-1" />
        <!-- compose sets MAILER_DSN for the container: tests must never send real mail -->
        <server name="MAILER_DSN" value="null://null" force="true" />
    </php>
```

- **`failOnDeprecation`, `failOnNotice`, `failOnWarning`** : par défaut, PHPUnit affiche une dépréciation ou un avertissement mais le test reste vert. Ici, il **échoue**. Pourquoi être si sévère ? Une **dépréciation** (*deprecation*) est un message « cette fonction disparaîtra dans la prochaine version majeure ». Les ignorer, c'est se préparer une migration douloureuse vers Symfony 9. Les traiter au fil de l'eau ne coûte presque rien.
- **`.dist`** : le fichier versionné s'appelle `phpunit.dist.xml`. Chaque développeur peut créer un `phpunit.xml` local (ignoré par Git) qui a priorité. C'est la convention Symfony pour tous les fichiers de configuration d'outils.
- **`APP_ENV=test` avec `force="true"`** : même si le conteneur définit `APP_ENV=dev`, les tests tournent en environnement `test`.
- **`MAILER_DSN=null://null` forcé** : le commentaire est un piège réel. `api/compose.yaml` définit `MAILER_DSN` pour envoyer vers Mailpit (Module 7). Sans ce forçage, chaque test qui passe une commande enverrait un vrai e-mail dans Mailpit. Le transport `null://` jette les messages ; les tests vérifient les e-mails avec les assertions Symfony (`assertEmailCount`), pas dans une boîte de réception.

La suite du fichier :

```xml
    <testsuites>
        <testsuite name="Project Test Suite">
            <directory>tests</directory>
        </testsuite>
    </testsuites>

    <source ignoreSuppressionOfDeprecations="true"
            ignoreIndirectDeprecations="true"
            restrictNotices="true"
            restrictWarnings="true"
    >
        <include>
            <directory>src</directory>
        </include>

        <deprecationTrigger>
            <method>Doctrine\Deprecations\Deprecation::trigger</method>
            <method>Doctrine\Deprecations\Deprecation::delegateTriggerToBackend</method>
            <function>trigger_deprecation</function>
        </deprecationTrigger>
    </source>

    <extensions>
        <bootstrap class="DAMA\DoctrineTestBundle\PHPUnit\PHPUnitExtension" />
        <bootstrap class="Zenstruck\Foundry\PHPUnit\FoundryExtension" />
    </extensions>
</phpunit>
```

- **`<source>`** dit à PHPUnit quel est **ton** code (`src/`). Il sert à deux choses : la **couverture** de code (on ne mesure que `src/`) et le filtrage des problèmes.
- **`ignoreIndirectDeprecations="true"`** : une dépréciation **indirecte** est déclenchée dans `vendor/` par du code de `vendor/` (par exemple API Platform qui appelle une méthode dépréciée de Symfony). Tu ne peux pas la corriger : on l'ignore. Une dépréciation **directe** (ton code appelle une méthode dépréciée) fait échouer la suite.
- **`restrictNotices` / `restrictWarnings`** : même logique pour les *notices* et *warnings* PHP : seules celles de `src/` comptent.
- **`<deprecationTrigger>`** : explique à PHPUnit comment Doctrine et Symfony signalent leurs dépréciations, pour qu'il les attribue correctement (directe ou indirecte).
- **`<extensions>`** : les deux extensions qui gèrent la base. On les détaille juste après.

### 3.2 `api/tests/bootstrap.php`

```php
<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}
```

Exécuté une fois avant tous les tests : il charge l'autoload de Composer, puis les variables d'environnement. `bootEnv()` lit `.env`, puis `.env.local`, puis `.env.test` et `.env.test.local` (rappel — Module 1). `umask(0000)` donne des droits larges aux fichiers créés dans `var/` : utile dans Docker, où le conteneur et ton utilisateur ne sont pas le même.

### 3.3 DAMA : une transaction par test

Les tests d'intégration et d'API écrivent en base. Si le test A crée un utilisateur `alice@fety.test` et que le test B en crée un autre avec le même e-mail, B échoue sur la contrainte d'unicité. Il faut que **chaque test démarre avec une base propre**. Trois façons de faire :

| Méthode | Principe | Vitesse |
|---|---|---|
| Recréer le schéma à chaque test | `DROP` + `CREATE` | très lent (secondes) |
| Vider les tables (`TRUNCATE`) | supprimer toutes les lignes | lent (dizaines de ms × nb de tables) |
| **Transaction annulée** (DAMA) | `BEGIN` avant le test, `ROLLBACK` après | très rapide (~1 ms) |

**DAMA DoctrineTestBundle** (`dama/doctrine-test-bundle`, dans `require-dev`) choisit la troisième. Son extension PHPUnit ouvre une transaction avant chaque test, et l'annule après. Tout ce que le test a écrit disparaît. Sa configuration, `api/config/packages/dama_doctrine_test_bundle.yaml` :

```yaml
when@test:
    dama_doctrine_test:
        enable_static_connection: true
        enable_static_meta_data_cache: true
        enable_static_query_cache: true
```

**`enable_static_connection`** est la clé : la connexion à la base est gardée dans une variable **statique**, partagée même quand le noyau Symfony redémarre. C'est indispensable pour les tests API : le client de test redémarre le noyau entre deux requêtes ; sans connexion statique, la deuxième requête ouvrirait une nouvelle connexion et ne verrait **pas** les données non commitées de la première. Avec, toutes les requêtes d'un test vivent dans la même transaction.

> [!ATTENTION]
> Conséquence subtile : dans un test, un `commit()` de ton code (comme dans `OrderPlacer`, Module 5) n'est pas un vrai COMMIT. DAMA transforme les transactions de ton code en **points de sauvegarde** (*savepoints*) à l'intérieur de sa grande transaction. Ton code croit commiter, et c'est très bien pour tester la logique. Mais un vrai test de **concurrence** entre deux connexions (deux transactions qui se bloquent) est impossible dans ce cadre : c'est pour cela que le Module 5 a la commande `app:checkout:rush`, qui lance de vrais processus parallèles hors PHPUnit.

### 3.4 Foundry : fabriquer des données lisibles

**Foundry** (`zenstruck/foundry`) fournit les **factories** que tu as écrites au Module 2 (`api/src/Factory/*`). Rappel : une factory fabrique une entité valide avec des valeurs par défaut réalistes (Faker en `fr_FR`), et tu ne précises que ce qui compte pour ton test :

```php
$ticketType = TicketTypeFactory::createOne(['quota' => 5]);
$event = EventFactory::new()->published()->startingIn(10)->create(['timezone' => 'Europe/Paris']);
```

`published()` et `startingIn(10)` sont des **états** (*states*) : des méthodes de la factory qui rendent le test lisible comme une phrase. Le trait `ResetDatabase` (dans les classes de test) et l'extension `FoundryExtension` (dans `phpunit.dist.xml`) s'occupent de créer le schéma de la base de test **une fois** au début de la suite, puis DAMA isole chaque test.

> [!NOTE]
> Dans Fety, les factories sont dans `src/Factory` (et non `tests/Factory`) parce qu'elles servent aussi aux **fixtures** de démonstration (`src/Story/AppStory.php`, `DemoStory.php`, Module 2 et Module 11). En production, elles ne sont simplement jamais appelées.

### 3.5 Préparer la base de test

La base de test est une base séparée (Doctrine ajoute le suffixe `_test` au nom de la base quand `APP_ENV=test`, via `dbname_suffix` dans `config/packages/doctrine.yaml`). Il faut la créer et la migrer une fois :

```bash
cd api
docker compose exec php bin/console doctrine:database:create --env=test --if-not-exists
docker compose exec php bin/console doctrine:migrations:migrate --env=test --no-interaction
```

Puis lancer les tests :

```bash
docker compose exec php bin/phpunit
```

Résultat attendu (le nombre exact dépend de ton avancement) :

```text
PHPUnit 13.x by Sebastian Bergmann and contributors.

...............................................................  63 / 1xx
.........................................                       1xx / 1xx

OK (1xx tests, 6xx assertions)
```

> [!ASTUCE]
> Sous Linux/macOS, le `Makefile` du Module 1 fait tout cela avec `make test`. Sous Windows sans `make`, garde ces commandes dans un fichier texte. Pour ne lancer qu'un test : `bin/phpunit --filter testReserveTakesSeatsOnlyWhenEnoughRemain`. Pour un dossier : `bin/phpunit tests/Unit`.

Si tu vois `SQLSTATE[08006] ... database "fety_test" does not exist`, tu as oublié `doctrine:database:create --env=test`. Si tu vois `relation "orders" does not exist`, la base existe mais n'est pas migrée.

## 4. Les classes de base et les astuces de test réelles

### 4.1 `ApiTestCase` : le client, l'identité, le cache

Fichier complet, `api/tests/Api/ApiTestCase.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase as BaseApiTestCase;
use ApiPlatform\Test\Client;
use App\Entity\User;
use App\Factory\UserFactory;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Base class for HTTP tests: real kernel, real database (rolled back after each
 * test by DAMA), requests sent through the full Symfony stack.
 */
abstract class ApiTestCase extends BaseApiTestCase
{
    use Factories;
    use ResetDatabase;

    protected static ?bool $alwaysBootKernel = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Rate limiters, JWT blocklist and refresh token reuse detection live in
        // cache pools. They must survive kernel reboots between two requests of
        // the same test (so no array cache), but each test starts clean.
        $container = static::getContainer();
        $container->get('cache.global_clearer')->clear($container->getParameter('kernel.cache_dir'));
    }
```

**Piège réel n° 1 : le cache vidé au reboot.** Les limiteurs de débit (Module 3 : 5 tentatives de connexion par minute), la liste noire des JWT et la détection de réutilisation des refresh tokens sont stockés dans des pools de cache. Une première idée était d'utiliser un cache `array` (en mémoire) en test, pour l'isolation. Mais le client de test **redémarre le noyau** entre deux requêtes : le cache `array` disparaissait, et un test du type « la 6e tentative de connexion est refusée » ne pouvait jamais réussir. Solution : garder des caches persistants (fichiers, PostgreSQL), et les **vider au début de chaque test** avec `cache.global_clearer`, le service qui vide tous les pools. Chaque test démarre propre, et le cache survit pendant le test.

`$alwaysBootKernel = false` : on ne démarre pas le noyau automatiquement avant chaque test (c'est `getContainer()` qui le fait). C'est le comportement recommandé par API Platform 4+ et il évite un avertissement.

Le client :

```php
    /**
     * HTTPS base URI: the refresh token cookie is "Secure", BrowserKit only
     * sends it back over https.
     */
    protected static function client(): Client
    {
        return static::createClient([], [
            'base_uri' => 'https://localhost',
            'headers' => ['Accept' => 'application/json'],
        ]);
    }
```

**Piège réel n° 2 : le cookie `Secure`.** Le refresh token est envoyé dans un cookie `httpOnly; Secure; SameSite` (Module 3). Un cookie `Secure` n'est renvoyé que sur HTTPS. Le client de test, par défaut, parle en `http://localhost` : le cookie n'était jamais renvoyé et le test du refresh échouait. Il suffit de déclarer une URL de base en `https://`. Aucun certificat n'est en jeu : la requête ne passe pas par le réseau, elle est injectée directement dans le noyau.

`'Accept' => 'application/json'` : on demande du JSON simple par défaut, plus facile à lire dans les assertions. Pour tester les IRI, on demande explicitement `application/ld+json` (Module 8, correctif `cced2cd`).

L'identité :

```php
    /**
     * Client already carrying a valid JWT for $user.
     *
     * Careful: API Platform's test client is a shared service. Calling client()
     * or clientAs() again changes the identity of every Client variable.
     */
    protected static function clientAs(User $user): Client
    {
        $client = static::client();
        $response = $client->request('POST', '/api/auth/login', ['json' => [
            'email' => $user->getEmail(),
            'password' => UserFactory::DEFAULT_PASSWORD,
        ]]);
        self::assertResponseIsSuccessful();

        $client->setDefaultOptions([
            'base_uri' => 'https://localhost',
            'headers' => ['Accept' => 'application/json'],
            'auth_bearer' => $response->toArray()['token'],
        ]);

        return $client;
    }
}
```

`clientAs()` se connecte **pour de vrai** via `/api/auth/login` (on teste donc aussi la connexion à chaque fois), puis configure le jeton par défaut.

**Piège réel n° 3 : le client partagé.** Lis le commentaire « Careful ». Le client de test d'API Platform est un **service partagé** du conteneur : `createClient()` renvoie toujours **le même objet**. Donc ce code est faux :

```php
$alice = static::clientAs($alice);   // client = Alice
$bob   = static::clientAs($bob);     // LE MÊME client = Bob maintenant
$alice->request('GET', '/api/orders/'.$orderOfAlice);   // envoyé en tant que BOB !
```

Le test croit vérifier qu'Alice voit sa commande, mais la requête part avec le jeton de Bob, reçoit 403, et le développeur passe une heure à chercher un bug dans le voter. La règle dans Fety : **appeler `clientAs()` juste avant chaque requête**, sans garder de variable. C'est pourquoi tu vois partout `static::clientAs($organizer)->request(...)` en une ligne.

### 4.2 `CheckoutTestCase` : jouer le worker

`api/tests/Api/Checkout/CheckoutTestCase.php` étend `ApiTestCase` pour les tests qui passent des commandes. Ses aides (`onSale()`, `cart()`, `sold()`, `dbValue()`, `eventOf()`, `organizerOf()`) rendent les tests courts. La plus importante est `runWorker()` :

```php
    /**
     * Plays the worker: handles every message waiting in the in-memory
     * "async" transport, including those dispatched by the handlers themselves.
     *
     * Call it right after the request that queued the messages: the kernel
     * reboots on the next request and the in-memory transport is emptied.
     *
     * @return list<class-string> classes of the handled messages, in order
     */
    protected static function runWorker(): array
    {
        $container = static::getContainer();
        $transport = $container->get('messenger.transport.async');
        \assert($transport instanceof InMemoryTransport);
        $bus = $container->get(MessageBusInterface::class);

        $handled = [];
        while ([] !== $envelopes = [...$transport->get()]) {
            foreach ($envelopes as $envelope) {
                $bus->dispatch($envelope->with(new ReceivedStamp('async')));
                $transport->ack($envelope);
                $handled[] = $envelope->getMessage()::class;
            }
        }

        return $handled;
    }
```

Rappel — `api/config/packages/messenger.yaml`, section `when@test` : en test, le transport `async` est `in-memory://`. Les messages (e-mails, traitement des paiements…) sont gardés en mémoire au lieu d'aller en base. Problème : rien ne les consomme.

**Piège réel n° 4 : le transport in-memory vidé au reboot.** Le transport en mémoire est, lui aussi, un service du conteneur. Quand le noyau redémarre (à la requête suivante), il est recréé **vide**. Si tu passes une commande, puis fais une autre requête, puis appelles `runWorker()`, il n'y a plus rien à traiter. D'où le commentaire : appelle-le **juste après** la requête qui a mis les messages en file.

Ligne par ligne :

- `$transport->get()` renvoie les messages en attente ; `[...]` les convertit en tableau ;
- `while (...)` : on boucle tant qu'il en reste, car un handler peut lui-même dispatcher un message (le paiement confirmé déclenche l'envoi de l'e-mail de confirmation) ;
- `$envelope->with(new ReceivedStamp('async'))` : on ajoute le tampon que mettrait un vrai worker. Sans lui, le bus **renverrait** le message vers le transport au lieu de l'exécuter (le routage s'applique aux messages non reçus). C'est aussi grâce à ce tampon que `InvalidateStatsMiddleware` (Module 8) se comporte comme en production ;
- `$transport->ack($envelope)` : on acquitte, le message quitte la file ;
- la méthode renvoie la liste des classes traitées, pratique pour vérifier `assertSame([ProcessPaymentEvent::class, SendEmailMessage::class], self::runWorker())`.

### 4.3 Les autres astuces de la suite

- **Lire en SQL ce que le noyau a écrit** : `sold()` et `dbValue()` interrogent la base via DBAL au lieu de relire une entité. Le commentaire de `sold()` dit pourquoi : « the kernel (and its entity manager) reboots between requests ». L'objet `$ticketType` que tu tiens dans le test vient d'un ancien EntityManager : son `getSold()` est périmé.
- **Figer l'heure** : `OrderExpiryTest` utilise `ClockSensitiveTrait` et `self::mockTime('2026-12-01 10:00:00')`, puis `$clock->sleep(10 * 60)` pour avancer de 10 minutes sans attendre. C'est possible parce que tout le code passe par `ClockInterface` (Module 5).
- **`clear()` et non `detach()`** : dans les tests d'intégration, pour forcer Doctrine à relire depuis la base, on vide l'EntityManager entier. `detach($order)` laissait ses `OrderItem` gérés, et le flush suivant faisait des choses inattendues (piège réel du Module 5).

**Point de contrôle** : ouvre `api/tests/Api/Checkout/CheckoutTestCase.php` dans ton dépôt et vérifie qu'il est identique au dépôt de référence, puis lance `docker compose exec php bin/phpunit tests/Api` : tout est vert.

## 5. Les outils d'analyse : PHPStan, PHP-CS-Fixer, `composer audit`

### 5.1 PHPStan niveau 8

**PHPStan** est un **analyseur statique** : il lit ton code **sans l'exécuter** et trouve les erreurs de types. Exemple : `$event->getStartsAt()->format('Y')` alors que `getStartsAt()` peut renvoyer `null`. Le test ne le verra peut-être jamais (si tous les événements des tests ont une date) ; PHPStan, si.

Il a 10 niveaux (0 à 10, plus `max`). Le **niveau 8** de Fety vérifie notamment les appels de méthode sur des valeurs possiblement `null`, ce qui est la source n° 1 des erreurs `Call to a member function on null` en production. Fichier `api/phpstan.dist.neon` :

```yaml
includes:
    - vendor/phpstan/phpstan-symfony/extension.neon
    - vendor/phpstan/phpstan-symfony/rules.neon
    - vendor/phpstan/phpstan-doctrine/extension.neon
    - vendor/phpstan/phpstan-doctrine/rules.neon

parameters:
    level: 8
    paths:
        - src
        - tests
    symfony:
        containerXmlPath: var/cache/dev/App_KernelDevDebugContainer.xml
    doctrine:
        objectManagerLoader: tests/object-manager.php
        # Entities hydrated by API Platform hold null until validated (Assert\NotNull guards them)
        allowNullablePropertyForRequiredField: true
```

(Le format NEON ressemble à YAML ; on l'affiche ici avec la coloration `yaml`.)

- **`includes`** : deux extensions. `phpstan-symfony` apprend à PHPStan que `$container->get(Connection::class)` renvoie une `Connection`, que `$request->attributes->get(...)` renvoie `mixed`, etc. `phpstan-doctrine` vérifie la cohérence entre le **type PHP** d'une propriété et sa **colonne** (`#[ORM\Column(nullable: true)]` sur une propriété `int` non nullable = erreur), et analyse le DQL.
- **`paths: src, tests`** : les tests sont aussi analysés. Un test mal typé est un test qui ment.
- **`containerXmlPath`** : pour connaître les services, l'extension Symfony lit le conteneur **compilé** en XML, celui de l'environnement `dev`. Conséquence importante en CI : il faut lancer `bin/console cache:warmup --env=dev` **avant** PHPStan, sinon ce fichier n'existe pas.
- **`objectManagerLoader: tests/object-manager.php`** : pour l'extension Doctrine, un petit script démarre le noyau et renvoie l'EntityManager, afin que PHPStan lise le **vrai** mapping :

```php
<?php

declare(strict_types=1);

// Lets PHPStan's Doctrine extension read the real entity mapping.
use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();

return $kernel->getContainer()->get('doctrine')->getManager();
```

- **`allowNullablePropertyForRequiredField: true`** : le commentaire explique un compromis. Avec API Platform, une entité est d'abord **désérialisée** depuis le JSON, puis **validée**. Entre les deux, une propriété obligatoire en base (colonne `NOT NULL`) peut valoir `null` en PHP : elle est donc déclarée `?string`. Sans cette option, `phpstan-doctrine` signalerait chaque cas. `#[Assert\NotNull]` garantit qu'aucun `null` n'atteint la base.

Lancer l'analyse :

```bash
docker compose exec php bin/console cache:warmup --env=dev
docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G
```

Résultat attendu :

```text
 [OK] No errors
```

`--memory-limit=1G` : PHPStan est gourmand en mémoire, la limite par défaut de PHP (128 Mo) ne suffit pas sur un projet de cette taille ; il s'arrête alors avec `PHPStan process crashed because it reached configured PHP memory limit`.

> [!ASTUCE]
> Ne « fais pas taire » PHPStan avec `@phpstan-ignore` dès qu'il se plaint. Dans 9 cas sur 10, il a raison. Les solutions propres vues dans les modules précédents : un `?? throw new \LogicException(...)` (Module 8), un `instanceof` (le provider de la synthèse), un `\assert($transport instanceof InMemoryTransport)` (dans `runWorker()`), une PHPDoc précise (`@return list<TicketTypeSales>`, *array shapes*, génériques `@template`).

### 5.2 PHP-CS-Fixer

**PHP-CS-Fixer** corrige automatiquement le **style** du code : indentation, espaces, ordre des `use`, guillemets… Sans outil, les revues de code se remplissent de commentaires du genre « ajoute un espace ici », et les diffs Git se polluent de changements de forme. Fichier `api/.php-cs-fixer.dist.php` :

```php
<?php

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude(['var', 'vendor'])
    ->notPath([
        'config/bundles.php',
        'config/reference.php',
    ])
;

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'declare_strict_types' => true,
        'strict_comparison' => true,
        'ordered_imports' => ['imports_order' => ['class', 'function', 'const']],
        'phpdoc_to_comment' => false,
    ])
    ->setFinder($finder)
;
```

- **Le Finder** : tout le dossier `api/`, sauf `var/` et `vendor/`, et sauf deux fichiers **générés** par Symfony Flex (`bundles.php`, `reference.php`) : les reformater créerait des conflits à chaque mise à jour.
- **`@Symfony`** : le jeu de règles du projet Symfony lui-même. **`@Symfony:risky`** ajoute des règles dites **risquées** : elles peuvent changer le comportement du code (par exemple remplacer `==` par `===`). D'où `setRiskyAllowed(true)`.
- **`declare_strict_types`** : ajoute `declare(strict_types=1);` en tête de chaque fichier. En mode strict, PHP refuse de convertir silencieusement `"5"` en `5` quand une fonction attend un `int` (tu as vu au Module 8 pourquoi on fait des `(int)` explicites).
- **`strict_comparison`** : `==` devient `===`. En PHP, `0 == "a"` valait `true` avant PHP 8 ; les comparaisons strictes évitent toute surprise.
- **`ordered_imports`** : les `use` triés (classes, puis fonctions, puis constantes).
- **`phpdoc_to_comment => false`** : la règle `@Symfony` transforme en commentaire simple (`/* */`) les PHPDoc qui ne précèdent pas un élément documentable. Or Fety met des PHPDoc devant des variables locales pour PHPStan (`/** @var SalesFigures $sales */`) : la règle les casserait. On la désactive.

Vérifier sans modifier (ce que fait la CI) :

```bash
docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff
```

Corriger :

```bash
docker compose exec php vendor/bin/php-cs-fixer fix
```

Résultat attendu après correction :

```text
Found 0 of 1xx files that can be fixed in 1.234 seconds, 20.00 MB memory used
```

> [!ASTUCE]
> Lance `php-cs-fixer fix` **avant** chaque commit. Si tu oublies, la CI échoue sur `lint` avec le diff exact du problème, et tu n'as qu'à lancer la commande puis recommitter.

### 5.3 `composer validate` et `composer audit`

```bash
docker compose exec php composer validate --strict --no-check-publish
```

`composer validate` vérifie que `composer.json` est valide **et** que `composer.lock` est synchronisé avec lui. Le cas classique : quelqu'un modifie une contrainte de version dans `composer.json` à la main sans lancer `composer update`. Le lock ne correspond plus : chaque machine pourrait installer des versions différentes. `--strict` transforme les avertissements en erreurs ; `--no-check-publish` ignore les champs exigés seulement pour publier un paquet sur Packagist (`name`, `description`…), inutiles pour une application.

```bash
docker compose exec php composer audit --locked
```

`composer audit` compare les versions **exactes** de `composer.lock` avec la base publique des avis de sécurité (GitHub Security Advisories, FriendsOfPHP). `--locked` lit le lock (et non `vendor/`), donc fonctionne même sans `composer install`. Résultat quand tout va bien :

```text
No security vulnerability advisories found.
```

Et quand une faille est publiée (c'est ce qui est arrivé à Fety avec Symfony 8.1.11 et Twig 3.30), une table liste le paquet, la CVE, la gravité, les versions touchées et un lien. La correction habituelle est une mise à jour de patch :

```bash
docker compose exec php composer update "symfony/*" twig/twig --with-dependencies
```

`composer.json` de Fety contient `"symfony/framework-bundle": "8.1.*"` : la mise à jour reste dans la branche 8.1 (une version **corrective**, sans rupture de compatibilité). Relance ensuite toute la suite de tests, puis commite `composer.lock`.

### 5.4 Les linters Symfony et la validation du schéma

Trois commandes Symfony détectent des erreurs de configuration avant qu'elles n'atteignent la production :

```bash
docker compose exec php bin/console lint:yaml config --parse-tags
docker compose exec php bin/console lint:twig templates
docker compose exec php bin/console lint:container
```

- `lint:yaml` : syntaxe des fichiers YAML (une indentation fausse dans `messenger.yaml` peut désactiver silencieusement une option). `--parse-tags` accepte les tags YAML personnalisés (`!php/const`, `!tagged_iterator`).
- `lint:twig` : syntaxe des gabarits Twig (e-mail et PDF des billets, Module 7).
- `lint:container` : vérifie que chaque service reçoit des arguments du bon **type**. Exemple : si tu injectes par erreur un `CacheInterface` là où un `TagAwareCacheInterface` est attendu, c'est ici que ça casse, pas à 2 h du matin.

Enfin, le schéma :

```bash
docker compose exec php bin/console doctrine:schema:validate --skip-sync
```

`--skip-sync` vérifie seulement que le **mapping** est correct (relations cohérentes des deux côtés, etc.) sans base de données. La version complète (sans `--skip-sync`) compare en plus le mapping et la base : la CI la lance dans le job `test`, après les migrations. Si elles divergent, c'est qu'une modification d'entité a été oubliée dans une migration. C'est l'un des contrôles les plus utiles de la CI.

### 5.5 Tout lancer en local avant de pousser

La CI exécute exactement ces commandes. Avant de pousser, lance l'équivalent local (`make qa` sous Linux/macOS, cf. `api/Makefile`) :

```bash
cd api
docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff
docker compose exec php bin/console cache:warmup --env=dev
docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G
docker compose exec php bin/phpunit
```

**Point de contrôle** : les quatre commandes sont vertes. Tu es prêt pour la CI.

## 6. Le pipeline GitLab CI (`.gitlab-ci.yml`)

### 6.1 Vocabulaire GitLab CI

Rappel — Tome 1, module CI, en version GitLab :

- **pipeline** : l'ensemble des vérifications lancées pour un commit ;
- **stage** (étape) : un groupe de jobs ; les étapes s'exécutent dans l'ordre ;
- **job** : une tâche (« lancer PHPStan ») qui tourne dans un conteneur Docker sur un **runner** (une machine qui exécute les jobs ; GitLab.com en fournit, partagés et gratuits dans une certaine limite de minutes) ;
- **artifact** : un fichier produit par un job et conservé (rapport de tests, build du front) ;
- **cache** : des fichiers réutilisés d'un pipeline à l'autre pour aller plus vite (paquets Composer) ;
- **registry** : le registre d'images Docker intégré à chaque projet GitLab (`registry.gitlab.com/<groupe>/<projet>`).

Le fichier est à la **racine** du dépôt (pas dans `api/`) : `.gitlab-ci.yml`. Voici le plan :

```text
 stage    image          quality                     test          build
         +-----------+   +--------+  +----------+   +--------+    +-----------+
 jobs    | php-image |-->| lint   |  | security |   |  test  |--->| api-image |
         +-----------+   +--------+  +----------+   +--------+    +-----------+
              |              |            (non              ^
              |              +--------------bloquant)-------+
              +----------------------------------------------+   (needs)
                         +--------+
                         | front  |   (needs: [] : démarre tout de suite)
                         +--------+
```

### 6.2 L'en-tête : étapes, règles de workflow, variables

```yaml
# Fety — CI pipeline (GitLab)
#
#   image    build the PHP dev image from api/Dockerfile (same as local Docker),
#            push it to the project registry; every next job runs inside it
#   quality  coding standard, static analysis, Symfony linters, security audit
#   test     PHPUnit against a real PostgreSQL 16, with coverage
#   build    production image (FrankenPHP worker mode); pushed from main only

stages: [image, quality, test, build]
```

Le commentaire d'en-tête résume le pipeline : quelqu'un qui découvre le dépôt le comprend en dix secondes.

```yaml
# One pipeline per change: merge request pipelines when an MR is open,
# branch pipelines otherwise (no duplicates), plus tags.
workflow:
  rules:
    - if: $CI_PIPELINE_SOURCE == "merge_request_event"
    - if: $CI_COMMIT_BRANCH && $CI_OPEN_MERGE_REQUESTS
      when: never
    - if: $CI_COMMIT_BRANCH
    - if: $CI_COMMIT_TAG
```

`workflow: rules` décide **si un pipeline est créé**. Les règles sont évaluées dans l'ordre, la première qui correspond gagne :

1. un événement de **merge request** (MR, l'équivalent GitLab d'une *pull request*) → pipeline ;
2. un push sur une branche **qui a déjà une MR ouverte** → **pas** de pipeline (`when: never`) : la règle 1 en crée déjà un. Sans cette règle, chaque push sur une branche avec MR lancerait **deux** pipelines identiques : minutes de runner gaspillées et résultats en double ;
3. un push sur une branche (sans MR) → pipeline ;
4. un tag (`v1.0.0`) → pipeline.

C'est le modèle officiel recommandé par GitLab pour éviter les doublons.

```yaml
variables:
  # Dev image of this branch (built by the "php-image" job), reused by all PHP jobs.
  PHP_IMAGE: $CI_REGISTRY_IMAGE/php-dev:$CI_COMMIT_REF_SLUG
  PHP_IMAGE_MAIN: $CI_REGISTRY_IMAGE/php-dev:$CI_DEFAULT_BRANCH
  API_IMAGE: $CI_REGISTRY_IMAGE/api
  COMPOSER_CACHE_DIR: $CI_PROJECT_DIR/.composer-cache
```

Les variables `CI_*` sont **prédéfinies** par GitLab :

| Variable | Exemple de valeur |
|---|---|
| `CI_REGISTRY_IMAGE` | `registry.gitlab.com/herimandranto/fety` |
| `CI_COMMIT_REF_SLUG` | `feat-stats` (nom de branche nettoyé, utilisable comme tag Docker) |
| `CI_DEFAULT_BRANCH` | `main` |
| `CI_PROJECT_DIR` | le dossier où le dépôt est cloné dans le job |
| `CI_COMMIT_SHORT_SHA` | `32ac6b2` |

Donc `PHP_IMAGE` vaut par exemple `registry.gitlab.com/herimandranto/fety/php-dev:feat-stats` : **une image de dev par branche**. `COMPOSER_CACHE_DIR` place le cache Composer **dans** le dossier du projet, parce que GitLab ne sait mettre en cache que des chemins sous `CI_PROJECT_DIR`. C'est pour cela que `.gitignore` contient `/.composer-cache/`.

### 6.3 Construire l'image de dev une fois, la réutiliser partout

C'est l'idée la plus « pro » du pipeline. Rappel — Module 1 : `api/Dockerfile` est **multi-stage**, avec une cible `frankenphp_dev` (PHP 8.4 + extensions `intl`, `pdo_pgsql`, `apcu`, `gd`, `zip`, `opcache` + Xdebug) et une cible `frankenphp_prod`. En local, tu travailles dans l'image dev.

Pourquoi ne pas utiliser une image PHP générique en CI ? Parce qu'il faudrait réinstaller les extensions à chaque job, et surtout parce que l'environnement de CI serait **différent** de l'environnement local : version de PHP, extensions, configuration `php.ini`. Le jour où un test passe en local et échoue en CI (ou l'inverse), tu perds des heures. Ici, **la CI tourne dans la même image que ton poste**.

```yaml
# ---------------------------------------------------------------------------
# Docker jobs (docker-in-docker)
# ---------------------------------------------------------------------------
.docker:
  image: docker:27
  services: [docker:27-dind]
  variables:
    DOCKER_TLS_CERTDIR: /certs
    DOCKER_BUILDKIT: '1'
  before_script:
    - echo "$CI_REGISTRY_PASSWORD" | docker login -u "$CI_REGISTRY_USER" --password-stdin "$CI_REGISTRY"
```

- **`.docker`** : un nom qui commence par un point est un **job caché** : il ne s'exécute pas, il sert de **modèle** réutilisé avec `extends:`. C'est l'équivalent d'une classe abstraite.
- **`image: docker:27`** + **`services: [docker:27-dind]`** : **Docker-in-Docker** (*dind*). Le job tourne dans un conteneur qui contient le client `docker`, et un service à côté fait tourner un démon Docker complet. Le client parle au démon pour construire des images.
- **`DOCKER_TLS_CERTDIR: /certs`** : la communication client ↔ démon est chiffrée en TLS ; les certificats sont générés dans `/certs` et partagés. C'est la configuration recommandée par GitLab.
- **`DOCKER_BUILDKIT: '1'`** : active BuildKit, le moteur de build moderne (nécessaire pour le cache inline ci-dessous).
- **`docker login`** : se connecte au registre du projet. `$CI_REGISTRY_USER` et `$CI_REGISTRY_PASSWORD` sont fournis automatiquement par GitLab pour le temps du job. `--password-stdin` évite que le mot de passe apparaisse dans la liste des processus ou dans les logs.

```yaml
php-image:
  extends: .docker
  stage: image
  script:
    # Layers come from the registry (this branch, else main): when only PHP
    # code changed, nothing is rebuilt and the job takes a few seconds.
    - docker pull "$PHP_IMAGE" || docker pull "$PHP_IMAGE_MAIN" || true
    - >
      docker build api
      --target frankenphp_dev
      --cache-from "$PHP_IMAGE"
      --cache-from "$PHP_IMAGE_MAIN"
      --build-arg BUILDKIT_INLINE_CACHE=1
      --tag "$PHP_IMAGE"
    - docker push "$PHP_IMAGE"
```

Le mécanisme de cache, étape par étape :

1. `docker pull "$PHP_IMAGE" || docker pull "$PHP_IMAGE_MAIN" || true` : on télécharge l'image de **cette branche** si elle existe, sinon celle de **main**, sinon rien (`|| true` empêche l'échec au tout premier pipeline). Le runner est une machine vierge : sans ce pull, il n'aurait aucune couche en cache.
2. `docker build api --target frankenphp_dev` : construit l'étape dev du Dockerfile, avec le dossier `api/` comme contexte.
3. `--cache-from` (deux fois) : Docker peut **réutiliser** les couches de ces images si les instructions et fichiers sont identiques. L'installation des extensions PHP (la partie lente, plusieurs minutes) n'est pas refaite.
4. `--build-arg BUILDKIT_INLINE_CACHE=1` : écrit les **métadonnées de cache** dans l'image elle-même. Sans cela, une image téléchargée ne peut pas servir de cache à BuildKit.
5. `--tag "$PHP_IMAGE"` puis `docker push` : l'image est publiée dans le registre, prête pour les jobs suivants.

Le commentaire résume le gain : « when only PHP code changed, nothing is rebuilt and the job takes a few seconds ».

`- >` est la syntaxe YAML **bloc replié** : les lignes suivantes sont jointes par des espaces. Ça permet d'écrire une longue commande sur plusieurs lignes lisibles.

### 6.4 Le modèle des jobs PHP

```yaml
# ---------------------------------------------------------------------------
# PHP jobs: run in the image above, inside api/
# ---------------------------------------------------------------------------
.php:
  image:
    name: $PHP_IMAGE
    entrypoint: ['']  # skip the container entrypoint (composer install, DB wait...)
  needs: [php-image]
  variables:
    XDEBUG_MODE: 'off'
  cache:
    key:
      files: [api/composer.lock]
    paths: [.composer-cache/]
  before_script:
    - cd api
    - composer install --prefer-dist --no-progress --no-interaction
```

- **`image: name: $PHP_IMAGE`** : chaque job PHP tourne dans l'image qu'on vient de construire.
- **`entrypoint: ['']`** : rappel — Module 1 : le script d'entrée (`docker-entrypoint.sh`) de l'image lance `composer install`, attend la base de données, exécute les migrations… En CI, on ne veut pas de tout cela au démarrage (il n'y a même pas de base dans le job `lint`, le script attendrait indéfiniment). On **remplace** l'entrypoint par rien.
- **`needs: [php-image]`** : le job attend seulement `php-image`, pas toute l'étape précédente. `needs` construit un **graphe** de dépendances (DAG) au lieu d'un enchaînement strict par étapes : les jobs démarrent dès que leurs prérequis sont prêts.
- **`XDEBUG_MODE: 'off'`** : l'image dev contient Xdebug, qui ralentit PHP d'un facteur 2 à 3. On le désactive, sauf pour la couverture (job `test`).
- **`cache:`** : `.composer-cache/` est conservé entre pipelines. La **clé** est calculée depuis `api/composer.lock` : tant que le lock ne change pas, on réutilise le même cache ; s'il change, un nouveau cache est créé. Les paquets sont alors copiés depuis le cache au lieu d'être téléchargés.
- **`before_script`** : `cd api` (tous les jobs PHP travaillent dans `api/`), puis `composer install`. `--prefer-dist` télécharge des archives (plus rapide que cloner les dépôts) ; `--no-progress` et `--no-interaction` gardent des logs propres et évitent toute question bloquante.

> [!NOTE]
> Pourquoi refaire `composer install` alors que l'image contient PHP ? Parce que l'image dev ne contient **pas** `vendor/` : en local, `vendor/` est un volume nommé (Module 1, piège de performance Windows). L'image porte l'environnement, le job installe les dépendances. Avec le cache, cela prend une dizaine de secondes.

### 6.5 Le job `lint`

```yaml
lint:
  extends: .php
  stage: quality
  script:
    - composer validate --strict --no-check-publish
    - vendor/bin/php-cs-fixer fix --dry-run --diff --show-progress=none
    - bin/console lint:yaml config --parse-tags
    - bin/console lint:twig templates
    - bin/console lint:container
    # PHPStan's Symfony extension reads the dev container
    - bin/console cache:warmup --env=dev
    - vendor/bin/phpstan analyse --no-progress --memory-limit=1G
    - bin/console doctrine:schema:validate --skip-sync
```

Ce sont les commandes de la section 5, dans l'ordre du plus rapide au plus lent : si le style est faux, on le sait en 5 secondes, sans attendre PHPStan. Le moindre code de sortie non nul arrête le job en rouge. `--show-progress=none` et `--no-progress` évitent des centaines de lignes de barres de progression dans les logs.

### 6.6 Le job `security`, non bloquant

```yaml
security:
  extends: .php
  stage: quality
  # A newly published advisory must not block unrelated work, but it shows up.
  allow_failure: true
  script:
    - composer audit --locked
```

**`allow_failure: true`** : si le job échoue, il apparaît en **orange** (avertissement), mais le pipeline continue et peut être vert. Le commentaire donne la raison : une faille publiée **aujourd'hui** dans une dépendance ne doit pas empêcher de fusionner une correction de faute de frappe dans un e-mail. Mais elle doit être **visible**, et traitée rapidement. C'est un compromis classique ; certaines équipes le rendent bloquant sur `main` uniquement.

### 6.7 Le job `test`, avec PostgreSQL et couverture

```yaml
test:
  extends: .php
  stage: test
  needs: [php-image, lint]
  services:
    - name: postgres:16-alpine
      alias: database  # host name used by DATABASE_URL / LOCK_DSN in .env
  variables:
    POSTGRES_USER: app
    POSTGRES_PASSWORD: app
    POSTGRES_DB: fety
    XDEBUG_MODE: coverage
```

- **`needs: [php-image, lint]`** : on ne lance pas les tests (le job le plus long) si le lint a échoué. Inutile de consommer des minutes de runner sur un code qui sera refusé de toute façon.
- **`services`** : GitLab démarre un conteneur `postgres:16-alpine` à côté du job. **`alias: database`** : le conteneur est joignable sous le nom d'hôte `database`… exactement le nom du service dans `compose.yaml`, donc exactement le nom utilisé dans `DATABASE_URL` du fichier `.env` (`postgresql://app:app@database:5432/fety`). Résultat : **aucune** variable à surcharger, la configuration locale fonctionne telle quelle en CI.
- **`POSTGRES_USER/PASSWORD/DB`** : les variables du job sont aussi transmises au service ; l'image officielle PostgreSQL les utilise pour créer l'utilisateur et la base au démarrage. Mêmes valeurs qu'en local.
- **`XDEBUG_MODE: coverage`** : on réactive Xdebug, en mode couverture seulement, pour mesurer quelles lignes de `src/` sont exécutées par les tests.

```yaml
  script:
    - bin/console lexik:jwt:generate-keypair --skip-if-exists
    # Migrations and entity mapping must describe the same schema.
    - bin/console doctrine:database:create --env=test --if-not-exists
    - bin/console doctrine:migrations:migrate --env=test --no-interaction
    - bin/console doctrine:schema:validate --env=test
    - >
      vendor/bin/phpunit
      --colors=never
      --log-junit junit.xml
      --coverage-text
      --coverage-cobertura coverage.xml
```

1. **`lexik:jwt:generate-keypair --skip-if-exists`** : les clés JWT (Module 3) ne sont **jamais** versionnées (ce sont des secrets). En CI, on en génère une paire jetable. `--skip-if-exists` rend la commande inoffensive si elles existent déjà.
2. **Création et migration** de la base de test, comme en local.
3. **`doctrine:schema:validate --env=test`** (sans `--skip-sync` cette fois) : après les migrations, la base doit **exactement** correspondre au mapping. Le commentaire le dit : « Migrations and entity mapping must describe the same schema. » Une colonne ajoutée dans une entité sans migration fait échouer le pipeline ici, avec un message clair, au lieu d'une erreur SQL obscure en production.
4. **PHPUnit** avec trois sorties :
   - `--log-junit junit.xml` : un rapport au format **JUnit XML**, le format standard que GitLab sait lire ;
   - `--coverage-text` : un résumé de couverture dans les logs (`Lines: 87.42% (1234/1412)`) ;
   - `--coverage-cobertura coverage.xml` : la couverture détaillée au format **Cobertura**, ligne par ligne.

```yaml
  coverage: '/^\s*Lines:\s*(\d+\.\d+)%/'
  artifacts:
    when: always
    expire_in: 1 week
    reports:
      junit: api/junit.xml
      coverage_report:
        coverage_format: cobertura
        path: api/coverage.xml
```

- **`coverage:`** : une expression régulière que GitLab applique aux logs du job. Elle capture le pourcentage de la ligne `Lines: 87.42%` produite par `--coverage-text`. GitLab affiche alors ce pourcentage sur le job, sur la MR, et peut tracer son évolution et afficher un badge.
- **`artifacts: when: always`** : on garde les rapports **même si les tests échouent**. C'est justement quand ils échouent qu'on veut les lire !
- **`expire_in: 1 week`** : les artefacts sont supprimés après une semaine (espace disque).
- **`reports: junit:`** : GitLab lit le rapport JUnit et affiche, **dans la MR**, la liste des tests en échec avec leur message, sans fouiller les logs.
- **`coverage_report:`** : GitLab lit le Cobertura et colore, **dans le diff de la MR**, les lignes modifiées couvertes (vert) ou non couvertes (rouge) par les tests. Le relecteur voit immédiatement si le nouveau code est testé.

Les chemins sont `api/junit.xml` (et non `junit.xml`) parce que les artefacts sont relatifs à la racine du projet, alors que PHPUnit a tourné dans `api/`. Ces fichiers sont dans `.gitignore`, pour ne jamais les committer par erreur après un essai local.

> [!ATTENTION]
> Si le job échoue avec `SQLSTATE[08006] could not translate host name "database"`, c'est que l'`alias` du service manque ou est mal orthographié. Si tu vois `Unable to find the key ... jwt/private.pem`, c'est que la génération des clés JWT a été oubliée.

### 6.8 L'image de production

```yaml
# ---------------------------------------------------------------------------
# Production image: always built (the Dockerfile must stay valid),
# pushed only from the default branch.
# ---------------------------------------------------------------------------
api-image:
  extends: .docker
  stage: build
  needs: [test]
  script:
    - docker pull "$API_IMAGE:latest" || true
    - >
      docker build api
      --target frankenphp_prod
      --cache-from "$API_IMAGE:latest"
      --build-arg BUILDKIT_INLINE_CACHE=1
      --tag "$API_IMAGE:$CI_COMMIT_SHORT_SHA"
      --tag "$API_IMAGE:latest"
    - |
      if [ "$CI_COMMIT_BRANCH" = "$CI_DEFAULT_BRANCH" ]; then
        docker push "$API_IMAGE:$CI_COMMIT_SHORT_SHA"
        docker push "$API_IMAGE:latest"
      fi
```

- L'image de production est **construite sur toutes les branches** : si quelqu'un casse le Dockerfile de prod (une extension oubliée, un `COPY` vers un fichier supprimé), on le sait dans la MR, pas le jour du déploiement. Le commentaire : « always built (the Dockerfile must stay valid) ».
- Elle n'est **poussée** que depuis la branche par défaut (`main`) : on ne remplit pas le registre d'images de branches de travail.
- **Deux tags** : `$CI_COMMIT_SHORT_SHA` (immuable : on sait exactement quel commit tourne en production, et on peut revenir à une version précise) et `latest` (pratique, mais mouvant).
- `- |` est le **bloc littéral** YAML : les retours à la ligne sont conservés, on peut écrire un petit script shell.

### 6.9 Le front, en parallèle

```yaml
# ---------------------------------------------------------------------------
# Front (React + Vite): type check and production build
# ---------------------------------------------------------------------------
front:
  stage: quality
  image: node:22-alpine
  needs: []
  cache:
    key:
      files: [front/package-lock.json]
    paths: [.npm/]
  script:
    - cd front
    - npm ci --cache ../.npm --prefer-offline --no-audit
    - npm run build
  artifacts:
    expire_in: 1 week
    paths: [front/dist/]
```

`needs: []` (liste vide) : le job n'attend **rien**, il démarre immédiatement, en parallèle de `php-image`. Le front n'a pas besoin de l'image PHP. `npm ci` installe exactement ce qu'il y a dans `package-lock.json` (contrairement à `npm install`, qui peut le modifier). `npm run build` lance la vérification TypeScript puis le build Vite (Module 10). Le build `front/dist/` est gardé en artefact. Le cache `.npm/` est aussi dans `.gitignore` (`/.npm/`).

> [!NOTE]
> Au commit `32ac6b2`, le dossier `front/` n'existait pas encore (il arrive au commit suivant, `0ee2850`). Le job `front` a été préparé à l'avance ; dans ton dépôt `fety-tuto`, ajoute-le au Module 10.

### 6.10 Valider le fichier avant de pousser

Une erreur d'indentation dans `.gitlab-ci.yml` empêche la création du pipeline. Deux réflexes :

- sur GitLab, **Build → Pipeline editor** valide le fichier et affiche le graphe des jobs ;
- en local, au moins la syntaxe YAML :

```bash
docker compose exec php bin/console lint:yaml ../.gitlab-ci.yml
```

(La commande est lancée depuis `api/` dans le conteneur ; adapte le chemin si la racine du dépôt n'est pas montée dans le conteneur. Sinon, colle le fichier dans le Pipeline editor.)

## 7. Le miroir GitHub Actions (`.github/workflows/ci.yml`)

### 7.1 Pourquoi deux CI ?

Fety est poussé vers **deux** plateformes (section 8). GitLab est souvent utilisé en entreprise (auto-hébergé), GitHub est la vitrine publique d'un portfolio : un recruteur regarde ton profil GitHub et voit la coche verte des Actions. Le commit `32ac6b2` écrit donc un **miroir** : les mêmes contrôles, adaptés au vocabulaire et aux outils de GitHub. Le README le résume : « mêmes contrôles ; PHP via `setup-php` au lieu de l'image dev, couverture pcov, image prod poussée sur GHCR depuis `main` ».

Correspondance des concepts :

| GitLab CI | GitHub Actions |
|---|---|
| pipeline | workflow run |
| stage + job | job (les étapes sont remplacées par `needs`) |
| `script:` | `steps:` avec `run:` |
| job caché + `extends:` | actions réutilisables (`uses:`) |
| `services:` + `alias` | `services:` + `ports` (sur `localhost`) |
| `allow_failure: true` | `continue-on-error: true` |
| registre GitLab | **GHCR** (GitHub Container Registry, `ghcr.io`) |
| `CI_REGISTRY_PASSWORD` | `secrets.GITHUB_TOKEN` |

### 7.2 L'en-tête

```yaml
# Fety — CI pipeline (GitHub Actions). Mirror of .gitlab-ci.yml.
#
#   lint      coding standard, static analysis, Symfony linters
#   security  composer audit (non-blocking)
#   test      PHPUnit against a real PostgreSQL 16, with coverage
#   image     production image (FrankenPHP worker mode); pushed to GHCR from main only

name: CI

on:
  push:
    branches: [main]
  pull_request:

concurrency:
  group: ci-${{ github.ref }}
  cancel-in-progress: true

permissions:
  contents: read

defaults:
  run:
    working-directory: api

env:
  # Same extensions as api/Dockerfile
  PHP_VERSION: '8.4'
  PHP_EXTENSIONS: apcu, intl, opcache, zip, pdo_pgsql, gd
```

- **`on:`** : le workflow se déclenche sur un push vers `main` et sur toute **pull request**. Pas sur chaque push de branche : la PR couvre ce cas, sans doublon (même idée que les `workflow: rules` de GitLab).
- **`concurrency`** : un seul run à la fois par référence (`github.ref`, par exemple `refs/pull/12/merge`). `cancel-in-progress: true` **annule** le run précédent quand tu pousses un nouveau commit sur la même PR. Inutile de finir de tester un commit déjà remplacé.
- **`permissions: contents: read`** : le principe du **moindre privilège**. Par défaut, le jeton `GITHUB_TOKEN` d'un workflow peut avoir des droits d'écriture larges. On le restreint à la lecture du code ; seul le job `image` demandera en plus d'écrire des paquets.
- **`defaults: run: working-directory: api`** : toutes les commandes `run:` s'exécutent dans `api/`, l'équivalent du `cd api` de GitLab.
- **`env:`** : la version de PHP et les extensions. Le commentaire « Same extensions as api/Dockerfile » est crucial : ici, on **n'utilise pas** l'image Docker du projet, il faut donc garder cette liste synchronisée à la main avec la ligne `install-php-extensions` du Dockerfile.

> [!NOTE]
> Pourquoi ne pas réutiliser l'image dev, comme sur GitLab ? On pourrait (avec `container:` dans un job et GHCR). Mais `shivammathur/setup-php` installe PHP et ses extensions directement sur le runner en quelques secondes, avec un cache, et c'est l'approche standard de l'écosystème PHP sur GitHub. On échange un peu de fidélité à l'environnement local contre de la simplicité. Les deux choix se défendent ; le GitLab est plus « pur », le GitHub plus « idiomatique ».

### 7.3 Le job `lint`

```yaml
jobs:
  lint:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: ${{ env.PHP_VERSION }}
          extensions: ${{ env.PHP_EXTENSIONS }}
          tools: composer:v2
          coverage: none
      - uses: ramsey/composer-install@v3
        with:
          working-directory: api
      - run: composer validate --strict --no-check-publish
      - run: vendor/bin/php-cs-fixer fix --dry-run --diff --show-progress=none
      - run: bin/console lint:yaml config --parse-tags
      - run: bin/console lint:twig templates
      - run: bin/console lint:container
      # PHPStan's Symfony extension reads the dev container
      - run: bin/console cache:warmup --env=dev
      - run: vendor/bin/phpstan analyse --no-progress --memory-limit=1G --error-format=github
      - run: bin/console doctrine:schema:validate --skip-sync
```

- **`runs-on: ubuntu-latest`** : une machine virtuelle Ubuntu fournie par GitHub, neuve pour chaque job.
- **`actions/checkout@v4`** : clone le dépôt. Sur GitHub, rien n'est cloné automatiquement.
- **`shivammathur/setup-php@v2`** : l'action de référence pour installer PHP. `tools: composer:v2` installe Composer ; `coverage: none` n'installe ni Xdebug ni pcov (plus rapide).
- **`ramsey/composer-install@v3`** : lance `composer install` **avec un cache** automatique basé sur `composer.lock`. `working-directory: api` est nécessaire ici : la clé `defaults.run` ne s'applique qu'aux étapes `run:`, pas aux actions `uses:`.
- **Les versions des actions sont épinglées** (`@v4`, `@v2`, `@v3`) : sans version, une mise à jour de l'action pourrait casser ton pipeline du jour au lendemain. (Les équipes très exigeantes épinglent même le SHA exact du commit de l'action.)
- **`--error-format=github`** : PHPStan émet ses erreurs dans le format des **annotations** GitHub. Elles s'affichent directement **sur la ligne fautive**, dans l'onglet « Files changed » de la PR. C'est l'équivalent du rapport JUnit de GitLab, pour PHPStan.

Remarque : il n'y a pas de `XDEBUG_MODE: off` ici : `coverage: none` n'installe tout simplement pas Xdebug.

### 7.4 Le job `security`

```yaml
  security:
    runs-on: ubuntu-latest
    # A newly published advisory must not block unrelated work, but it shows up.
    continue-on-error: true
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: ${{ env.PHP_VERSION }}
          tools: composer:v2
          coverage: none
      - run: composer audit --locked
```

Pas de `composer install` : `--locked` lit seulement `composer.lock`. Pas d'extensions non plus : `composer audit` n'exécute pas le code de l'application. Le job est donc très rapide. `continue-on-error: true` est l'équivalent de `allow_failure`.

### 7.5 Le job `test`

```yaml
  test:
    runs-on: ubuntu-latest
    needs: lint
    services:
      postgres:
        image: postgres:16-alpine
        env:
          POSTGRES_USER: app
          POSTGRES_PASSWORD: app
          POSTGRES_DB: fety
        ports: ['5432:5432']
        options: >-
          --health-cmd "pg_isready -U app"
          --health-interval 5s
          --health-timeout 5s
          --health-retries 10
    env:
      # Jobs run on the host, not in compose: the database is on localhost.
      DATABASE_URL: postgresql://app:app@127.0.0.1:5432/fety?serverVersion=16&charset=utf8
      LOCK_DSN: postgresql+advisory://app:app@127.0.0.1:5432/fety
```

Différence majeure avec GitLab : le job tourne **directement sur la machine** (pas dans un conteneur), alors que PostgreSQL tourne dans un conteneur. On **publie** donc le port (`ports: ['5432:5432']`) et on se connecte à `127.0.0.1`. Le nom d'hôte `database` du `.env` n'existe pas ici : le commentaire « Jobs run on the host, not in compose: the database is on localhost » explique pourquoi on **surcharge** `DATABASE_URL` et `LOCK_DSN`.

Rappel — Module 5 : `LOCK_DSN` configure le composant Lock avec les **verrous consultatifs** (*advisory locks*) de PostgreSQL. Il pointe aussi vers la base : il faut donc le surcharger aussi. Oublier `LOCK_DSN` donnerait une erreur seulement dans les tests qui prennent un verrou : un bug difficile à comprendre.

Les variables d'environnement réelles ont priorité sur le fichier `.env` (rappel — Module 1 : `.env` ne fournit que des valeurs par défaut).

**`options: --health-cmd ...`** : un **contrôle de santé**. GitHub attend que `pg_isready` réponde avant de lancer les étapes. Sans cela, la première commande (`doctrine:database:create`) pourrait partir avant que PostgreSQL accepte les connexions, et échouer une fois sur trois : un **test instable** (*flaky*), le pire ennemi d'une CI.

```yaml
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: ${{ env.PHP_VERSION }}
          extensions: ${{ env.PHP_EXTENSIONS }}
          tools: composer:v2
          coverage: pcov
      - uses: ramsey/composer-install@v3
        with:
          working-directory: api
      - run: bin/console lexik:jwt:generate-keypair --skip-if-exists
      # Migrations and entity mapping must describe the same schema.
      - run: bin/console doctrine:database:create --env=test --if-not-exists
      - run: bin/console doctrine:migrations:migrate --env=test --no-interaction
      - run: bin/console doctrine:schema:validate --env=test
      - run: vendor/bin/phpunit --colors=never --log-junit junit.xml --coverage-text --coverage-cobertura coverage.xml
```

**`coverage: pcov`** : **pcov** est une extension PHP qui ne fait **qu'une** chose : mesurer la couverture de code. Xdebug fait aussi le débogage pas à pas et le profilage, ce qui le rend bien plus lent. Pour la CI, pcov est souvent 2 à 5 fois plus rapide. PHPUnit utilise automatiquement le pilote disponible. (Sur GitLab, on garde Xdebug parce qu'il est déjà dans l'image dev : on évite de modifier l'image pour la CI.)

Les étapes de préparation sont **identiques** au GitLab : clés JWT, base, migrations, validation du schéma, PHPUnit.

```yaml
      - name: Coverage summary
        if: always()
        run: |
          {
            echo '### Coverage'
            grep -m1 -oE 'line-rate="[0-9.]+"' coverage.xml | awk -F'"' '{printf "Lines: %.2f%%\n", $2*100}'
          } >> "$GITHUB_STEP_SUMMARY"
      - uses: actions/upload-artifact@v4
        if: always()
        with:
          name: test-reports
          path: |
            api/junit.xml
            api/coverage.xml
          retention-days: 7
```

GitHub n'a pas d'équivalent natif au `coverage:` de GitLab. On fabrique donc un **résumé** :

- `$GITHUB_STEP_SUMMARY` est un fichier spécial : tout ce qu'on y écrit en Markdown s'affiche sur la page du run ;
- `grep -m1 -oE 'line-rate="[0-9.]+"' coverage.xml` : extrait la **première** occurrence de l'attribut `line-rate` du rapport Cobertura (le taux global, entre 0 et 1, par exemple `line-rate="0.8742"`) ;
- `awk -F'"' '{printf "Lines: %.2f%%\n", $2*100}'` : découpe sur les guillemets, prend le 2e morceau (`0.8742`), le multiplie par 100 et affiche `Lines: 87.42%` ;
- les accolades `{ ... } >> fichier` regroupent les deux sorties dans une seule redirection ;
- `if: always()` : l'étape s'exécute même si les tests ont échoué (équivalent de `when: always`).

`actions/upload-artifact@v4` conserve les deux rapports 7 jours, téléchargeables depuis la page du run.

### 7.6 Le job `image`, poussé sur GHCR

```yaml
  image:
    runs-on: ubuntu-latest
    needs: test
    permissions:
      contents: read
      packages: write
    steps:
      - uses: actions/checkout@v4
      - uses: docker/setup-buildx-action@v3
      - uses: docker/login-action@v3
        if: github.ref == 'refs/heads/main'
        with:
          registry: ghcr.io
          username: ${{ github.actor }}
          password: ${{ secrets.GITHUB_TOKEN }}
      - id: meta
        uses: docker/metadata-action@v5
        with:
          images: ghcr.io/${{ github.repository }}/api
          tags: |
            type=sha
            type=raw,value=latest,enable={{is_default_branch}}
      # Always built (the Dockerfile must stay valid), pushed only from main.
      - uses: docker/build-push-action@v6
        with:
          context: api
          target: frankenphp_prod
          push: ${{ github.ref == 'refs/heads/main' }}
          tags: ${{ steps.meta.outputs.tags }}
          labels: ${{ steps.meta.outputs.labels }}
          cache-from: type=gha
          cache-to: type=gha,mode=max
```

- **`permissions: packages: write`** : ce job, et lui seul, peut publier dans GHCR.
- **`docker/setup-buildx-action`** : installe **Buildx**, le client de BuildKit, nécessaire pour le cache GitHub.
- **`docker/login-action`**, seulement sur `main` (`if:`) : connexion à `ghcr.io` avec le `GITHUB_TOKEN` automatique. Aucun secret à créer.
- **`docker/metadata-action`** (`id: meta`) : calcule les tags et labels de l'image. `type=sha` donne un tag `sha-32ac6b2` ; `type=raw,value=latest,enable={{is_default_branch}}` ajoute `latest` uniquement sur la branche par défaut. Les étapes suivantes lisent le résultat via `steps.meta.outputs.tags`.
- **`docker/build-push-action`** : construit la cible `frankenphp_prod` du dossier `api`. `push:` vaut `true` seulement sur `main`, exactement comme le `if` du GitLab.
- **`cache-from/cache-to: type=gha`** : le cache des couches Docker est stocké dans le **cache de GitHub Actions** (et non dans le registre). `mode=max` met en cache **toutes** les couches, y compris celles des étapes intermédiaires du multi-stage.

`ghcr.io/${{ github.repository }}/api` donne par exemple `ghcr.io/herimandranto/fety/api` (GHCR exige des minuscules ; `metadata-action` s'en charge).

### 7.7 Le job `front`

```yaml
  front:
    runs-on: ubuntu-latest
    defaults:
      run:
        working-directory: front
    steps:
      - uses: actions/checkout@v4
      - uses: actions/setup-node@v4
        with:
          node-version: 22
          cache: npm
          cache-dependency-path: front/package-lock.json
      - run: npm ci --no-audit
      - run: npm run build
```

Le `defaults` du job **remplace** celui du workflow : ses commandes tournent dans `front/`. `setup-node` gère lui-même le cache npm, basé sur `front/package-lock.json`. Pas de `needs` : il démarre tout de suite, en parallèle de `lint`.

### 7.8 Les deux pipelines côte à côte

```text
 GitLab                                     GitHub
 ------                                     ------
 php-image (dind, registry cache)           (rien : setup-php sur chaque job)
 lint      (image dev, Xdebug off)          lint      (setup-php, coverage none)
 security  (allow_failure)                  security  (continue-on-error)
 test      (service alias "database",       test      (service + port 5432,
            Xdebug coverage,                           DATABASE_URL 127.0.0.1,
            junit + cobertura dans la MR)              pcov, résumé + artefacts)
 api-image (registre GitLab, main)          image     (GHCR, main, cache gha)
 front     (node:22-alpine)                 front     (setup-node 22)
```

**Point de contrôle** : crée les deux fichiers dans `fety-tuto` (`.gitlab-ci.yml` à la racine, `.github/workflows/ci.yml`), complète `.gitignore`, puis commite :

```bash
git add .gitlab-ci.yml .github/workflows/ci.yml .gitignore
git commit -m "ci: GitLab CI and GitHub Actions pipelines (lint, PHPStan, tests with coverage, prod image)"
```

## 8. Un dépôt, deux remotes : GitLab et GitHub

### 8.1 Rappel : qu'est-ce qu'un remote ?

Rappel — Tome 1, module Git : un **remote** est un dépôt distant enregistré sous un nom (par convention `origin`). `git push origin main` envoie la branche `main` vers ce dépôt. Un remote a **une URL de lecture** (*fetch*, utilisée par `git fetch` / `git pull`) et **une ou plusieurs URL d'écriture** (*push*).

C'est cette dernière possibilité qu'utilise Fety. Dans le dépôt de référence :

```bash
git remote -v
```

Résultat :

```text
origin  https://github.com/Herimandranto/Fety.git (fetch)
origin  https://gitlab.com/Herimandranto/fety.git (push)
origin  https://github.com/Herimandranto/Fety.git (push)
```

Un seul remote `origin`, qui **lit** depuis GitHub et **écrit vers les deux**. Un seul `git push` met à jour GitLab et GitHub, et donc déclenche les deux CI.

### 8.2 La mise en place

Supposons que ton dépôt `fety-tuto` pointe déjà vers GitHub :

```bash
git remote -v
```

```text
origin  https://github.com/<toi>/fety-tuto.git (fetch)
origin  https://github.com/<toi>/fety-tuto.git (push)
```

Crée d'abord le projet vide sur GitLab.com (**New project → Create blank project**). Puis ajoute les URL de push. Attention à un détail de Git : dès qu'on ajoute **une** URL de push explicite, l'URL de fetch n'est **plus** utilisée pour le push. Il faut donc ajouter **les deux** :

```bash
git remote set-url --add --push origin https://gitlab.com/<toi>/fety-tuto.git
git remote set-url --add --push origin https://github.com/<toi>/fety-tuto.git
git remote -v
```

Résultat attendu :

```text
origin  https://github.com/<toi>/fety-tuto.git (fetch)
origin  https://gitlab.com/<toi>/fety-tuto.git (push)
origin  https://github.com/<toi>/fety-tuto.git (push)
```

Si tu n'avais ajouté que GitLab, `git push` n'irait **plus** sur GitHub, sans aucun message. Vérifie toujours avec `git remote -v`.

Ensuite :

```bash
git push origin main
```

Git pousse vers chaque URL **l'une après l'autre**, et affiche deux blocs de sortie. Sous Windows, le gestionnaire d'identifiants (*Git Credential Manager*) te demandera de te connecter une fois à chaque plateforme, puis retiendra les jetons.

> [!NOTE]
> Une alternative est d'avoir **deux remotes** distincts (`origin` pour GitHub, `gitlab` pour GitLab) et de pousser deux fois (`git push origin main && git push gitlab main`). C'est plus explicite, mais on oublie facilement l'un des deux. Une autre alternative est la fonction **mirroring** de GitLab (GitLab récupère automatiquement depuis GitHub) : pratique, mais les pipelines GitLab se lancent alors en différé. Le double push garde le contrôle local.

### 8.3 Le cas réel : le push GitLab refusé

Lors du premier double push de Fety, GitHub a accepté… et GitLab a refusé. La sortie ressemblait à ceci :

```text
To https://gitlab.com/Herimandranto/fety.git
 ! [rejected]        main -> main (fetch first)
error: failed to push some refs to 'https://gitlab.com/Herimandranto/fety.git'
hint: Updates were rejected because the remote contains work that you do not
hint: have locally. This is usually caused by another repository pushing
hint: to the same ref.
```

**Diagnostic.** À la création du projet GitLab, la case « Initialize repository with a README » était cochée (c'est le choix par défaut). GitLab a donc créé un **commit initial** contenant un `README.md`, sur sa branche `main`. Les deux historiques n'ont aucun ancêtre commun :

```text
 local / GitHub :   e10a826 -- 016fb7a -- ... -- 32ac6b2      (main)

 GitLab :           f00d123 "Initial commit" (README.md)      (main)
```

Un push n'est accepté que s'il est une **avance rapide** (*fast-forward*) : le commit distant doit être un ancêtre du commit local. Ici, `f00d123` n'est pas dans ton historique : Git refuse pour ne pas **écraser** un travail distant (« fetch first »).

**Pourquoi ne pas simplement faire `git pull` ?** Parce que le `pull` fusionnerait deux historiques sans rapport (Git refuse d'ailleurs, avec `fatal: refusing to merge unrelated histories`, sauf option `--allow-unrelated-histories`). On obtiendrait un commit de fusion inutile et un `README.md` de GitLab en conflit avec le tien. Et comme `origin` **lit** depuis GitHub, un `git pull` ne récupérerait même pas le commit de GitLab. Ce commit README ne contient rien de précieux : la bonne solution est de le **remplacer** par ton historique, c'est-à-dire de forcer le push… vers GitLab seulement.

**Deuxième obstacle : la branche protégée.** Sur GitLab, la branche par défaut (`main`) est **protégée** dès la création du projet : personne, pas même le propriétaire (*Maintainer*), ne peut y faire de push forcé. Un `--force` est refusé :

```text
remote: GitLab: You are not allowed to force push code to a protected branch on this project.
 ! [remote rejected] main -> main (pre-receive hook declined)
```

La procédure propre :

1. Sur GitLab : **Settings → Repository → Protected branches**, sur la ligne `main`, active **Allowed to force push** (ou retire temporairement la protection).
2. Pousse en forçant, **vers l'URL GitLab uniquement**, avec `--force-with-lease` :

```bash
git fetch https://gitlab.com/<toi>/fety-tuto.git main
git push --force-with-lease=main:FETCH_HEAD https://gitlab.com/<toi>/fety-tuto.git main
```

3. **Remets la protection** (désactive « Allowed to force push »).
4. Vérifie qu'un `git push origin main` normal passe maintenant vers les deux URL.

Pourquoi pousser vers l'URL et pas vers `origin` ? Parce que `git push --force origin main` forcerait aussi vers **GitHub**. Ici, c'est sans effet (GitHub est déjà identique), mais prendre l'habitude de forcer vers « tout » est dangereux.

### 8.4 `--force` contre `--force-with-lease`

| Option | Comportement |
|---|---|
| `--force` | « Remplace la branche distante par la mienne, quoi qu'il y ait dessus. » |
| `--force-with-lease` | « Remplace-la, **à condition** qu'elle soit encore là où je crois qu'elle est. » |

Avec `--force-with-lease=main:FETCH_HEAD`, Git vérifie que la branche `main` distante pointe toujours sur le commit qu'on vient de récupérer (`FETCH_HEAD`, le commit README). Si, entre ton `fetch` et ton `push`, quelqu'un a poussé un vrai travail sur GitLab, le push est **refusé** au lieu d'effacer ce travail. C'est un **verrou optimiste** : exactement la même idée que les numéros de version contre les mises à jour perdues dans une base de données (Module 5).

Avec un `--force-with-lease` **sans** valeur, Git compare avec la branche de suivi locale (`origin/main`). Comme notre `origin` lit depuis GitHub, cette référence ne dit rien de l'état de GitLab : d'où la forme explicite avec le commit attendu.

> [!ATTENTION]
> Règle de survie en équipe : **jamais** de push forcé sur une branche partagée (`main`) sans prévenir, et toujours `--force-with-lease` plutôt que `--force`. Le meilleur moyen d'éviter toute cette histoire : à la création d'un projet GitLab ou GitHub destiné à recevoir un dépôt existant, **décocher** « Initialize repository with a README ».

## 9. Tester ce qu'on a construit

### 9.1 Faire échouer la CI exprès

Une CI qui n'a jamais été rouge n'a jamais prouvé qu'elle sait l'être. Sur une branche jetable (`git switch -c test-ci`), introduis successivement :

1. un défaut de style (supprime un `declare(strict_types=1);`) → `lint` rouge sur `php-cs-fixer` ;
2. un bug de type (`$event->getStartsAt()->format('Y')` dans un service) → `lint` rouge sur PHPStan ;
3. une colonne ajoutée à une entité sans migration → `test` rouge sur `doctrine:schema:validate` ;
4. une assertion fausse dans un test → `test` rouge, et l'échec affiché dans l'onglet **Tests** de la MR GitLab.

Pousse, ouvre une MR (GitLab) et une PR (GitHub), observe. Puis supprime la branche.

### 9.2 Ce que tu dois voir quand tout est vert

Sur GitLab, **Build → Pipelines** : `php-image` ✓, `lint` ✓, `security` ✓ (ou ⚠ orange s'il y a un avis), `test` ✓ avec un pourcentage de couverture, `api-image` ✓, `front` ✓. Dans la MR : un widget « Test summary » et la couverture dans le diff.

Sur GitHub, l'onglet **Actions** : un run « CI » avec cinq jobs verts, et dans le résumé du job `test`, la section « Coverage » avec `Lines: xx.xx%`.

Sur la branche `main` : l'image dans **Deploy → Container Registry** (GitLab) et dans **Packages** (GitHub).

> [!ASTUCE]
> Le premier pipeline GitLab est le plus long (construction complète de l'image dev, plusieurs minutes). Les suivants réutilisent les couches : `php-image` passe à quelques secondes. Si ce n'est pas le cas, vérifie le `--build-arg BUILDKIT_INLINE_CACHE=1`.

## Ce qu'un recruteur peut te demander

**1. Comment isoles-tu les tests qui écrivent en base ?**
Avec DAMA DoctrineTestBundle : chaque test tourne dans une transaction annulée à la fin, avec une connexion statique partagée entre les redémarrages du noyau. C'est beaucoup plus rapide que vider les tables. Limite : on ne peut pas tester une vraie concurrence entre connexions ; pour ça, j'ai une commande qui lance de vrais processus parallèles.

**2. Unitaire, intégration ou fonctionnel : comment choisis-tu ?**
Calcul pur → unitaire. SQL, verrous, configuration Symfony → intégration avec la vraie base. Contrat HTTP, droits d'accès, effets de bord → test API. Pour une API dont la valeur est dans la sécurité et la concurrence, j'accepte d'avoir beaucoup de tests API.

**3. Donne un piège de test que tu as rencontré.**
Le client de test d'API Platform est un service partagé : un deuxième `clientAs()` change l'identité de toutes les variables Client. Ou le transport Messenger in-memory vidé au reboot du noyau : il faut exécuter le worker juste après la requête, avec un `ReceivedStamp`.

**4. Que vérifie ta CI, et dans quel ordre ?**
Construction de l'image dev, puis lint (composer validate, CS-Fixer, linters YAML/Twig/conteneur, PHPStan niveau 8, mapping), audit de sécurité non bloquant, tests sur un vrai PostgreSQL avec validation du schéma après migrations et couverture, et enfin l'image de production, construite partout mais poussée seulement depuis main.

**5. Pourquoi faire tourner la CI GitLab dans l'image Docker du projet ?**
Pour que la CI ait exactement le même PHP, les mêmes extensions et la même configuration qu'en local. Avec le cache de registre, le job ne reconstruit rien quand seul le code PHP change.

**6. Pourquoi `composer audit` n'est-il pas bloquant ?**
Une faille publiée aujourd'hui dans une dépendance ne doit pas bloquer une correction sans rapport, mais elle doit être visible. Il m'a d'ailleurs signalé de vraies CVE dans Symfony et Twig, corrigées par une mise à jour de patch.

**7. Différence entre `--force` et `--force-with-lease` ?**
`--force` écrase la branche distante sans condition. `--force-with-lease` ne l'écrase que si elle est toujours au commit attendu : si quelqu'un a poussé entre-temps, le push est refusé. C'est un verrou optimiste.

**8. Comment pousses-tu vers GitLab et GitHub en même temps ?**
Un remote `origin` avec une URL de fetch et deux URL de push (`git remote set-url --add --push`, en ajoutant les deux). Un seul `git push` met à jour les deux plateformes et déclenche les deux CI.

## Résumé du module

- Les tests de Fety sont rangés par niveau (`Unit`, `Integration`, `Api`) puis par domaine. Chaque règle est testée au niveau le plus bas qui la prouve vraiment.
- `phpunit.dist.xml` est strict : dépréciations, notices et avertissements de **ton** code font échouer la suite ; `MAILER_DSN` est forcé à `null://`.
- DAMA (transaction annulée par test, connexion statique) + Foundry (factories lisibles, états) donnent une base propre et rapide.
- `ApiTestCase` : cache vidé en `setUp`, client en `https://`, `clientAs()` appelé juste avant chaque requête. `CheckoutTestCase::runWorker()` joue le worker avec `ReceivedStamp`.
- PHPStan niveau 8 analyse `src` et `tests` avec les extensions Symfony (conteneur dev compilé) et Doctrine (vrai mapping). PHP-CS-Fixer impose `@Symfony`, `strict_types`, comparaisons strictes.
- `composer validate`, `composer audit --locked`, `lint:yaml`, `lint:twig`, `lint:container`, `doctrine:schema:validate` complètent les contrôles.
- `.gitlab-ci.yml` : règles de workflow sans doublon, image dev construite en dind et mise en cache dans le registre, jobs PHP dans cette image, PostgreSQL en service avec l'alias `database`, rapports JUnit et Cobertura dans les MR, image de prod construite partout, poussée depuis `main`.
- `.github/workflows/ci.yml` : même contrôles avec `setup-php`, `composer-install`, pcov, service PostgreSQL sur `127.0.0.1`, annotations PHPStan, résumé de couverture, image sur GHCR avec cache `gha`, moindre privilège.
- Double remote : une URL de fetch, deux URL de push. Push refusé par un commit README initial et une branche protégée → autoriser temporairement le push forcé, `--force-with-lease` vers GitLab seul, remettre la protection.

## Mémo des commandes

| Commande | Rôle |
|---|---|
| `docker compose exec php bin/console doctrine:database:create --env=test --if-not-exists` | crée la base de test |
| `docker compose exec php bin/console doctrine:migrations:migrate --env=test --no-interaction` | migre la base de test |
| `docker compose exec php bin/phpunit` | lance toute la suite |
| `docker compose exec php bin/phpunit --filter NomDuTest` | lance un test |
| `docker compose exec php bin/phpunit --coverage-text` | couverture (Xdebug actif : `-e XDEBUG_MODE=coverage`) |
| `docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff` | vérifie le style |
| `docker compose exec php vendor/bin/php-cs-fixer fix` | corrige le style |
| `docker compose exec php bin/console cache:warmup --env=dev` | prépare le conteneur pour PHPStan |
| `docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G` | analyse statique |
| `docker compose exec php composer validate --strict --no-check-publish` | cohérence `composer.json` / lock |
| `docker compose exec php composer audit --locked` | failles connues des dépendances |
| `docker compose exec php bin/console lint:container` | types des services |
| `docker compose exec php bin/console doctrine:schema:validate` | mapping ↔ base |
| `git remote set-url --add --push origin <url>` | ajoute une URL de push |
| `git push --force-with-lease=main:<sha> <url> main` | push forcé conditionnel |

## Exercices

Tous les exercices se font dans `D:\Projects\fety-tuto`, chacun sur sa branche (`git switch -c exo/9-1`, etc.).

### Exercice 9.1 — Un test unitaire avec DataProvider ⭐

**Objectif** : écrire un test unitaire pur, sans base.

**Consignes** :
1. Crée `api/tests/Unit/Stats/RatioTest.php` pour `App\Stats\Ratio` (Module 8).
2. Utilise un `#[DataProvider]` avec des clés lisibles : division normale, arrondi à 4 décimales, division par zéro, partie nulle, 100 %.
3. Lance seulement ce test.

**Vérification** : `bin/phpunit tests/Unit/Stats` affiche `OK (5 tests, 5 assertions)`.

### Exercice 9.2 — Reproduire le piège du client partagé ⭐

**Objectif** : voir le bug du client partagé de tes yeux.

**Consignes** :
1. Dans un test API, crée deux clients `$alice = static::clientAs($a)` et `$bob = static::clientAs($b)`.
2. Avec `$alice`, appelle `GET /api/me` et affiche l'e-mail renvoyé.
3. Explique le résultat, puis corrige le test.

**Vérification** : avant correction, l'e-mail est celui de Bob ; après, celui d'Alice.

### Exercice 9.3 — Faire parler PHPStan ⭐

**Objectif** : comprendre une erreur de niveau 8.

**Consignes** :
1. Dans `EventStatsProvider`, remplace `startsAt: $event->getStartsAt() ?? throw new \LogicException(...)` par `startsAt: $event->getStartsAt()`.
2. Lance PHPStan et lis le message.
3. Passe le niveau à 5 dans `phpstan.dist.neon`, relance, puis remets 8 et annule la modification.

**Vérification** : au niveau 8, une erreur du type `Parameter $startsAt ... expects DateTimeImmutable, DateTimeImmutable|null given` ; au niveau 5, aucune.

### Exercice 9.4 — Un job de CI qui échoue au bon endroit ⭐⭐

**Objectif** : vérifier que `doctrine:schema:validate` protège bien des migrations oubliées.

**Consignes** :
1. Ajoute une propriété `#[ORM\Column(nullable: true)] private ?string $notes = null;` à `Venue`, **sans** migration.
2. Lance en local les commandes du job `test` dans l'ordre (base de test, migrations, validation).
3. Pousse sur une branche et observe quel job échoue, sur quelle ligne.
4. Génère la migration et vérifie que tout repasse au vert.

**Vérification** : l'échec est sur `doctrine:schema:validate --env=test` avec « The database schema is not in sync with the current mapping file » ; après migration, vert.

### Exercice 9.5 — Le double remote ⭐⭐

**Objectif** : mettre en place le push vers deux plateformes, et simuler le refus.

**Consignes** :
1. Crée un projet GitLab **avec** README initial (pour reproduire le cas réel).
2. Configure `origin` avec une URL de fetch GitHub et deux URL de push.
3. Pousse, constate le refus de GitLab.
4. Résous-le proprement (protection, `--force-with-lease` vers GitLab seul, protection remise).
5. Vérifie qu'un push normal passe vers les deux.

**Vérification** : `git remote -v` montre 1 fetch + 2 push ; les deux CI se lancent sur le dernier commit ; `main` est de nouveau protégée sans force push.

### Exercice 9.6 — Un badge et un seuil de couverture ⭐⭐

**Objectif** : rendre la couverture visible et exigeante.

**Consignes** :
1. Ajoute le badge de couverture GitLab au `api/README.md` (**Settings → CI/CD → General pipelines → Coverage report** donne l'URL).
2. Dans le workflow GitHub, fais échouer le job `test` si la couverture des lignes est inférieure à 80 %.
3. Teste le seuil en le mettant à 99 % sur une branche jetable.

**Indice** : réutilise le `grep` / `awk` du résumé, et `exit 1` dans un `if`.

**Vérification** : avec 99 %, le job est rouge et le message indique la couverture réelle ; avec 80 %, vert.

### Exercice 9.7 — Mini-projet : une CI plus rapide et plus sûre ⭐⭐⭐

**Objectif** : améliorer les deux pipelines comme le ferait un lead dev.

**Consignes** :
1. **Parallélisme GitLab** : sépare `lint` en deux jobs (`cs` : validate + CS-Fixer + linters ; `phpstan` : warmup + analyse), et fais dépendre `test` des deux.
2. **Sécurité bloquante sur main** : sur GitLab, rends `security` bloquant uniquement sur la branche par défaut (indice : `rules:` avec `allow_failure`) ; fais de même sur GitHub (`continue-on-error` avec une expression).
3. **Audit hebdomadaire** : ajoute au workflow GitHub un déclencheur `schedule` (cron, le lundi à 6 h UTC) qui lance seulement `security`, même sans push.
4. **Front** : ajoute `npm run lint` au job `front` si ton projet front (Module 10) a ESLint.
5. Documente les changements dans `api/README.md` (tableau des jobs).

**Vérification** : les deux pipelines sont verts ; dans le graphe GitLab, `cs` et `phpstan` tournent en parallèle ; un run planifié apparaît dans l'onglet Actions (tu peux le déclencher à la main si tu ajoutes `workflow_dispatch`).

## Corrigés

### Corrigé 9.1

`api/tests/Unit/Stats/RatioTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Unit\Stats;

use App\Stats\Ratio;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RatioTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, float}>
     */
    public static function cases(): iterable
    {
        yield 'half' => [1, 2, 0.5];
        yield 'rounded to 4 decimals' => [1, 3, 0.3333];
        yield 'nothing to divide' => [5, 0, 0.0];
        yield 'nothing sold' => [0, 10, 0.0];
        yield 'full' => [10, 10, 1.0];
    }

    #[DataProvider('cases')]
    public function testOf(int $part, int $whole, float $expected): void
    {
        self::assertSame($expected, Ratio::of($part, $whole));
    }
}
```

```bash
docker compose exec php bin/phpunit tests/Unit/Stats
```

`assertSame` sur des `float` est sûr ici parce que `round(..., 4)` renvoie exactement le même flottant que le littéral `0.3333`. Le provider est `static`, ses clés décrivent chaque cas, la PHPDoc `@return` satisfait PHPStan niveau 8.

### Corrigé 9.2

```php
$alice = static::clientAs($a);
$bob = static::clientAs($b);
$me = $alice->request('GET', '/api/me')->toArray();
// $me['email'] === $b->getEmail() : c'est Bob !
```

`createClient()` renvoie le **même** service à chaque appel ; `clientAs($b)` a reconfiguré son jeton par défaut. `$alice` et `$bob` sont deux variables vers le même objet. Correction : un appel juste avant chaque requête, sans variable conservée.

```php
$me = static::clientAs($a)->request('GET', '/api/me')->toArray();
self::assertSame($a->getEmail(), $me['email']);
```

### Corrigé 9.3

Au niveau 8, PHPStan affiche (texte exact selon la version) :

```text
 ------ -----------------------------------------------------------------------
  Line   src/State/Stats/EventStatsProvider.php
 ------ -----------------------------------------------------------------------
  61     Parameter $startsAt of class App\ApiResource\EventStats constructor
         expects DateTimeImmutable, DateTimeImmutable|null given.
 ------ -----------------------------------------------------------------------
```

Le niveau 8 vérifie les types **nullables** passés là où un type non nullable est attendu. Au niveau 5, cette vérification n'est pas active : l'erreur passe, et explosera en `TypeError` le jour où un événement sans date existera. Remets le `?? throw new \LogicException(...)` et le niveau 8.

### Corrigé 9.4

```bash
docker compose exec php bin/console doctrine:database:create --env=test --if-not-exists
docker compose exec php bin/console doctrine:migrations:migrate --env=test --no-interaction
docker compose exec php bin/console doctrine:schema:validate --env=test
```

Résultat :

```text
Mapping
-------
 [OK] The mapping files are correct.

Database
--------
 [ERROR] The database schema is not in sync with the current mapping file.
```

En CI, c'est le job `test` qui échoue, à l'étape `doctrine:schema:validate --env=test`, **avant** PHPUnit : le message pointe directement la cause. (Le `--skip-sync` du job `lint` ne voit rien : il ne vérifie que le mapping.) Correction :

```bash
docker compose exec php bin/console make:migration
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
```

Relis la migration générée (un `ALTER TABLE venues ADD notes VARCHAR(255) DEFAULT NULL`), commite-la avec l'entité.

### Corrigé 9.5

```bash
git remote set-url --add --push origin https://gitlab.com/<toi>/fety-tuto.git
git remote set-url --add --push origin https://github.com/<toi>/fety-tuto.git
git remote -v
git push origin main
```

GitHub accepte ; GitLab répond `! [rejected] main -> main (fetch first)`. Résolution :

```bash
# 1. GitLab : Settings > Repository > Protected branches > main : Allowed to force push = ON
# 2. push conditionnel vers GitLab seulement
git fetch https://gitlab.com/<toi>/fety-tuto.git main
git log --oneline -1 FETCH_HEAD          # le commit "Initial commit" du README
git push --force-with-lease=main:FETCH_HEAD https://gitlab.com/<toi>/fety-tuto.git main
# 3. GitLab : Allowed to force push = OFF
# 4. contrôle
git commit --allow-empty -m "chore: check double push"
git push origin main
```

Le dernier push doit afficher deux blocs `main -> main` sans erreur. Si l'étape 2 répond `remote: GitLab: You are not allowed to force push code to a protected branch`, l'étape 1 n'a pas été enregistrée. Si elle répond `! [rejected] (stale info)`, c'est que la branche GitLab a changé depuis ton `fetch` : `--force-with-lease` t'a protégé, refais le `fetch` et regarde ce qui a été poussé.

### Corrigé 9.6

Badge dans `api/README.md` (URL fournie par GitLab, de la forme) :

```text
![coverage](https://gitlab.com/<toi>/fety-tuto/badges/main/coverage.svg)
```

Dans `.github/workflows/ci.yml`, après l'étape PHPUnit du job `test` :

```yaml
      - name: Coverage threshold
        run: |
          rate=$(grep -m1 -oE 'line-rate="[0-9.]+"' coverage.xml | awk -F'"' '{printf "%.2f", $2*100}')
          echo "Line coverage: ${rate}%"
          if awk -v r="$rate" 'BEGIN { exit !(r < 80) }'; then
            echo "::error::Line coverage ${rate}% is below 80%"
            exit 1
          fi
```

Le shell ne sait pas comparer des décimaux : on délègue la comparaison à `awk` (`exit !(r < 80)` renvoie 0, donc « vrai » pour `if`, quand la couverture est trop basse). `::error::` est une **commande de workflow** GitHub qui affiche une annotation rouge. Avec 99, le job échoue et le message affiche la couverture réelle.

### Corrigé 9.7

**1. GitLab, lint séparé** :

```yaml
cs:
  extends: .php
  stage: quality
  script:
    - composer validate --strict --no-check-publish
    - vendor/bin/php-cs-fixer fix --dry-run --diff --show-progress=none
    - bin/console lint:yaml config --parse-tags
    - bin/console lint:twig templates
    - bin/console lint:container
    - bin/console doctrine:schema:validate --skip-sync

phpstan:
  extends: .php
  stage: quality
  script:
    - bin/console cache:warmup --env=dev
    - vendor/bin/phpstan analyse --no-progress --memory-limit=1G

test:
  extends: .php
  stage: test
  needs: [php-image, cs, phpstan]
  # ... le reste inchangé
```

**2. Sécurité bloquante sur main** (GitLab) :

```yaml
security:
  extends: .php
  stage: quality
  rules:
    - if: $CI_COMMIT_BRANCH == $CI_DEFAULT_BRANCH
      allow_failure: false
    - allow_failure: true
  script:
    - composer audit --locked
```

GitHub :

```yaml
  security:
    runs-on: ubuntu-latest
    continue-on-error: ${{ github.ref != 'refs/heads/main' }}
```

**3. Audit hebdomadaire** (GitHub) :

```yaml
on:
  push:
    branches: [main]
  pull_request:
  schedule:
    - cron: '0 6 * * 1'   # lundi 06:00 UTC
  workflow_dispatch:
```

Puis, sur **chaque** job autre que `security`, ajoute `if: github.event_name != 'schedule'` pour que le run planifié ne lance que l'audit. Sur GitLab, l'équivalent est un **pipeline schedule** (**Build → Pipeline schedules**) avec une variable, par exemple `AUDIT_ONLY=1`, et des `rules` sur les jobs (`- if: $AUDIT_ONLY` → `when: never` sauf pour `security`).

**4. Front** : ajoute `- npm run lint` (GitLab) / `- run: npm run lint` (GitHub) après `npm ci`, si `front/package.json` définit un script `lint`.

**5. README** : mets à jour le tableau « Intégration continue » de `api/README.md` avec les jobs `cs` et `phpstan`, la règle de blocage de `security` sur `main` et l'audit du lundi.

Vérifie le graphe dans **Build → Pipelines** (GitLab) : `cs` et `phpstan` sont côte à côte et `test` les attend tous les deux. Le gain : PHPStan (le plus lent du lint) ne retarde plus la détection d'une simple erreur de style, et les deux tournent en même temps.
