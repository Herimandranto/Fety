# Module 2 — Le modèle de domaine

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - traduire un besoin métier (une billetterie) en **entités Doctrine** cohérentes : User, Venue, Event, TicketType, Order, OrderItem, Ticket, PromoCode ;
> - utiliser des identifiants **UUID v7** générés côté PHP plutôt que des entiers auto-incrémentés ;
> - remplacer les chaînes magiques par des **enums PHP** adossés à des colonnes Doctrine ;
> - décrire le cycle de vie d'un événement et d'une commande avec le composant **Workflow** en mode `state_machine` ;
> - gérer un stock **sans survente** grâce à un `UPDATE` SQL atomique (`reserve()` / `release()`) ;
> - protéger tes invariants jusque dans la base avec des contraintes **CHECK** ajoutées à la main dans une migration ;
> - stocker toutes les dates en **UTC** avec un type Doctrine personnalisé ;
> - générer un slug unique avec un **listener d'entité** Doctrine ;
> - fabriquer des données de test et de démo avec **Foundry** (factories + story) ;
> - écrire tes premiers tests unitaires et d'intégration, isolés par **DAMA**.
>
> **Prérequis** : Modules 0 et 1 (+ Tome 1 Module « Doctrine » et Module « Tests »). **Durée estimée** : 8 à 10 heures. **Commit de référence** : `016fb7a`.

## 1. Pourquoi cette étape ?

Au Module 1, tu as monté un squelette vide : Symfony 8.1, API Platform 5, PostgreSQL et FrankenPHP qui tournent dans Docker. L'API répond, mais elle ne sait rien faire. Elle ne connaît ni les événements, ni les billets, ni les clients.

Avant d'écrire la moindre route HTTP, on va construire le **modèle de domaine**. Le **domaine**, c'est le métier que ton logiciel sert : ici, la vente de billets pour des concerts, des festivals, des conférences. Le **modèle de domaine**, c'est la traduction de ce métier en classes PHP et en tables SQL. Si ce modèle est faux, tout ce qu'on bâtira dessus (catalogue, commande, paiement, scan) sera bancal.

Pourquoi commencer par là et pas par les routes ? Parce qu'une billetterie a des **règles qui ne doivent jamais être violées**, quoi qu'il arrive :

- on ne vend jamais plus de places qu'il n'y en a (pas de **survente**) ;
- un billet ne s'utilise qu'une seule fois à l'entrée ;
- le prix payé par un client ne change pas si l'organisateur modifie son tarif après coup ;
- une commande payée ne peut pas « expirer », une commande en attente ne peut pas être remboursée ;
- une réduction ne donne jamais plus que ce qui a été promis.

Ces règles s'appellent des **invariants** : des conditions qui doivent être vraies à tout moment. Un développeur junior a tendance à les vérifier « là où ça l'arrange », souvent dans un contrôleur. Le problème, c'est qu'un jour quelqu'un ajoutera un deuxième chemin (une commande console, un webhook, un back-office) qui oubliera la vérification.

La bonne pratique, c'est de placer chaque invariant **au plus près des données** :

1. dans l'**entité** elle-même (une méthode `markUsed()` qui refuse un billet déjà utilisé) ;
2. dans une **machine à états** qui interdit les transitions absurdes ;
3. dans une **requête SQL atomique** pour ce qui dépend de la concurrence ;
4. et, en dernier filet de sécurité, dans la **base de données** avec des contraintes `CHECK`.

### 1.1 Ce qui se passe si on fait naïvement

Prenons le stock. La version naïve, que tout le monde écrit la première fois, ressemble à ça :

> [!EXEMPLE]
> ```php
> // Version NAÏVE — ne pas faire
> $ticketType = $repository->find($id);
> if ($ticketType->getSold() + $quantity <= $ticketType->getQuota()) {
>     $ticketType->setSold($ticketType->getSold() + $quantity);
>     $entityManager->flush();
> }
> ```

Ce code paraît correct. Il l'est… tant qu'un seul client achète à la fois. Imagine maintenant la mise en vente du « Festival des Lumières » : 2 000 personnes cliquent dans la même seconde. Il reste **1** place VIP. Deux requêtes A et B arrivent en même temps :

```text
temps   requête A                          requête B
-----   --------------------------------   --------------------------------
 t1     lit sold = 149 (quota 150)
 t2                                        lit sold = 149 (quota 150)
 t3     149 + 1 <= 150 ? oui
 t4                                        149 + 1 <= 150 ? oui
 t5     écrit sold = 150
 t6                                        écrit sold = 150
résultat : 2 billets vendus, sold = 150 -> une personne aura un billet fantôme
```

Ce schéma porte un nom : **read-modify-write** (lire, modifier en PHP, réécrire). Entre la lecture et l'écriture, un autre processus peut s'intercaler. On appelle ça une **condition de course** (*race condition*). Le pire : le compteur final (150) a l'air juste. La survente est invisible jusqu'au jour du concert.

Dans ce module, on va résoudre ce problème au niveau du modèle. Le Module 5 ira plus loin (transactions, verrous, 409 vs 422), mais la brique de base — l'`UPDATE` atomique — se pose ici.

### 1.2 Le plan du module

On va créer, dans cet ordre :

| # | Élément | Fichier(s) |
|---|---|---|
| 1 | Configuration de départ | `framework.yaml`, `zenstruck_foundry.yaml`, bundles |
| 2 | Un trait d'horodatage | `api/src/Entity/Trait/TimestampableTrait.php` |
| 3 | Les enums | `api/src/Enum/*.php` |
| 4 | Les entités | `api/src/Entity/*.php` |
| 5 | Les repositories (dont le stock atomique) | `api/src/Repository/*.php` |
| 6 | Les workflows | `api/config/packages/workflow.yaml` |
| 7 | Le listener de slug | `api/src/EventListener/EventSlugListener.php` |
| 8 | Le type de date UTC | `api/src/Doctrine/Type/UtcDateTimeImmutableType.php` |
| 9 | La migration + contraintes CHECK | `api/migrations/Version20261123161122.php` |
| 10 | Factories et story | `api/src/Factory/*.php`, `api/src/Story/DemoStory.php` |
| 11 | Les tests | `api/tests/Unit/...`, `api/tests/Integration/...` |

> [!NOTE]
> Tu travailles dans **ton** dépôt `D:\Projects\fety-tuto`. Le dépôt de référence `D:\Projects\fety` sert de corrigé. Pour voir exactement ce que contient l'étape : `git show 016fb7a --stat` (48 fichiers, environ 3 000 lignes ajoutées). Pour regarder un fichier tel qu'il était à cette étape : `git show 016fb7a:api/src/Entity/Event.php`. Attention : dans l'état **actuel** du dépôt, les entités portent en plus des attributs `#[ApiResource]` ajoutés aux Modules 3 et 4. Pour ce module, fie-toi à la version du commit `016fb7a`.

Avant de commencer, crée une branche dans ton dépôt :

```bash
cd D:/Projects/fety-tuto
git switch -c etape-02-modele
```

Résultat attendu :

```text
Switched to a new branch 'etape-02-modele'
```

## 2. Le domaine Fety sur une page

Avant de taper du code, dessinons le modèle. Un **organisateur** (un `User` avec le rôle `ROLE_ORGANIZER`) enregistre une **salle** (`Venue`) puis crée un **événement** (`Event`) qui s'y déroule. Pour cet événement, il propose plusieurs **catégories de billets** (`TicketType`) : « Early bird », « Standard », « VIP »… Chacune a un prix et un **quota** (nombre de places mises en vente).

Un **client** (un `User` simple) passe une **commande** (`Order`) pour un événement. La commande contient des **lignes** (`OrderItem`), une par catégorie de billet choisie, avec une quantité. Quand la commande est payée, chaque ligne produit autant de **billets** (`Ticket`) que de places. L'organisateur peut aussi créer des **codes promo** (`PromoCode`) pour son événement.

```text
                 +-----------+
                 |   User    |<-----------------------------+
                 +-----------+                              |
                  ^    ^   ^                                 |
       createdBy  |    |   | organizer                       | customer
                  |    |   |                                 |
           +--------+  |  +-----------+  1     n  +------------+
           | Venue  |<-+--|   Event   |---------->| TicketType |
           +--------+ venue+-----------+          +------------+
                             ^  ^   ^                   ^
                     event   |  |   | event             | ticketType
               +-----------+ |  |  +-----------+  n     |
               | PromoCode |-+  |  |   Order   |--------+------+
               +-----------+    |  +-----------+  items        |
                                |        | 1                    |
                                |        v n                    |
                                |  +-----------+                |
                                |  | OrderItem |----------------+
                                |  +-----------+
                                |        | 1
                                | event  v n
                                +--+-----------+
                                   |  Ticket   |
                                   +-----------+
```

Quelques choix de conception à retenir dès maintenant (on les justifiera au fil du module) :

- **Un seul type d'utilisateur**, distingué par ses rôles. Pas de classes `Customer` / `Organizer` séparées : l'héritage Doctrine compliquerait tout pour un gain nul.
- **Une commande = un événement.** Plus simple pour le paiement, les remboursements et les statistiques.
- **Les montants sont en centimes entiers** (`priceCents`, `totalCents`). Jamais de `float` pour de l'argent : `0.1 + 0.2` ne vaut pas `0.3` en virgule flottante.
- **Les prix sont figés dans `OrderItem`** au moment de l'achat.
- **Le billet stocke aussi son événement** (`Ticket::$event`), bien qu'on puisse le retrouver via `orderItem → order → event`. C'est une **dénormalisation** volontaire : le scan à l'entrée devient une seule requête indexée.

> [!ANALOGIE]
> Pense à un ticket de caisse au supermarché. Le jour où le prix des tomates augmente, ton ticket d'hier ne change pas : il a **recopié** le libellé et le prix au moment du passage en caisse. `OrderItem` est ce ticket de caisse.

## 3. Configuration de départ

### 3.1 Une API sans session

Ouvre `api/config/packages/framework.yaml`. Dans le dépôt de référence, à l'étape 2, il devient :

```yaml
# see https://symfony.com/doc/current/reference/configuration/framework.html
framework:
    secret: '%env(APP_SECRET)%'
    default_locale: fr

    # Stateless JSON API: authentication is carried by the JWT, no PHP session.
    session: false

when@test:
    framework:
        test: true
```

Deux changements :

- `default_locale: fr` : les messages de validation par défaut de Symfony (« Cette valeur ne doit pas être vide. ») seront en français.
- `session: false` : notre API est **sans état** (*stateless*). Chaque requête porte sa propre preuve d'identité (le JWT, Module 3). Une session PHP créerait un cookie inutile et un fichier par visiteur sur le serveur.

> [!ATTENTION]
> Si tu gardes le bloc `when@test` avec `session: storage_factory_id: ...` généré par Flex alors que la session est désactivée, Symfony lève une erreur de configuration au démarrage des tests. Supprime-le, comme ci-dessus.

### 3.2 Les bundles de test et de refresh token

Le commit ajoute deux bundles dans `api/config/bundles.php` :

```php
    Zenstruck\Foundry\ZenstruckFoundryBundle::class => ['dev' => true, 'test' => true],
    Gesdinet\JWTRefreshTokenBundle\GesdinetJWTRefreshTokenBundle::class => ['all' => true],
    DAMA\DoctrineTestBundle\DAMADoctrineTestBundle::class => ['test' => true],
```

Gesdinet (le refresh token) sera configuré au Module 3, mais son entité `RefreshToken` doit exister dès maintenant pour que la migration initiale crée sa table. DAMA, lui, sert aux tests (section 12).

Si ces paquets ne sont pas encore dans ton `composer.json`, installe-les :

```bash
cd D:/Projects/fety-tuto/api
docker compose exec php composer require gesdinet/jwt-refresh-token-bundle
docker compose exec php composer require --dev dama/doctrine-test-bundle zenstruck/foundry
```

Résultat attendu (fin de sortie) :

```text
Symfony operations: 1 recipe (...)
  - Configuring dama/doctrine-test-bundle (>=8.0): From github.com/symfony/recipes-contrib:main
Executing script cache:clear [OK]
```

> [!NOTE]
> Le commit passe aussi `"allow-contrib": "true"` dans `composer.json`. Sans ça, Flex n'applique pas les **recettes** (*recipes*) du dépôt communautaire `recipes-contrib`, et tu devrais créer à la main les fichiers de configuration de DAMA ou de Gesdinet.

La configuration de DAMA, `api/config/packages/dama_doctrine_test_bundle.yaml` :

```yaml
when@test:
    dama_doctrine_test:
        enable_static_connection: true
        enable_static_meta_data_cache: true
        enable_static_query_cache: true
```

Et dans `api/phpunit.dist.xml`, on enregistre l'extension PHPUnit de DAMA **avant** celle de Foundry :

```xml
    <extensions>
        <bootstrap class="DAMA\DoctrineTestBundle\PHPUnit\PHPUnitExtension" />
        <bootstrap class="Zenstruck\Foundry\PHPUnit\FoundryExtension" />
    </extensions>
```

Enfin, `api/config/packages/zenstruck_foundry.yaml` reçoit une locale française pour Faker, afin que les noms et les villes générés ressemblent à des données réelles :

```yaml
when@dev: &dev
    zenstruck_foundry:
        faker:
            locale: fr_FR
        persistence:
            # Flush only once per call of `PersistentObjectFactory::create()`
            flush_once: true
```

**Point de contrôle** : `docker compose exec php bin/console about` doit s'exécuter sans erreur.

## 4. Un trait pour les dates de création et de modification

Presque toutes nos entités ont besoin de savoir quand elles ont été créées et modifiées. Plutôt que de recopier deux propriétés partout, on écrit un **trait** PHP.

> [!NOTE]
> Rappel — Tome 1, Module PHP objet. Un **trait** est un morceau de classe (propriétés + méthodes) qu'on « colle » dans plusieurs classes avec `use NomDuTrait;`. Ce n'est pas de l'héritage : une classe peut utiliser plusieurs traits, et le trait n'est pas un type.

Crée `api/src/Entity/Trait/TimestampableTrait.php` :

```php
<?php

declare(strict_types=1);

namespace App\Entity\Trait;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * createdAt / updatedAt maintained by Doctrine lifecycle callbacks.
 * The using entity must carry #[ORM\HasLifecycleCallbacks].
 */
trait TimestampableTrait
{
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\PrePersist]
    public function initializeTimestamps(): void
    {
        $now = new \DateTimeImmutable();
        $this->createdAt ??= $now;
        $this->updatedAt = $now;
    }

    #[ORM\PreUpdate]
    public function refreshUpdatedAt(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
```

Les **lifecycle callbacks** (rappels de cycle de vie) sont des méthodes que Doctrine appelle automatiquement à certains moments : `PrePersist` juste avant le premier `INSERT`, `PreUpdate` juste avant un `UPDATE`. Ils ne fonctionnent que si l'entité porte l'attribut `#[ORM\HasLifecycleCallbacks]` — d'où le commentaire en tête du trait.

Deux détails pro :

- `\DateTimeImmutable` plutôt que `\DateTime`. Un objet **immuable** ne peut pas être modifié par erreur : `$date->modify('+1 day')` renvoie un **nouvel** objet au lieu de changer l'original. Avec `\DateTime`, Doctrine ne détecte pas toujours une modification « sur place » et tu perds des mises à jour.
- `$this->createdAt ??= $now;` : l'opérateur `??=` n'affecte que si la propriété est nulle ou non initialisée. Si une factory a déjà fixé `createdAt` (pour simuler une donnée ancienne), on ne l'écrase pas.

## 5. Les enums : fini les chaînes magiques

Le statut d'un événement pourrait être une simple chaîne `'published'`. Mais une faute de frappe (`'publised'`) passerait inaperçue. Depuis PHP 8.1, on a les **enums adossés** (*backed enums*) : un type fermé dont chaque cas a une valeur scalaire, stockée en base.

Crée le dossier `api/src/Enum/` et le premier enum, `api/src/Enum/EventStatus.php` :

```php
<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Places of the "event_publishing" workflow (config/packages/workflow.yaml).
 */
enum EventStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Cancelled = 'cancelled';
    case Completed = 'completed';
}
```

Le commentaire rappelle un lien important : les valeurs de l'enum (`draft`, `published`…) sont **exactement** les noms des « places » du workflow qu'on définira en section 8. Si tu ajoutes un cas ici, il faudra l'ajouter là-bas aussi.

`api/src/Enum/OrderStatus.php` :

```php
<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Places of the "order" workflow (config/packages/workflow.yaml).
 */
enum OrderStatus: string
{
    /** Seats are held, waiting for payment (limited in time). */
    case Pending = 'pending';
    case Paid = 'paid';
    /** Cancelled by the customer before payment. */
    case Cancelled = 'cancelled';
    /** Payment not received in time: seats released. */
    case Expired = 'expired';
    case Refunded = 'refunded';

    /**
     * Statuses whose seats count against the ticket type quota.
     *
     * @return list<self>
     */
    public static function holdingSeats(): array
    {
        return [self::Pending, self::Paid];
    }
}
```

La méthode `holdingSeats()` est un petit bijou de modélisation : elle répond à la question « quelles commandes **bloquent** des places ? ». Une commande en attente de paiement bloque ses places (sinon on les revendrait pendant que le client tape sa carte), une commande payée aussi. Une commande expirée, annulée ou remboursée les a rendues. Plutôt que d'écrire `[OrderStatus::Pending, OrderStatus::Paid]` dans dix requêtes, on centralise la règle dans l'enum.

`api/src/Enum/TicketStatus.php` :

```php
<?php

declare(strict_types=1);

namespace App\Enum;

enum TicketStatus: string
{
    case Valid = 'valid';
    /** Scanned at the entrance. */
    case Used = 'used';
    /** Order refunded or event cancelled. */
    case Cancelled = 'cancelled';
}
```

Et `api/src/Enum/EventCategory.php`, qui porte en plus un libellé lisible :

```php
<?php

declare(strict_types=1);

namespace App\Enum;

enum EventCategory: string
{
    case Concert = 'concert';
    case Festival = 'festival';
    case Theatre = 'theatre';
    case Sport = 'sport';
    case Conference = 'conference';
    case Workshop = 'workshop';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Concert => 'Concert',
            self::Festival => 'Festival',
            self::Theatre => 'Théâtre',
            self::Sport => 'Sport',
            self::Conference => 'Conférence',
            self::Workshop => 'Atelier',
            self::Other => 'Autre',
        };
    }
}
```

`match` est **exhaustif** : si tu ajoutes `case Cinema = 'cinema';` sans compléter `label()`, PHP lève une `\UnhandledMatchError` au premier appel, et PHPStan te prévient même avant. C'est exactement ce qu'on veut : le compilateur travaille pour toi.

Côté Doctrine, une colonne enum se déclare ainsi :

```php
#[ORM\Column(length: 20, enumType: EventStatus::class)]
private EventStatus $status = EventStatus::Draft;
```

En base, la colonne est un simple `VARCHAR(20)` qui contient `'draft'`. En PHP, tu manipules `EventStatus::Draft`. Doctrine convertit dans les deux sens.

> [!ATTENTION]
> Si la base contient une valeur qui n'existe pas dans l'enum (par exemple un `'archived'` inséré à la main), Doctrine lève une `ValueError` à l'hydratation : `"archived" is not a valid backing value for enum App\Enum\EventStatus`. Ne modifie jamais un statut directement en SQL sans vérifier l'enum.

## 6. Les entités

On attaque le cœur du module. Pour chaque entité, je te donne le fichier du commit `016fb7a` ; pour les plus longues, les accesseurs répétitifs (getters/setters triviaux) sont coupés avec `// ...` : récupère la version intégrale avec `git show 016fb7a:api/src/Entity/<Nom>.php` dans le dépôt de référence.

### 6.1 Les identifiants UUID v7

Toutes nos entités ont le même identifiant :

```php
#[ORM\Id]
#[ORM\Column(type: UuidType::NAME, unique: true)]
private Uuid $id;

public function __construct()
{
    $this->id = Uuid::v7();
}
```

Un **UUID** (*Universally Unique IDentifier*) est un identifiant de 128 bits, écrit par exemple `01937a5e-8c4f-7b2a-9d3e-5f1a2b3c4d5e`. Pourquoi pas un entier auto-incrémenté comme dans le Tome 1 ?

1. **Sécurité.** Avec des entiers, l'URL `/api/orders/1042` laisse deviner que `/api/orders/1041` existe, et donne ton volume de ventes à un concurrent. Un UUID est impossible à deviner. Attention : ce n'est **pas** un contrôle d'accès (les voters du Module 4 le sont), mais ça réduit la surface d'attaque.
2. **L'objet a son identité dès sa création**, avant tout `flush()`. On peut l'utiliser comme clé, l'envoyer dans un message Messenger, construire son IRI, sans attendre la base.
3. **Fusion et réplication** : deux bases peuvent générer des identifiants sans collision.

Pourquoi la **version 7** ? Les UUID v4 sont totalement aléatoires : insérés dans un index B-tree, ils atterrissent n'importe où, ce qui fragmente l'index et ralentit les insertions sur les grosses tables. Un UUID **v7** commence par un horodatage en millisecondes : deux UUID créés à la suite sont proches et **triés dans l'ordre de création**. On garde les avantages de l'aléatoire sans le coût sur l'index.

PostgreSQL possède un vrai type `UUID` (16 octets), et c'est ce que `UuidType::NAME` (fourni par `symfony/doctrine-bridge`) utilise. Dans la migration, tu verras `id UUID NOT NULL`.

### 6.2 User

Crée `api/src/Entity/User.php` :

```php
<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Trait\TimestampableTrait;
use App\Repository\UserRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['email'], message: 'Un compte existe déjà avec cet e-mail.')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    use TimestampableTrait;

    public const string ROLE_CUSTOMER = 'ROLE_USER';
    public const string ROLE_ORGANIZER = 'ROLE_ORGANIZER';
    public const string ROLE_ADMIN = 'ROLE_ADMIN';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 180, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    private string $email = '';

    /** @var list<string> */
    #[ORM\Column]
    private array $roles = [];

    /** Hashed password (never the plain one). */
    #[ORM\Column]
    private string $password = '';

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    private string $firstName = '';

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    private string $lastName = '';

    /** Public name shown on events (organizers only). */
    #[ORM\Column(length: 120, nullable: true)]
    #[Assert\Length(max: 120)]
    private ?string $organizationName = null;

    public function __construct()
    {
        $this->id = Uuid::v7();
    }

    // ... getId()

    public function setEmail(string $email): static
    {
        $this->email = mb_strtolower(trim($email));

        return $this;
    }

    public function getUserIdentifier(): string
    {
        \assert('' !== $this->email, 'A persisted user always has an e-mail.');

        return $this->email;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        // Every account is at least a customer.
        return array_values(array_unique([...$this->roles, self::ROLE_CUSTOMER]));
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = array_values(array_unique($roles));

        return $this;
    }

    public function isOrganizer(): bool
    {
        return \in_array(self::ROLE_ORGANIZER, $this->getRoles(), true);
    }

    // ... getPassword(), setPassword(), getFirstName(), setFirstName() (trim), etc.

    public function getFullName(): string
    {
        return trim($this->firstName.' '.$this->lastName);
    }

    // ... getOrganizationName(), setOrganizationName()

    /** Name displayed publicly as the organizer of an event. */
    public function getDisplayName(): string
    {
        return $this->organizationName ?? $this->getFullName();
    }
}
```

Points à remarquer :

- **`#[ORM\Table(name: 'users')]`** : `user` est un mot réservé en PostgreSQL. Sans ce renommage, chaque requête nécessiterait des guillemets et tu obtiendrais des erreurs de syntaxe SQL déroutantes. Même raison pour `orders` plus loin.
- **Normalisation dans les setters** : `setEmail()` met en minuscules et retire les espaces. `Lova@Example.com ` et `lova@example.com` sont donc le même compte. Sans ça, l'index unique laisserait passer deux comptes pour la même personne.
- **`getRoles()` ajoute toujours `ROLE_USER`** : tout compte est au minimum un client. On ne stocke en base que les rôles **supplémentaires** (`ROLE_ORGANIZER`, `ROLE_ADMIN`).
- **`UserInterface` et `PasswordAuthenticatedUserInterface`** : ce sont les contrats du composant Security. Le Module 3 s'en servira pour la connexion. `getUserIdentifier()` dit à Symfony « l'identifiant de connexion, c'est l'e-mail ».
- **`#[UniqueEntity]`** donne un joli message de validation (« Un compte existe déjà… ») ; l'index unique en base (`unique: true`) est la vraie garantie en cas de requêtes simultanées. On verra au Module 3 comment gérer les deux.
- **`const string`** : les constantes typées sont une nouveauté de PHP 8.3.

### 6.3 Venue

`api/src/Entity/Venue.php` (accesseurs coupés) :

```php
#[ORM\Entity(repositoryClass: VenueRepository::class)]
#[ORM\Table(name: 'venues')]
#[ORM\Index(name: 'idx_venue_city', columns: ['city'])]
#[ORM\HasLifecycleCallbacks]
class Venue
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name = '';

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $address = '';

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private string $city = '';

    /** ISO 3166-1 alpha-2 code, e.g. "MG", "FR". */
    #[ORM\Column(length: 2)]
    #[Assert\NotBlank]
    #[Assert\Country]
    private string $country = 'FR';

    /** Maximum number of people: the sum of ticket quotas of an event can't exceed it. */
    #[ORM\Column]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(200000)]
    private int $capacity = 0;

    #[ORM\Column(type: Types::DECIMAL, precision: 9, scale: 6, nullable: true)]
    #[Assert\Range(min: -90, max: 90)]
    private ?string $latitude = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 9, scale: 6, nullable: true)]
    #[Assert\Range(min: -180, max: 180)]
    private ?string $longitude = null;

    /** Organizer who registered the venue (may edit it). Set server-side, never from the payload. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $createdBy = null;

    // ... constructeur (Uuid::v7()), getters/setters ; setCountry() fait strtoupper()
}
```

- **Index sur `city`** : on filtrera le catalogue par ville (Module 4). Un index nommé explicitement (`idx_venue_city`) est plus lisible dans un plan d'exécution qu'un nom généré.
- **`DECIMAL(9, 6)` typé `?string` en PHP** : Doctrine renvoie les décimaux sous forme de chaîne pour ne **pas** perdre de précision via un `float`. Six décimales de latitude, c'est une précision d'environ 10 cm : largement assez pour une salle.
- **Validation `Country`** : refuse `XX`, accepte `MG` ou `FR`.
- **`createdBy` jamais rempli depuis le corps de la requête** : c'est le serveur qui l'assigne à partir de l'utilisateur connecté (Module 4). Sinon, un organisateur pourrait créer une salle au nom d'un autre.

### 6.4 Event

`api/src/Entity/Event.php`. C'est l'entité la plus riche. Voici ses propriétés et ses méthodes métier :

```php
#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ORM\Table(name: 'events')]
#[ORM\Index(name: 'idx_event_status_starts', columns: ['status', 'starts_at'])]
#[ORM\HasLifecycleCallbacks]
class Event
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    /** Set server-side from the authenticated organizer. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $organizer = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    private ?Venue $venue = null;

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank]
    #[Assert\Length(min: 3, max: 150)]
    private string $title = '';

    /** Generated from the title on creation (see EventSlugListener). */
    #[ORM\Column(length: 180, unique: true)]
    private string $slug = '';

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 10000)]
    private string $description = '';

    #[ORM\Column(length: 20, enumType: EventCategory::class)]
    private EventCategory $category = EventCategory::Other;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Assert\NotNull]
    private ?\DateTimeImmutable $startsAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Assert\NotNull]
    #[Assert\GreaterThan(propertyPath: 'startsAt', message: 'La fin doit être postérieure au début.')]
    private ?\DateTimeImmutable $endsAt = null;

    /** IANA time zone used to display dates to attendees. */
    #[ORM\Column(length: 64)]
    #[Assert\Timezone]
    private string $timezone = 'Europe/Paris';

    /** ISO 4217 code. All ticket prices of the event use this currency. */
    #[ORM\Column(length: 3)]
    #[Assert\Currency]
    private string $currency = 'EUR';

    #[ORM\Column(length: 500, nullable: true)]
    #[Assert\Url(requireTld: true)]
    #[Assert\Length(max: 500)]
    private ?string $coverImageUrl = null;

    /** Managed only by the "event_publishing" workflow. */
    #[ORM\Column(length: 20, enumType: EventStatus::class)]
    private EventStatus $status = EventStatus::Draft;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $cancellationReason = null;

    /** @var Collection<int, TicketType> */
    #[ORM\OneToMany(targetEntity: TicketType::class, mappedBy: 'event', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $ticketTypes;

    public function __construct()
    {
        $this->id = Uuid::v7();
        $this->ticketTypes = new ArrayCollection();
    }

    // ... getters/setters simples (setTitle() fait trim(), setCurrency() fait strtoupper())

    public function getStatus(): EventStatus
    {
        return $this->status;
    }

    /**
     * Called by the workflow marking store only. Use WorkflowInterface::apply() instead.
     *
     * @param array<string, mixed> $context
     */
    public function setStatus(EventStatus $status, array $context = []): void
    {
        $this->status = $status;

        if (EventStatus::Published === $status) {
            $this->publishedAt ??= new \DateTimeImmutable();
        }
    }

    public function isPublished(): bool
    {
        return EventStatus::Published === $this->status;
    }

    // ... addTicketType() / removeTicketType() (synchronisent les deux côtés)

    /** Sum of all ticket type quotas: must stay within the venue capacity. */
    public function getTotalQuota(): int
    {
        $total = 0;
        foreach ($this->ticketTypes as $ticketType) {
            $total += $ticketType->getQuota();
        }

        return $total;
    }

    public function hasStarted(\DateTimeImmutable $now): bool
    {
        return null !== $this->startsAt && $this->startsAt <= $now;
    }
}
```

Plusieurs idées importantes se cachent ici.

**Un index composite `(status, starts_at)`.** La requête la plus fréquente de toute l'application sera « les événements **publiés** qui commencent **après maintenant**, triés par date ». Un index sur ces deux colonnes, dans cet ordre, permet à PostgreSQL de sauter directement aux bonnes lignes. L'ordre compte : `status` est testé par égalité, `starts_at` par intervalle et tri. On met l'égalité d'abord.

**`setStatus()` a une signature bizarre.** Elle accepte un `$context` qu'elle n'utilise pas, et elle est documentée « appelée uniquement par le marking store ». C'est le contrat du composant Workflow (section 8) : quand on applique une transition, il appelle `setStatus($nouvelleValeur, $context)`. Le code applicatif, lui, ne doit **jamais** appeler `setStatus()` directement, sinon il contournerait les règles de transition. Profite de ce point d'entrée unique pour un effet de bord métier : la date de publication est fixée au premier passage en `published`, et `??=` empêche qu'une republication l'écrase.

> [!NOTE]
> Tu remarques que `setStatus()` reçoit un `EventStatus` alors que le workflow manipule des chaînes (`'published'`). Dans les versions récentes du composant (celle de Symfony 8.1 utilisée ici), le marking store `method` sait faire la conversion entre la place (`'published'`) et le cas d'enum adossé (`EventStatus::Published`) quand le getter et le setter sont typés avec l'enum. C'est ce qui permet à l'entité de rester typée ; le test d'intégration de la section 12 le prouve. Si un jour tu travailles sur une version plus ancienne qui ne le fait pas, tu verras une `TypeError` au moment du `apply()` : il faudra alors stocker une chaîne ou convertir toi-même.

**`$now` est passé en paramètre.** `hasStarted(\DateTimeImmutable $now)` ne fait pas `new \DateTimeImmutable()` à l'intérieur. C'est un choix délibéré : une méthode qui lit l'horloge système est **impossible à tester** de façon fiable (le test passe aujourd'hui, échoue dans six mois). En recevant `$now`, la méthode devient une **fonction pure** : mêmes entrées, même résultat. Tu verras ce motif partout dans Fety.

**`cascade: ['persist']` et `orphanRemoval: true`** sur `ticketTypes` : quand on persiste un événement, ses catégories de billets le sont aussi ; quand on retire une catégorie de la collection, Doctrine la supprime en base. Une catégorie n'a pas de sens sans son événement.

**`#[Assert\GreaterThan(propertyPath: 'startsAt')]`** compare deux propriétés de la même entité. Un événement qui finit avant d'avoir commencé est refusé avec un message clair. On doublera cette règle en base (section 10).

**`timezone` et `currency` par événement.** Un concert à Antananarivo s'affiche à l'heure de Madagascar (`Indian/Antananarivo`), un festival à Paris à l'heure de Paris. Les dates sont stockées en UTC (section 9), et le fuseau sert uniquement à l'affichage. De même, toutes les catégories d'un événement partagent sa devise : impossible de mélanger euros et ariary dans une commande.

### 6.5 TicketType

`api/src/Entity/TicketType.php`. Lis attentivement le commentaire de classe : c'est la règle d'or du stock.

```php
/**
 * A category of ticket for an event ("Early bird", "VIP"...).
 *
 * Stock is tracked by the $sold counter, which is only ever changed through
 * TicketTypeRepository::reserve()/release() (single atomic SQL UPDATE), never
 * by read-modify-write in PHP: that is what prevents overselling.
 */
#[ORM\Entity(repositoryClass: TicketTypeRepository::class)]
#[ORM\Table(name: 'ticket_types')]
#[ORM\HasLifecycleCallbacks]
class TicketType
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'ticketTypes')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Event $event = null;

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    private string $name = '';

    #[ORM\Column(length: 500, nullable: true)]
    #[Assert\Length(max: 500)]
    private ?string $description = null;

    /** Price in minor units (cents). 0 = free ticket. */
    #[ORM\Column]
    #[Assert\PositiveOrZero]
    #[Assert\LessThanOrEqual(100000000)]
    private int $priceCents = 0;

    /** Number of tickets put on sale. */
    #[ORM\Column]
    #[Assert\Positive]
    private int $quota = 0;

    /** Tickets held by pending or paid orders. Never > quota (also enforced by a CHECK constraint). */
    #[ORM\Column]
    private int $sold = 0;

    #[ORM\Column]
    #[Assert\Range(min: 1, max: 20)]
    private int $maxPerOrder = 10;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $salesStartAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Assert\GreaterThan(propertyPath: 'salesStartAt', message: 'La fin des ventes doit suivre leur ouverture.')]
    private ?\DateTimeImmutable $salesEndAt = null;

    /** Display order on the event page. */
    #[ORM\Column]
    private int $position = 0;

    // ... constructeur, getters/setters

    public function getSold(): int
    {
        return $this->sold;
    }

    public function getRemaining(): int
    {
        return max(0, $this->quota - $this->sold);
    }

    public function isSoldOut(): bool
    {
        return 0 === $this->getRemaining();
    }

    /**
     * On sale = event published, inside the sales window, before the event starts.
     */
    public function isOnSale(\DateTimeImmutable $now): bool
    {
        $event = $this->event;
        if (null === $event || !$event->isPublished() || $event->hasStarted($now)) {
            return false;
        }
        if (null !== $this->salesStartAt && $now < $this->salesStartAt) {
            return false;
        }

        return null === $this->salesEndAt || $now < $this->salesEndAt;
    }
}
```

Regarde bien : il y a `getSold()` mais **pas de `setSold()`**. C'est volontaire. La seule façon de modifier le stock, c'est de passer par le repository (section 7). En retirant le setter, tu rends l'erreur naïve de la section 1.1 **impossible à écrire**. C'est un principe pro : « rendre les mauvais usages impossibles plutôt que de les interdire dans la doc ».

`getRemaining()` utilise `max(0, ...)` : si un organisateur baisse son quota en dessous du nombre déjà vendu (on l'interdira au Module 4, mais imaginons), on affiche 0 et non -3.

`isOnSale()` combine quatre conditions métier en une seule question. Le contrôleur de commande (Module 5) n'aura qu'à appeler `$ticketType->isOnSale($now)`. Les tests unitaires (section 12) couvrent les sept cas possibles.

`onDelete: 'CASCADE'` sur la jointure vers `Event` : si un événement est supprimé, PostgreSQL supprime ses catégories, même si la suppression ne passe pas par Doctrine.

### 6.6 PromoCode

`api/src/Entity/PromoCode.php` :

```php
/**
 * Percentage discount on an event's orders. Usage counter changed atomically
 * (PromoCodeRepository::consume()), like the ticket stock.
 */
#[ORM\Entity(repositoryClass: PromoCodeRepository::class)]
#[ORM\Table(name: 'promo_codes')]
#[ORM\UniqueConstraint(name: 'uniq_promo_event_code', columns: ['event_id', 'code'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['event', 'code'], message: 'Ce code existe déjà pour cet événement.')]
class PromoCode
{
    use TimestampableTrait;

    // ... id, event (ManyToOne, onDelete CASCADE)

    /** Stored upper-case, letters/digits/dash only. */
    #[ORM\Column(length: 32)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[A-Z0-9-]{3,32}$/', message: 'Code : 3 à 32 caractères, lettres, chiffres ou tirets.')]
    private string $code = '';

    #[ORM\Column(type: Types::SMALLINT)]
    #[Assert\Range(min: 1, max: 100)]
    private int $percentOff = 10;

    /** null = unlimited. */
    #[ORM\Column(nullable: true)]
    #[Assert\Positive]
    private ?int $maxUses = null;

    #[ORM\Column]
    private int $usedCount = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column]
    private bool $active = true;

    // ...

    public function setCode(string $code): static
    {
        $this->code = strtoupper(trim($code));

        return $this;
    }

    // ...

    public function isUsable(\DateTimeImmutable $now): bool
    {
        return $this->active
            && (null === $this->expiresAt || $now < $this->expiresAt)
            && (null === $this->maxUses || $this->usedCount < $this->maxUses);
    }

    /** Discount in cents for a given subtotal (rounded down: never give more than promised). */
    public function discountFor(int $subtotalCents): int
    {
        return intdiv($subtotalCents * $this->percentOff, 100);
    }
}
```

- **Unicité composite `(event_id, code)`** : deux organisateurs peuvent tous deux créer un code `NOEL`, mais un même événement ne peut pas avoir deux `NOEL`.
- **`usedCount` sans setter**, comme `sold` : il ne bouge que par `PromoCodeRepository::consume()` / `release()`.
- **`intdiv()` arrondit vers le bas.** 15 % de 999 centimes = 149,85 centimes. On accorde 149 centimes, jamais 150. En comptabilité, on ne « donne » jamais un centime de plus que ce qui est promis. Le test unitaire `testPromoCodeDiscountIsRoundedDown` verrouille ce comportement.

### 6.7 Order

`api/src/Entity/Order.php`. Une commande n'a **pas** de constructeur vide : on ne peut pas créer une commande sans client, sans événement, sans référence et sans date d'expiration.

```php
/**
 * A customer's purchase for ONE event. Amounts are frozen at creation:
 * later price changes on the ticket types never alter an existing order.
 */
#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\Table(name: 'orders')] // "order" is a reserved SQL word
#[ORM\Index(name: 'idx_order_status_expires', columns: ['status', 'expires_at'])]
#[ORM\HasLifecycleCallbacks]
class Order
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    /** Human-friendly reference printed on tickets and e-mails, e.g. "FT-7K3D9QXA". */
    #[ORM\Column(length: 16, unique: true)]
    private string $reference;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $customer;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Event $event;

    /** Managed only by the "order" workflow. */
    #[ORM\Column(length: 20, enumType: OrderStatus::class)]
    private OrderStatus $status = OrderStatus::Pending;

    /** @var Collection<int, OrderItem> */
    #[ORM\OneToMany(targetEntity: OrderItem::class, mappedBy: 'order', cascade: ['persist'], orphanRemoval: true)]
    private Collection $items;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?PromoCode $promoCode = null;

    #[ORM\Column]
    private int $subtotalCents = 0;

    #[ORM\Column]
    private int $discountCents = 0;

    #[ORM\Column]
    private int $totalCents = 0;

    #[ORM\Column(length: 3)]
    private string $currency;

    /** Seats are released after this date if the order is still pending. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    /** "stripe", "fake", "free"... */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $paymentProvider = null;

    /** Provider-side identifier (checkout session id...). Unique: webhooks are idempotent. */
    #[ORM\Column(length: 255, unique: true, nullable: true)]
    private ?string $paymentReference = null;

    public function __construct(User $customer, Event $event, string $reference, \DateTimeImmutable $expiresAt)
    {
        $this->id = Uuid::v7();
        $this->customer = $customer;
        $this->event = $event;
        $this->reference = $reference;
        $this->expiresAt = $expiresAt;
        $this->currency = $event->getCurrency();
        $this->items = new ArrayCollection();
    }

    // ... getters

    public function addItem(TicketType $ticketType, int $quantity): OrderItem
    {
        $item = new OrderItem($this, $ticketType, $quantity);
        $this->items->add($item);
        $this->recalculate();

        return $item;
    }

    public function applyPromoCode(PromoCode $promoCode): void
    {
        $this->promoCode = $promoCode;
        $this->recalculate();
    }

    // ... getTicketCount(), getSubtotalCents(), isFree(), markPaid(), getTickets()...

    private function recalculate(): void
    {
        $subtotal = 0;
        foreach ($this->items as $item) {
            $subtotal += $item->getLineTotalCents();
        }

        $this->subtotalCents = $subtotal;
        $this->discountCents = $this->promoCode?->discountFor($subtotal) ?? 0;
        $this->totalCents = $subtotal - $this->discountCents;
    }
}
```

Ce qu'il faut comprendre :

- **Le constructeur impose l'état valide minimal.** Doctrine n'appelle pas le constructeur quand il recharge une entité depuis la base (il utilise la réflexion), donc tu peux le rendre aussi exigeant que tu veux.
- **Les totaux n'ont pas de setters.** Ils sont **calculés** par `recalculate()`, appelée à chaque ajout de ligne ou de code promo. Impossible d'avoir une commande dont le total ne correspond pas à ses lignes. La base vérifiera la même égalité avec une contrainte `CHECK` (section 10).
- **La devise est copiée de l'événement** à la création, encore un « gel ».
- **`paymentReference` unique.** Quand Stripe enverra deux fois le même webhook (ça arrive), l'index unique empêchera d'attacher le même paiement à deux commandes. On en reparlera au Module 6 (idempotence).
- **Index `(status, expires_at)`** : la tâche planifiée du Module 5 cherchera toutes les minutes « les commandes en attente dont l'expiration est passée ». Cet index la rend instantanée même avec des millions de commandes.
- **`onDelete: 'SET NULL'`** sur le code promo : supprimer un code promo ne supprime pas les commandes qui l'ont utilisé.

### 6.8 OrderItem

`api/src/Entity/OrderItem.php` :

```php
#[ORM\Entity(repositoryClass: OrderItemRepository::class)]
#[ORM\Table(name: 'order_items')]
class OrderItem
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Order $order;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private TicketType $ticketType;

    /** Ticket type name at purchase time (the organizer may rename it later). */
    #[ORM\Column(length: 80)]
    private string $label;

    #[ORM\Column]
    private int $quantity;

    /** Unit price at purchase time, in cents. */
    #[ORM\Column]
    private int $unitPriceCents;

    /** @var Collection<int, Ticket> */
    #[ORM\OneToMany(targetEntity: Ticket::class, mappedBy: 'orderItem', cascade: ['persist'])]
    private Collection $tickets;

    public function __construct(Order $order, TicketType $ticketType, int $quantity)
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('Quantity must be at least 1.');
        }

        $this->id = Uuid::v7();
        $this->order = $order;
        $this->ticketType = $ticketType;
        $this->label = $ticketType->getName();
        $this->quantity = $quantity;
        $this->unitPriceCents = $ticketType->getPriceCents();
        $this->tickets = new ArrayCollection();
    }

    // ... getters

    public function getLineTotalCents(): int
    {
        return $this->unitPriceCents * $this->quantity;
    }

    /** Creates one ticket per seat (called once the order is paid). */
    public function issueTickets(): void
    {
        for ($i = $this->tickets->count(); $i < $this->quantity; ++$i) {
            $this->tickets->add(new Ticket($this));
        }
    }
}
```

Deux points méritent ton attention.

**Le gel du libellé et du prix.** `label` et `unitPriceCents` sont **copiés** depuis le `TicketType` dans le constructeur. Si l'organisateur renomme « Early bird » en « Standard » et passe le prix de 20 € à 30 €, la commande d'hier affiche toujours « Early bird — 20 € ». C'est le ticket de caisse de l'analogie.

**`issueTickets()` est idempotente.** Une opération est **idempotente** si l'exécuter deux fois produit le même résultat que l'exécuter une fois. Ici, la boucle commence à `$this->tickets->count()` : si trois billets existent déjà pour une quantité de 3, elle ne fait rien. Pourquoi c'est vital ? Parce que le paiement arrive par webhook, et que les prestataires de paiement **renvoient** un webhook s'ils n'ont pas reçu de réponse assez vite. Sans idempotence, un client paierait une fois et recevrait six billets. C'est la première pierre de l'idempotence qu'on approfondira au Module 6.

### 6.9 Ticket

`api/src/Entity/Ticket.php` :

```php
/**
 * One admission. The QR code printed on the PDF encodes $code;
 * scanning it at the entrance marks the ticket as used (only once).
 */
#[ORM\Entity(repositoryClass: TicketRepository::class)]
#[ORM\Table(name: 'tickets')]
#[ORM\Index(name: 'idx_ticket_event_status', columns: ['event_id', 'status'])]
class Ticket
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'tickets')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OrderItem $orderItem;

    /** Denormalized from orderItem → order → event: scanning queries stay a single indexed lookup. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Event $event;

    /** 20 random hex chars (80 bits): impossible to guess. */
    #[ORM\Column(length: 32, unique: true)]
    private string $code;

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $holderName = null;

    #[ORM\Column(length: 20, enumType: TicketStatus::class)]
    private TicketStatus $status = TicketStatus::Valid;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $scannedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $issuedAt;

    public function __construct(OrderItem $orderItem)
    {
        $this->id = Uuid::v7();
        $this->orderItem = $orderItem;
        $this->event = $orderItem->getOrder()->getEvent();
        $this->code = strtoupper(bin2hex(random_bytes(10)));
        $this->holderName = $orderItem->getOrder()->getCustomer()->getFullName();
        $this->issuedAt = new \DateTimeImmutable();
    }

    // ... getters

    public function markUsed(User $scannedBy, \DateTimeImmutable $at): void
    {
        if (TicketStatus::Valid !== $this->status) {
            throw new \LogicException(\sprintf('Ticket %s is %s, it cannot be used.', $this->code, $this->status->value));
        }

        $this->status = TicketStatus::Used;
        $this->usedAt = $at;
        $this->scannedBy = $scannedBy;
    }

    public function cancel(): void
    {
        $this->status = TicketStatus::Cancelled;
    }
}
```

- **Le code du billet** : `random_bytes(10)` donne 10 octets aléatoires cryptographiquement sûrs, soit 80 bits, transformés en 20 caractères hexadécimaux majuscules (`3FA9C0D1...`). Avec 2^80 combinaisons, deviner un billet valide est hors de portée. N'utilise **jamais** `rand()` ou `uniqid()` pour un secret : ils sont prévisibles.
- **`markUsed()` protège l'invariant « un seul passage »** au niveau de l'objet. Attention : ce garde-fou PHP ne suffit pas si deux contrôleurs scannent le même billet à la même milliseconde aux deux portes. Le Module 7 ajoutera un `UPDATE ... WHERE status = 'valid'` atomique (`TicketRepository::admit`), sur le même principe que le stock.
- **Le billet n'a pas de workflow.** Ses états sont simples et ses transitions tiennent en deux méthodes. Un workflow serait de la sur-ingénierie. Savoir **ne pas** utiliser un outil fait aussi partie du métier.
- **Index `(event_id, status)`** : « combien de billets valides / utilisés pour cet événement ? » est la question des statistiques et du scan.

### 6.10 RefreshToken

Dernière entité, minuscule, `api/src/Entity/RefreshToken.php` :

```php
<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Gesdinet\JWTRefreshTokenBundle\Entity\RefreshToken as BaseRefreshToken;

#[ORM\Entity]
#[ORM\Table(name: 'refresh_tokens')]
class RefreshToken extends BaseRefreshToken
{
}
```

Elle hérite tout de la classe du bundle Gesdinet. On la déclare dès maintenant pour que la migration initiale contienne toutes les tables. Le fichier `api/config/packages/gesdinet_jwt_refresh_token.yaml` ne contient pour l'instant qu'une ligne :

```yaml
gesdinet_jwt_refresh_token:
    refresh_token_class: App\Entity\RefreshToken
```

Le Module 3 l'enrichira largement.

**Point de contrôle** : valide le mapping (sans toucher la base) :

```bash
docker compose exec php bin/console doctrine:mapping:info
```

Résultat attendu :

```text
 Found 9 mapped entities:

 [OK]   App\Entity\Event
 [OK]   App\Entity\Order
 [OK]   App\Entity\OrderItem
 [OK]   App\Entity\PromoCode
 [OK]   App\Entity\RefreshToken
 [OK]   App\Entity\Ticket
 [OK]   App\Entity\TicketType
 [OK]   App\Entity\User
 [OK]   App\Entity\Venue
```

> [!ATTENTION]
> Si tu vois `The class 'App\Entity\Event' was not found in the chain configured namespaces`, vérifie le `namespace` en tête du fichier et le dossier. Si tu vois `The target-entity App\Entity\OrderItem cannot be found`, c'est que tu as référencé une entité que tu n'as pas encore créée : écris-les toutes avant de valider.

## 7. Les repositories et le stock atomique

> [!NOTE]
> Rappel — Tome 1, Module Doctrine. Un **repository** est la classe chargée de **lire** (et parfois d'écrire en masse) une entité. `ServiceEntityRepository` fournit `find()`, `findOneBy()`, `findBy()` et `createQueryBuilder()`. Il est enregistré comme service : tu l'injectes par son nom de classe.

Les repositories simples (`VenueRepository`, `OrderItemRepository`) ne contiennent que le constructeur. Les autres portent des requêtes métier. Voyons les plus importants.

### 7.1 TicketTypeRepository : reserve() et release()

Voici la réponse au problème de la section 1.1. Crée `api/src/Repository/TicketTypeRepository.php` :

```php
<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TicketType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<TicketType>
 */
class TicketTypeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TicketType::class);
    }

    /**
     * Atomically takes $quantity seats if — and only if — enough remain.
     *
     * The check and the increment happen in ONE SQL statement, so two concurrent
     * buyers can never both get the last seat (the database serializes the row
     * update). A read-then-write in PHP would oversell under load.
     *
     * Note: this bypasses the Unit of Work; the in-memory entity is refreshed.
     *
     * @return bool false when not enough seats are left
     */
    public function reserve(TicketType $ticketType, int $quantity): bool
    {
        $affected = $this->getEntityManager()->createQuery(
            'UPDATE '.TicketType::class.' t
             SET t.sold = t.sold + :quantity
             WHERE t.id = :id AND t.sold + :quantity <= t.quota'
        )
            ->setParameter('quantity', $quantity)
            ->setParameter('id', $ticketType->getId(), UuidType::NAME)
            ->execute();

        $this->getEntityManager()->refresh($ticketType);

        return 1 === $affected;
    }

    /** Gives seats back (order expired, cancelled or refunded). */
    public function release(TicketType $ticketType, int $quantity): void
    {
        $this->getEntityManager()->createQuery(
            'UPDATE '.TicketType::class.' t
             SET t.sold = t.sold - :quantity
             WHERE t.id = :id AND t.sold >= :quantity'
        )
            ->setParameter('quantity', $quantity)
            ->setParameter('id', $ticketType->getId(), UuidType::NAME)
            ->execute();

        $this->getEntityManager()->refresh($ticketType);
    }
}
```

Décortiquons `reserve()` point par point.

**1. Une seule instruction SQL.** La requête DQL se traduit par :

```sql
UPDATE ticket_types
SET sold = sold + 2
WHERE id = '0193...' AND sold + 2 <= quota;
```

La **vérification** (`sold + 2 <= quota`) et la **modification** (`sold = sold + 2`) sont dans la **même** instruction. Pour PostgreSQL, une instruction `UPDATE` est **atomique** : elle s'exécute entièrement ou pas du tout, et elle pose un **verrou de ligne** pendant qu'elle travaille. Si deux `UPDATE` visent la même ligne, le second **attend** que le premier ait fini (et validé sa transaction), puis **réévalue** sa condition `WHERE` sur la nouvelle valeur de `sold`.

Rejouons le scénario de la section 1.1 avec cette requête :

```text
temps   requête A                                requête B
-----   --------------------------------------   ------------------------------------
 t1     UPDATE ... WHERE sold+1 <= 150
        -> verrouille la ligne, sold 149 -> 150
 t2                                              UPDATE ... WHERE sold+1 <= 150
                                                 -> attend le verrou de A
 t3     COMMIT (verrou libéré)
 t4                                              réévalue : 150+1 <= 150 ? NON
                                                 -> 0 ligne modifiée
résultat : A obtient la place (1 ligne), B reçoit false (0 ligne) -> pas de survente
```

**2. Le nombre de lignes modifiées est la réponse.** `execute()` sur une requête `UPDATE` renvoie le nombre de lignes affectées. Une ligne : la réservation a réussi. Zéro : il n'y avait pas assez de places. Pas besoin de relire la table pour savoir.

**3. `UuidType::NAME` dans `setParameter()`.** Sans ce troisième argument, Doctrine ne sait pas comment convertir l'objet `Uuid` en paramètre SQL dans une requête DQL « brute » ; selon les versions, tu obtiens une erreur de conversion ou une comparaison qui ne trouve jamais la ligne. Retiens : **quand tu passes un UUID en paramètre DQL, précise son type**.

**4. `refresh()` après coup.** Une requête `UPDATE` en DQL **contourne** l'**Unit of Work** — le registre interne où Doctrine garde en mémoire les entités chargées et leurs modifications. Après l'`UPDATE`, l'objet `$ticketType` en mémoire contient encore l'ancienne valeur de `sold`. `refresh()` relit la ligne en base et met l'objet à jour. Sans lui, `$ticketType->getSold()` mentirait juste après la réservation.

> [!ATTENTION]
> `refresh()` écrase aussi les modifications **non flushées** de l'entité. Si tu as fait `$ticketType->setName('VIP')` puis `reserve()`, le nouveau nom est perdu. Règle : ne mélange pas modifications de l'entité et `reserve()` dans la même opération, ou `flush()` avant.

**5. `release()` ne descend jamais sous zéro.** `WHERE t.sold >= :quantity` empêche un double `release()` (par exemple une expiration traitée deux fois) de rendre le compteur négatif.

> [!NOTE]
> Le Module 5 enveloppera `reserve()` dans une transaction plus large (création de la commande + réservation de plusieurs catégories) et expliquera les verrous pessimistes. Le principe de base, lui, ne changera pas : **la base de données est l'arbitre**, pas PHP.

### 7.2 PromoCodeRepository : le même motif

Le compteur d'utilisations d'un code promo limité (« les 50 premiers ») a exactement le même problème de concurrence. `api/src/Repository/PromoCodeRepository.php` applique la même recette :

```php
    public function findOneForEvent(Event $event, string $code): ?PromoCode
    {
        return $this->findOneBy(['event' => $event, 'code' => strtoupper(trim($code))]);
    }

    /**
     * Atomically counts one use, unless the limit is reached (same idea as
     * TicketTypeRepository::reserve()).
     */
    public function consume(PromoCode $promoCode): bool
    {
        $affected = $this->getEntityManager()->createQuery(
            'UPDATE '.PromoCode::class.' p
             SET p.usedCount = p.usedCount + 1
             WHERE p.id = :id AND (p.maxUses IS NULL OR p.usedCount < p.maxUses)'
        )
            ->setParameter('id', $promoCode->getId(), UuidType::NAME)
            ->execute();

        $this->getEntityManager()->refresh($promoCode);

        return 1 === $affected;
    }

    public function release(PromoCode $promoCode): void
    {
        $this->getEntityManager()->createQuery(
            'UPDATE '.PromoCode::class.' p
             SET p.usedCount = p.usedCount - 1
             WHERE p.id = :id AND p.usedCount > 0'
        )
            ->setParameter('id', $promoCode->getId(), UuidType::NAME)
            ->execute();

        $this->getEntityManager()->refresh($promoCode);
    }
```

Note la normalisation dans `findOneForEvent()` : le client tape `symfony20`, on cherche `SYMFONY20`. La normalisation doit être **identique** à celle du setter, sinon on ne retrouve jamais le code.

### 7.3 UserRepository : la mise à niveau des mots de passe

`api/src/Repository/UserRepository.php` :

```php
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    // ... constructeur

    /**
     * Re-hashes the password transparently when the hashing algorithm/cost changes.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(\sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->flush();
    }

    public function findOneByEmail(string $email): ?User
    {
        return $this->findOneBy(['email' => mb_strtolower(trim($email))]);
    }
}
```

`PasswordUpgraderInterface` est une petite merveille de Symfony. Le jour où tu augmentes le coût de hachage (ou passes de bcrypt à argon2id), Symfony détecte à la connexion que le hash stocké est « ancien » et appelle `upgradePassword()` avec un nouveau hash, calculé à partir du mot de passe que l'utilisateur vient de taper. Tes utilisateurs migrent progressivement sans le savoir. Le Module 3 en profitera.

### 7.4 EventRepository et OrderRepository

`api/src/Repository/EventRepository.php` ajoute deux méthodes :

```php
    public function slugExists(string $slug): bool
    {
        return null !== $this->findOneBy(['slug' => $slug]);
    }

    /**
     * Published events whose end date is past: candidates for the "complete" transition.
     *
     * @return list<Event>
     */
    public function findFinishedPublished(\DateTimeImmutable $now, int $limit = 100): array
    {
        /** @var list<Event> */
        return $this->createQueryBuilder('e')
            ->where('e.status = :status')
            ->andWhere('e.endsAt < :now')
            ->setParameter('status', EventStatus::Published)
            ->setParameter('now', $now)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
```

Et `api/src/Repository/OrderRepository.php` :

```php
    public function referenceExists(string $reference): bool
    {
        return null !== $this->findOneBy(['reference' => $reference]);
    }

    public function findOneByPaymentReference(string $paymentReference): ?Order
    {
        return $this->findOneBy(['paymentReference' => $paymentReference]);
    }

    /**
     * Pending orders whose hold time is over.
     *
     * @return list<Order>
     */
    public function findExpiredPending(\DateTimeImmutable $now, int $limit = 200): array
    {
        /** @var list<Order> */
        return $this->createQueryBuilder('o')
            ->where('o.status = :status')
            ->andWhere('o.expiresAt <= :now')
            ->setParameter('status', OrderStatus::Pending)
            ->setParameter('now', $now)
            ->orderBy('o.expiresAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
```

Observe :

- `setParameter('status', EventStatus::Published)` : on passe **directement l'enum**, Doctrine le convertit en `'published'`.
- `setMaxResults($limit)` : une tâche planifiée ne charge **jamais** « toutes » les lignes d'un coup. Si 50 000 commandes expiraient en même temps (panne du prestataire de paiement), tout charger ferait exploser la mémoire. On traite par lots de 200, et l'exécution suivante prendra le reste.
- `findExpiredPending()` et `findFinishedPublished()` correspondent exactement aux index `idx_order_status_expires` et `idx_event_status_starts` posés sur les entités. On conçoit les index **en fonction des requêtes**, pas au hasard.
- Le commentaire `/** @var list<Event> */` aide PHPStan (niveau 8) : `getResult()` renvoie `mixed`, on lui dit ce qu'on sait.

`TicketRepository` ne contient pour l'instant que `findOneByCode()` (avec normalisation en majuscules). `VenueRepository` et `OrderItemRepository` sont vides. Récupère-les avec `git show 016fb7a:api/src/Repository/TicketRepository.php` si besoin.

## 8. Les workflows : des machines à états

### 8.1 Le problème

Un événement passe par plusieurs états : brouillon, publié, annulé, terminé. Toutes les combinaisons ne sont pas permises :

- on peut publier un brouillon, mais pas « republier » un événement annulé ;
- on peut annuler un brouillon ou un événement publié, mais pas un événement terminé ;
- seul un événement publié peut être déclaré terminé.

Sans outil, on écrit des `if` dans chaque contrôleur : `if ($event->getStatus() === EventStatus::Draft) { ... }`. Le jour où une règle change, il faut retrouver tous ces `if`. Pire : rien ne documente le cycle de vie complet en un seul endroit.

Le composant **Workflow** de Symfony résout ça. Tu décris en YAML les **places** (les états possibles) et les **transitions** (les changements autorisés, chacune avec ses états de départ et d'arrivée), et Symfony refuse toute transition non déclarée.

Il existe deux types :

| Type | Une entité peut être dans… | Usage |
|---|---|---|
| `workflow` | plusieurs places à la fois | processus parallèles (relecture juridique ET relecture technique) |
| `state_machine` | **une seule** place à la fois | cycle de vie d'un objet : commande, événement |

Une commande ne peut pas être à la fois payée et expirée. On utilise donc `state_machine`.

### 8.2 La configuration

Remplace le contenu de `api/config/packages/workflow.yaml` :

```yaml
# Two state machines drive the life cycle of events and orders.
# Visualize them: bin/console workflow:dump order --with-metadata | dot -Tsvg -o order.svg
framework:
    workflows:
        event_publishing:
            type: state_machine
            audit_trail:
                enabled: '%kernel.debug%'
            marking_store:
                type: method
                property: status
            supports:
                - App\Entity\Event
            initial_marking: draft
            places:
                - draft
                - published
                - cancelled
                - completed
            transitions:
                publish:
                    from: draft
                    to: published
                cancel:
                    from: [draft, published]
                    to: cancelled
                complete:
                    from: published
                    to: completed

        order:
            type: state_machine
            audit_trail:
                enabled: '%kernel.debug%'
            marking_store:
                type: method
                property: status
            supports:
                - App\Entity\Order
            initial_marking: pending
            places:
                - pending
                - paid
                - cancelled
                - expired
                - refunded
            transitions:
                pay:
                    from: pending
                    to: paid
                cancel:
                    from: pending
                    to: cancelled
                expire:
                    from: pending
                    to: expired
                refund:
                    from: paid
                    to: refunded
```

Les clés, une par une :

- **`type: state_machine`** : une seule place à la fois.
- **`marking_store`** : *où* lire et écrire l'état courant. `type: method` + `property: status` signifie « appelle `getStatus()` pour lire et `setStatus()` pour écrire ». D'où le `setStatus($status, $context)` particulier de nos entités.
- **`supports`** : la ou les classes concernées.
- **`initial_marking`** : l'état de départ. Il correspond à la valeur par défaut de la propriété (`EventStatus::Draft`).
- **`audit_trail`** : en mode debug, chaque transition est journalisée dans les logs. Pratique pour comprendre « qui a annulé cet événement ? » en développement.

On peut dessiner ces deux machines :

```text
 event_publishing                          order

           publish                                   pay           refund
 [draft] ----------> [published]           [pending] ----> [paid] -------> [refunded]
    |                 |        |              |   |
    | cancel   cancel |        | complete     |   | expire
    v                 v        v              |   v
 [cancelled] <--------+   [completed]         |  [expired]
                                              | cancel
                                              v
                                         [cancelled]
```

> [!ASTUCE]
> Le commentaire en tête du fichier donne la commande pour générer ce schéma automatiquement : `docker compose exec php bin/console workflow:dump order`. Elle produit du format **Graphviz** (`dot`). Si tu n'as pas Graphviz, ajoute `--dump-format=mermaid` et lis simplement le texte produit : il liste chaque transition, c'est déjà très parlant.

### 8.3 Utiliser un workflow

Symfony crée un service par machine : `state_machine.event_publishing` et `state_machine.order`. Dans un service, tu l'injectes avec l'attribut `#[Target]` :

> [!EXEMPLE]
> ```php
> use Symfony\Component\DependencyInjection\Attribute\Target;
> use Symfony\Component\Workflow\WorkflowInterface;
>
> final readonly class EventPublisher
> {
>     public function __construct(
>         #[Target('event_publishing')]
>         private WorkflowInterface $eventWorkflow,
>     ) {
>     }
>
>     public function publish(Event $event): void
>     {
>         if (!$this->eventWorkflow->can($event, 'publish')) {
>             throw new \DomainException('Cet événement ne peut pas être publié.');
>         }
>         $this->eventWorkflow->apply($event, 'publish'); // appelle $event->setStatus(Published)
>     }
> }
> ```

Les trois méthodes à connaître :

| Méthode | Rôle |
|---|---|
| `can($objet, 'transition')` | `true` si la transition est permise depuis l'état actuel |
| `apply($objet, 'transition')` | applique la transition ; lève `NotEnabledTransitionException` sinon |
| `getEnabledTransitions($objet)` | liste des transitions possibles maintenant (pratique pour un front qui affiche les boutons) |

> [!ATTENTION]
> `apply()` modifie l'objet **en mémoire**. Il ne fait **pas** de `flush()`. N'oublie pas `$entityManager->flush()` ensuite, sinon le changement de statut n'atteint jamais la base.

Le vrai intérêt arrivera au Module 4 : le composant Workflow émet des **événements** à chaque étape (`workflow.event_publishing.guard.publish`, `...transition`, `...completed`). On y branchera un **guard listener** (« on ne publie pas un événement sans catégorie de billet ») et des effets de bord. La logique métier se greffe sur le cycle de vie sans toucher aux contrôleurs.

## 9. Le listener de slug

Un **slug** est la version « URL » d'un titre : `Festival Donia 2026` devient `festival-donia-2026`. Il sert aux URL publiques, plus lisibles et mieux référencées qu'un UUID.

On veut qu'il soit généré automatiquement à la création et **unique**. On utilise un **entity listener** Doctrine : une classe appelée par Doctrine à un moment du cycle de vie d'une entité précise, mais qui, contrairement à un lifecycle callback, est un **service** — elle peut recevoir d'autres services par injection.

Crée `api/src/EventListener/EventSlugListener.php` :

```php
<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Event;
use App\Repository\EventRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Generates a unique, URL-friendly slug the first time an event is saved:
 * "Festival Donia 2026" → "festival-donia-2026" (then "-2", "-3"... on collision).
 */
#[AsEntityListener(event: Events::prePersist, entity: Event::class)]
final readonly class EventSlugListener
{
    public function __construct(
        private SluggerInterface $slugger,
        private EventRepository $events,
    ) {
    }

    public function prePersist(Event $event): void
    {
        if ('' !== $event->getSlug()) {
            return;
        }

        $base = $this->slugger->slug($event->getTitle())->lower()->truncate(170, '', false)->toString();
        $slug = $base;
        for ($i = 2; $this->events->slugExists($slug); ++$i) {
            $slug = $base.'-'.$i;
        }

        $event->setSlug($slug);
    }
}
```

Explications :

- **`#[AsEntityListener(event: Events::prePersist, entity: Event::class)]`** : « appelle `prePersist()` de ce service juste avant le premier `INSERT` d'un `Event` ». Pas de configuration YAML : l'autoconfiguration de Symfony lit l'attribut.
- **`SluggerInterface`** (composant String) translittère les accents et retire les caractères spéciaux : `Jazz & Blues à Lyon` → `Jazz-Blues-a-Lyon`, puis `->lower()` → `jazz-blues-a-lyon`.
- **`truncate(170, '', false)`** : la colonne fait 180 caractères ; on garde 10 caractères de marge pour le suffixe `-2`, `-37`…
- **La boucle** teste `festival`, puis `festival-2`, `festival-3`… jusqu'à trouver un slug libre.
- **On ne régénère jamais un slug existant** : si l'organisateur corrige une faute dans le titre, l'URL publique déjà partagée reste valide.

> [!ATTENTION]
> Cette boucle a une faiblesse : deux événements de même titre créés **exactement** en même temps peuvent tous deux trouver `festival` libre. L'index unique sur `slug` fera alors échouer le second `INSERT` (`SQLSTATE[23505]: Unique violation`). C'est acceptable ici (création manuelle par un organisateur, collision rarissime), et c'est l'index qui garantit la cohérence. Retiens le motif : **vérification applicative pour le confort, contrainte en base pour la garantie**.
## 10. Toutes les dates en UTC

### 10.1 Le piège

PostgreSQL a deux types de date-heure : `TIMESTAMP WITHOUT TIME ZONE` et `TIMESTAMP WITH TIME ZONE`. Doctrine, par défaut, mappe `datetime_immutable` sur le premier (c'est ce que tu vois dans la migration : `TIMESTAMP(0) WITHOUT TIME ZONE`). Que se passe-t-il quand un organisateur à Paris envoie `2026-12-20T20:00:00+01:00` ?

1. PHP crée un `DateTimeImmutable` avec le décalage `+01:00` ;
2. Doctrine le formate en `2026-12-20 20:00:00` — **le décalage est perdu** ;
3. à la relecture, PHP interprète `20:00:00` dans le fuseau par défaut du serveur (UTC dans notre conteneur) : `20:00 UTC`, soit 21:00 à Paris.

Le concert est décalé d'une heure. Et si un autre client envoie `+03:00` (Madagascar), son décalage est de trois heures. Les données deviennent incohérentes sans aucune erreur visible.

### 10.2 La solution : un type Doctrine qui convertit en UTC

La règle pro est simple : **on stocke en UTC, on affiche dans le fuseau de l'utilisateur**. On remplace le type `datetime_immutable` de Doctrine par une version qui convertit systématiquement.

> [!NOTE]
> Dans le dépôt de référence, ce type est arrivé un peu plus tard, avec le commit `39d0fd7` (Module 4), quand l'API a commencé à recevoir des dates envoyées par des clients. Comme il concerne toutes les colonnes de date, on l'installe dès maintenant dans `fety-tuto` : c'est plus sain de partir avec la bonne règle. Il ne change pas le schéma SQL.

Crée `api/src/Doctrine/Type/UtcDateTimeImmutableType.php` :

```php
<?php

declare(strict_types=1);

namespace App\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeImmutableType;

/**
 * Replaces Doctrine's "datetime_immutable" type: every date is converted to UTC
 * before being written, and read back as UTC.
 *
 * Without it, "2026-12-20T20:00:00+01:00" sent by a client would be stored as
 * "2026-12-20 20:00:00" (the offset is dropped by the column type) and read back
 * as 20:00 UTC — one hour off. Display time zones are the front-end's job
 * (each Event carries its own IANA time zone).
 *
 * @see config/packages/doctrine.yaml (dbal.types)
 */
final class UtcDateTimeImmutableType extends DateTimeImmutableType
{
    private static ?\DateTimeZone $utc = null;

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value instanceof \DateTimeImmutable) {
            $value = $value->setTimezone(self::utc());
        }

        return parent::convertToDatabaseValue($value, $platform);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if (null === $value || $value instanceof \DateTimeImmutable) {
            return $value;
        }

        $date = \DateTimeImmutable::createFromFormat($platform->getDateTimeFormatString(), (string) $value, self::utc());
        if (false === $date) {
            return parent::convertToPHPValue($value, $platform);
        }

        return $date;
    }

    private static function utc(): \DateTimeZone
    {
        return self::$utc ??= new \DateTimeZone('UTC');
    }
}
```

- **À l'écriture**, `setTimezone(UTC)` convertit l'instant : `20:00+01:00` devient `19:00 UTC`. C'est le **même instant**, exprimé autrement.
- **À la lecture**, `createFromFormat(..., UTC)` crée la date **explicitement** en UTC, quel que soit le fuseau par défaut de PHP.
- Le `static $utc` évite de recréer un objet `DateTimeZone` à chaque ligne lue : sur une liste de 1 000 commandes, ça compte.

Puis déclare le remplacement dans `api/config/packages/doctrine.yaml`, sous `dbal` :

```yaml
doctrine:
    dbal:
        url: '%env(resolve:DATABASE_URL)%'
        # ...
        profiling_collect_backtrace: '%kernel.debug%'

        # All dates are stored in UTC, whatever offset the client sent.
        types:
            datetime_immutable: App\Doctrine\Type\UtcDateTimeImmutableType
```

En redéclarant le nom `datetime_immutable`, **toutes** les colonnes `Types::DATETIME_IMMUTABLE` (y compris celles du trait) utilisent notre type. Aucune entité à modifier.

## 11. La migration et les contraintes CHECK

### 11.1 Générer la migration

Génère la migration à partir du mapping :

```bash
docker compose exec php bin/console doctrine:migrations:diff
```

Résultat attendu :

```text
 Generated new migration class to "/app/migrations/VersionAAAAMMJJHHMMSS.php"

 To run just this migration for testing purposes, you can use migrations:execute --up 'DoctrineMigrations\\VersionAAAAMMJJHHMMSS'
```

Le nom de ta classe différera de celui du dépôt de référence (`Version20261123161122`) : il contient la date et l'heure de génération. C'est normal.

Ouvre le fichier. Doctrine a généré tous les `CREATE TABLE`, les index et les clés étrangères. Extrait de `api/migrations/Version20261123161122.php` :

```php
    public function getDescription(): string
    {
        return 'Initial schema: users, venues, events, ticket types, orders, tickets, promo codes, refresh tokens';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE events (id UUID NOT NULL, title VARCHAR(150) NOT NULL, slug VARCHAR(180) NOT NULL, ...)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5387574A989D9B62 ON events (slug)');
        $this->addSql('CREATE INDEX idx_event_status_starts ON events (status, starts_at)');
        // ...
        $this->addSql('ALTER TABLE order_items ADD CONSTRAINT FK_62809DB08D9F6D38 FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE NOT DEFERRABLE');
        // ...
```

Remplis toujours `getDescription()` : `doctrine:migrations:list` affiche cette phrase, et dans six mois tu seras content de savoir ce que fait chaque migration.

Parcours les clés étrangères générées : tu retrouves chaque `onDelete` déclaré dans les entités (`ON DELETE CASCADE` pour `order_items → orders`, `ON DELETE SET NULL` pour `orders → promo_codes`). Les relations sans `onDelete` (par exemple `events → users`) n'ont pas de clause : PostgreSQL **refusera** de supprimer un organisateur qui a des événements. C'est voulu : on ne perd pas l'historique de ventes par une suppression de compte.

### 11.2 Ajouter les contraintes CHECK à la main

Doctrine ne génère pas de contraintes `CHECK` à partir de ton mapping. On les ajoute **à la main**, à la fin de `up()` :

```php
        // Business invariants also enforced by the database (Doctrine does not manage CHECK constraints).
        $this->addSql('ALTER TABLE ticket_types ADD CONSTRAINT chk_ticket_types_stock CHECK (sold >= 0 AND sold <= quota)');
        $this->addSql('ALTER TABLE ticket_types ADD CONSTRAINT chk_ticket_types_price CHECK (price_cents >= 0)');
        $this->addSql('ALTER TABLE promo_codes ADD CONSTRAINT chk_promo_codes_uses CHECK (used_count >= 0 AND (max_uses IS NULL OR used_count <= max_uses))');
        $this->addSql('ALTER TABLE promo_codes ADD CONSTRAINT chk_promo_codes_percent CHECK (percent_off BETWEEN 1 AND 100)');
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT chk_orders_amounts CHECK (total_cents >= 0 AND total_cents = subtotal_cents - discount_cents)');
        $this->addSql('ALTER TABLE order_items ADD CONSTRAINT chk_order_items_quantity CHECK (quantity > 0)');
        $this->addSql('ALTER TABLE events ADD CONSTRAINT chk_events_dates CHECK (ends_at > starts_at)');
    }
```

Une **contrainte CHECK** est une condition que PostgreSQL vérifie à **chaque** `INSERT` et `UPDATE` de la ligne. Si elle est fausse, l'instruction échoue avec `SQLSTATE[23514]: Check violation`.

Pourquoi doubler ce qui est déjà vérifié en PHP ? Parce que PHP n'est pas le seul à écrire en base :

- un développeur pressé lance un `UPDATE` à la main en production ;
- un futur script d'import oublie la validation ;
- une requête DQL « brute » (comme nos `UPDATE` atomiques) contourne les validateurs Symfony ;
- une deuxième application (un outil d'analyse, un ancien back-office) partage la base.

La base est **le dernier rempart**. `chk_ticket_types_stock` garantit qu'aucun chemin, même imprévu, ne peut produire de survente. C'est ce que vérifie le test `testDatabaseRejectsOversellingEvenWithoutTheRepository` (section 13).

Chaque contrainte a un **nom explicite** (`chk_<table>_<règle>`). Quand une erreur survient, le message contient ce nom : `new row for relation "ticket_types" violates check constraint "chk_ticket_types_stock"`. Tu sais immédiatement quelle règle a sauté.

> [!ATTENTION]
> Le `down()` généré ne supprime pas explicitement les contraintes CHECK. Ce n'est pas grave ici : `DROP TABLE` les emporte avec la table. Mais si un jour tu ajoutes une contrainte CHECK dans une migration **séparée**, écris son `down()` : `ALTER TABLE ... DROP CONSTRAINT chk_...`.

### 11.3 Exécuter la migration

```bash
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
```

Résultat attendu (les durées varient) :

```text
 [notice] Migrating up to DoctrineMigrations\VersionAAAAMMJJHHMMSS
 [notice] finished in 180.4ms, used 24M memory, 1 migrations executed, 62 sql queries

 [OK] Successfully migrated to version: DoctrineMigrations\VersionAAAAMMJJHHMMSS
```

Puis vérifie que le schéma correspond au mapping :

```bash
docker compose exec php bin/console doctrine:schema:validate
```

Résultat attendu :

```text
Mapping
-------

 [OK] The mapping files are correct.

Database
--------

 [OK] The database schema is in sync with the mapping files.
```

Tu peux aussi contrôler une contrainte directement dans PostgreSQL :

```bash
docker compose exec php bin/console dbal:run-sql "SELECT conname FROM pg_constraint WHERE contype = 'c' ORDER BY conname"
```

Tu dois voir tes sept contraintes, de `chk_events_dates` à `chk_ticket_types_stock`.

> [!ATTENTION]
> Si `migrations:migrate` échoue avec `SQLSTATE[42P07]: Duplicate table: relation "users" already exists`, ta base contient des tables créées autrement (par un `doctrine:schema:update` lancé au Module 1, par exemple). En développement, repars de zéro : `docker compose exec php bin/console doctrine:database:drop --force` puis `doctrine:database:create` et relance la migration.

## 12. Données de test et de démo : Foundry

### 12.1 Pourquoi des factories ?

Pour tester `reserve()`, il faut un `TicketType` en base. Qui exige un `Event`. Qui exige une `Venue` et un organisateur `User`… Écrire ces quatre objets à la main dans chaque test, c'est 30 lignes de bruit.

**Foundry** (bundle `zenstruck/foundry`) fournit des **factories** : des classes qui savent fabriquer une entité valide avec des valeurs par défaut réalistes (grâce à **Faker**, une bibliothèque de fausses données), et créer automatiquement ses dépendances. Dans un test, `TicketTypeFactory::createOne(['quota' => 5])` crée le type de billet, son événement, sa salle, son organisateur… et ne précise que ce qui compte pour le test : le quota.

### 12.2 Les factories

`api/src/Factory/UserFactory.php` :

```php
<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\User;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<User>
 */
final class UserFactory extends PersistentObjectFactory
{
    public const string DEFAULT_PASSWORD = 'password';

    public function __construct(
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    public static function class(): string
    {
        return User::class;
    }

    public function organizer(?string $organizationName = null): self
    {
        return $this->with([
            'roles' => [User::ROLE_ORGANIZER],
            'organizationName' => $organizationName ?? self::faker()->company(),
        ]);
    }

    public function admin(): self
    {
        return $this->with(['roles' => [User::ROLE_ADMIN]]);
    }

    protected function defaults(): array
    {
        return [
            'email' => self::faker()->unique()->safeEmail(),
            'firstName' => self::faker()->firstName(),
            'lastName' => self::faker()->lastName(),
            'roles' => [],
            'password' => self::DEFAULT_PASSWORD, // hashed in initialize()
        ];
    }

    protected function initialize(): static
    {
        return $this->afterInstantiate(function (User $user): void {
            $user->setPassword($this->passwordHasher->hashPassword($user, $user->getPassword()));
        });
    }
}
```

Ce qu'il faut retenir :

- **`defaults()`** : les valeurs par défaut. `faker()->unique()->safeEmail()` garantit des e-mails différents à chaque appel (sinon l'index unique exploserait) et dans des domaines réservés aux exemples, jamais de vraies adresses.
- **Les « états »** (`organizer()`, `admin()`) : des méthodes qui renvoient une **copie** de la factory avec des valeurs modifiées. Elles se lisent comme une phrase : `UserFactory::new()->organizer('Fety Productions')->create()`.
- **`afterInstantiate()`** : le mot de passe en clair `password` est haché juste après l'instanciation. La factory reçoit le hasher par injection de dépendances (les factories Foundry sont des services). Le Module 3 utilisera `UserFactory::DEFAULT_PASSWORD` pour se connecter dans les tests.

`api/src/Factory/EventFactory.php` :

```php
/**
 * @extends PersistentObjectFactory<Event>
 */
final class EventFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Event::class;
    }

    public function published(): self
    {
        return $this->with(['status' => EventStatus::Published]);
    }

    public function cancelled(string $reason = 'Annulé par l\'organisateur'): self
    {
        return $this->with(['status' => EventStatus::Cancelled, 'cancellationReason' => $reason]);
    }

    /** Starts in $days days (negative = in the past), lasts $hours hours. */
    public function startingIn(int $days, int $hours = 4): self
    {
        $startsAt = new \DateTimeImmutable(\sprintf('%+d days 20:00', $days));

        return $this->with([
            'startsAt' => $startsAt,
            'endsAt' => $startsAt->modify(\sprintf('+%d hours', $hours)),
        ]);
    }

    protected function defaults(): callable
    {
        return static function (): array {
            $startsAt = \DateTimeImmutable::createFromMutable(self::faker()->dateTimeBetween('+1 week', '+6 months'))->setTime(20, 0);

            return [
                'title' => rtrim(self::faker()->sentence(3), '.'),
                'description' => self::faker()->paragraphs(3, true),
                'category' => self::faker()->randomElement(EventCategory::cases()),
                'startsAt' => $startsAt,
                'endsAt' => $startsAt->modify('+4 hours'),
                'venue' => VenueFactory::new(),
                'organizer' => UserFactory::new()->organizer(),
                'status' => EventStatus::Draft,
            ];
        };
    }
}
```

Trois finesses :

- **`defaults()` renvoie une fonction** (`callable`) au lieu d'un tableau : `endsAt` dépend de `startsAt`, il faut que les deux soient calculés **ensemble**, à chaque création, à partir de la même valeur aléatoire.
- **`'venue' => VenueFactory::new()`** : on passe une **factory**, pas un objet. Foundry ne crée la salle que si le test ne fournit pas la sienne. C'est ce qui permet `EventFactory::createOne(['venue' => $maSalle])`.
- **Les états `published()` et `cancelled()` écrivent directement le statut**, sans passer par le workflow. Pour fabriquer des données de test, c'est acceptable et voulu : on veut un état de départ, pas tester la transition. Foundry passe par `setStatus()`, ce qui déclenche aussi la date de publication.

Les trois autres factories suivent le même modèle. `api/src/Factory/TicketTypeFactory.php` :

```php
    protected function defaults(): array
    {
        return [
            'event' => EventFactory::new(),
            'name' => self::faker()->randomElement(['Standard', 'Early bird', 'VIP', 'Fosse', 'Balcon']),
            'priceCents' => self::faker()->numberBetween(10, 80) * 100,
            'quota' => self::faker()->numberBetween(50, 300),
            'maxPerOrder' => 10,
        ];
    }
```

`api/src/Factory/VenueFactory.php` :

```php
    protected function defaults(): array
    {
        return [
            'name' => 'Salle '.self::faker()->lastName(),
            'address' => self::faker()->streetAddress(),
            'city' => self::faker()->city(),
            'country' => 'FR',
            'capacity' => self::faker()->numberBetween(200, 5000),
            'createdBy' => UserFactory::new()->organizer(),
        ];
    }
```

`api/src/Factory/PromoCodeFactory.php` :

```php
    protected function defaults(): array
    {
        return [
            'event' => EventFactory::new(),
            'code' => strtoupper(self::faker()->unique()->bothify('PROMO-####')),
            'percentOff' => self::faker()->randomElement([10, 15, 20, 50]),
            'active' => true,
        ];
    }
```

> [!ASTUCE]
> Tu peux générer le squelette d'une factory avec MakerBundle : `docker compose exec php bin/console make:factory`. Il propose la liste des entités et pré-remplit `defaults()`. Il te reste à rendre les valeurs réalistes et à ajouter tes états.

**Pas de factory pour `Order`, `OrderItem` et `Ticket`.** Ces objets naissent par leur constructeur métier (`new Order(...)`, `$order->addItem(...)`, `$item->issueTickets()`) qui garantit leur cohérence (totaux, prix figés). Les tests les construisent donc comme le fera le vrai code.

### 12.3 La story de démo

Une **story** Foundry est un scénario de données nommé et réutilisable. `api/src/Story/DemoStory.php` fabrique un jeu de démo réaliste : un admin, deux organisateurs, un client, huit utilisateurs aléatoires, cinq salles (dont une à Antananarivo), huit événements publiés avec leurs catégories de billets, un brouillon, un annulé, un passé et deux codes promo. Extrait :

```php
/**
 * Realistic demo dataset for the portfolio demo and local development.
 * Every account uses the password DemoStory::PASSWORD.
 */
final class DemoStory extends Story
{
    public const string PASSWORD = 'demo1234';

    public function build(): void
    {
        $admin = UserFactory::new()->admin()->create([
            'email' => 'admin@fety.test', 'firstName' => 'Alice', 'lastName' => 'Admin', 'password' => self::PASSWORD,
        ]);
        $this->addState('admin', $admin);

        $productions = UserFactory::new()->organizer('Fety Productions')->create([
            'email' => 'orga@fety.test', 'firstName' => 'Hery', 'lastName' => 'Rakoto', 'password' => self::PASSWORD,
        ]);
        // ... $lumiere, $customer, UserFactory::createMany(8)

        $venues = [
            // ...
            'tana' => VenueFactory::createOne(['name' => 'Esplanade d\'Anosy', 'address' => 'Lac Anosy', 'city' => 'Antananarivo', 'country' => 'MG', 'capacity' => 4000, 'latitude' => '-18.917000', 'longitude' => '47.524000', 'createdBy' => $productions]),
        ];

        $events = [
            ['Nuit Salegy & Afro-House', EventCategory::Concert, 'tana', $productions, 21, ['Pelouse' => [1500, 2500], 'Carré Or' => [4500, 300]]],
            // ...
        ];

        foreach ($events as [$title, $category, $venueKey, $organizer, $inDays, $ticketTypes]) {
            $venue = $venues[$venueKey];
            $event = EventFactory::new()->published()->startingIn($inDays, 5)->create([
                'title' => $title,
                'category' => $category,
                'venue' => $venue,
                'organizer' => $organizer,
                'description' => $this->describe($title, $venue->getCity()),
                'timezone' => 'MG' === $venue->getCountry() ? 'Indian/Antananarivo' : 'Europe/Paris',
                'coverImageUrl' => 'https://picsum.photos/seed/'.rawurlencode($title).'/1200/630',
            ]);

            $position = 0;
            foreach ($ticketTypes as $name => [$price, $quota]) {
                TicketTypeFactory::createOne(['event' => $event, 'name' => $name, 'priceCents' => $price, 'quota' => $quota, 'position' => $position++]);
            }
        }

        // ... brouillon, annulé, passé, codes promo SYMFONY20 et LUMIERES10
    }

    public static function organizer(): User
    {
        /** @var User */
        return self::get('organizer');
    }

    // ... customer(), describe()
}
```

Récupère le fichier complet avec `git show 016fb7a:api/src/Story/DemoStory.php`. Remarque :

- **`addState()` / `get()`** : la story mémorise des objets clés (l'organisateur, le client) pour qu'un test ou une autre story puisse les retrouver : `DemoStory::organizer()`.
- **Tous les comptes de démo ont le mot de passe `demo1234`** et des e-mails en `.test` (domaine réservé, qui ne recevra jamais de vrai courrier).
- **La déstructuration dans le `foreach`** (`foreach ($events as [$title, $category, ...])`) rend le tableau de données lisible comme une feuille de calcul.

Enfin, `api/src/DataFixtures/AppFixtures.php` délègue à la story :

```php
final class AppFixtures extends Fixture
{
    public function load(ObjectManager $manager): void
    {
        DemoStory::load();
    }
}
```

Charge les données de démo dans ta base de développement :

```bash
docker compose exec php bin/console doctrine:fixtures:load --no-interaction
```

Résultat attendu :

```text
   > purging database
   > loading App\DataFixtures\AppFixtures
```

Vérifie avec une requête SQL :

```bash
docker compose exec php bin/console dbal:run-sql "SELECT title, slug, status FROM events ORDER BY starts_at LIMIT 3"
```

Tu dois voir des slugs générés par ton listener, par exemple `salon-du-jeu-video-edition-passee` pour l'événement passé.

> [!ATTENTION]
> `doctrine:fixtures:load` **vide** la base avant de charger (c'est le `purging database`). Ne lance jamais cette commande sur une base de production sans savoir ce que tu fais. Au Module 11, on verra comment charger les fixtures de démo en production, en connaissance de cause.
## 13. Tester ce qu'on a construit

### 13.1 Deux familles de tests

> [!NOTE]
> Rappel — Tome 1, Module Tests. Un **test unitaire** vérifie une classe isolée, sans base ni conteneur : il est très rapide (quelques millisecondes). Un **test d'intégration** démarre le **noyau** Symfony (`KernelTestCase`) et utilise les vrais services et la vraie base : plus lent, mais il prouve que les pièces s'emboîtent.

Notre modèle se prête bien aux deux :

| Quoi | Type | Pourquoi |
|---|---|---|
| Totaux d'une commande, arrondi du code promo, prix figés, `isOnSale()` | unitaire | logique PHP pure, aucune base nécessaire |
| `reserve()` / `release()` / `consume()` | intégration | c'est du SQL : seul PostgreSQL peut prouver que ça marche |
| Contraintes CHECK | intégration | elles vivent dans la base |
| Workflows, listener de slug | intégration | ils sont câblés par le conteneur de services |

### 13.2 Isolation : DAMA et ResetDatabase

Un test d'intégration écrit en base. Si le test suivant voit ses données, les tests deviennent dépendants de leur ordre d'exécution : le cauchemar. Deux outils règlent ça :

- **`ResetDatabase`** (trait Foundry) : au tout premier test qui l'utilise, il recrée le schéma de la base de test (`app_test`, grâce au suffixe `_test` configuré dans `doctrine.yaml`).
- **DAMA DoctrineTestBundle** : il ouvre une **transaction** au début de chaque test et fait un **ROLLBACK** à la fin. Tout ce que le test a écrit disparaît, instantanément. C'est bien plus rapide que de vider les tables.

> [!NOTE]
> Comme tout le test s'exécute à l'intérieur d'une transaction DAMA, les verrous et les `COMMIT` ne se comportent pas exactement comme en production. Pour **démontrer** la concurrence (deux processus réels), il faudra autre chose : le Module 5 te montrera la commande `app:checkout:rush`. Ici, on teste la **logique** de `reserve()`.

### 13.3 Les tests unitaires

`api/tests/Unit/Entity/OrderTest.php` :

```php
final class OrderTest extends TestCase
{
    public function testTotalsAreComputedFromItems(): void
    {
        $order = $this->newOrder();
        $order->addItem($this->ticketType(2500), 2);
        $order->addItem($this->ticketType(1000), 1);

        self::assertSame(6000, $order->getSubtotalCents());
        self::assertSame(0, $order->getDiscountCents());
        self::assertSame(6000, $order->getTotalCents());
        self::assertSame(3, $order->getTicketCount());
    }

    public function testPromoCodeDiscountIsRoundedDown(): void
    {
        $order = $this->newOrder();
        $order->addItem($this->ticketType(999), 1);
        $order->applyPromoCode((new PromoCode())->setCode('TEST')->setPercentOff(15));

        // 15 % of 999 = 149.85 → 149: the customer never gets more than promised.
        self::assertSame(149, $order->getDiscountCents());
        self::assertSame(850, $order->getTotalCents());
    }

    public function testItemFreezesNameAndPriceAtPurchaseTime(): void
    {
        $ticketType = $this->ticketType(2000)->setName('Early bird');
        $item = $this->newOrder()->addItem($ticketType, 1);

        $ticketType->setName('Standard')->setPriceCents(3000);

        self::assertSame('Early bird', $item->getLabel());
        self::assertSame(2000, $item->getUnitPriceCents());
    }

    public function testIssueTicketsCreatesOneTicketPerSeatAndIsIdempotent(): void
    {
        $order = $this->newOrder();
        $item = $order->addItem($this->ticketType(1000), 3);

        $item->issueTickets();
        $item->issueTickets(); // e.g. a payment webhook delivered twice

        self::assertCount(3, $order->getTickets());
        self::assertCount(3, array_unique(array_map(static fn ($t) => $t->getCode(), $order->getTickets())));
    }

    public function testQuantityMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->newOrder()->addItem($this->ticketType(1000), 0);
    }

    private function newOrder(): Order
    {
        $customer = (new User())->setEmail('lova@example.com')->setFirstName('Lova')->setLastName('Rasoa');

        return new Order($customer, new Event(), 'FT-TEST0001', new \DateTimeImmutable('+15 minutes'));
    }

    private function ticketType(int $priceCents): TicketType
    {
        return (new TicketType())->setName('Standard')->setPriceCents($priceCents)->setQuota(100);
    }
}
```

Chaque nom de test est une **phrase qui décrit une règle métier**. Quand un test échoue en CI, son nom suffit à comprendre ce qui est cassé. Remarque aussi les deux méthodes privées `newOrder()` et `ticketType()` : elles évitent la répétition, et chaque test ne montre que ce qui le concerne.

`api/tests/Unit/Entity/TicketTypeTest.php` utilise un **data provider**, une méthode qui fournit plusieurs jeux de données à un même test :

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
        yield 'cancelled event' => [EventStatus::Cancelled, null, null, '2026-07-01 20:00', false];
        yield 'sales not open yet' => [EventStatus::Published, '2026-06-02 10:00', null, '2026-07-01 20:00', false];
        yield 'inside the window' => [EventStatus::Published, '2026-05-01 10:00', '2026-06-30 23:59', '2026-07-01 20:00', true];
        yield 'sales closed' => [EventStatus::Published, null, '2026-06-01 11:59', '2026-07-01 20:00', false];
        yield 'event already started' => [EventStatus::Published, null, null, '2026-06-01 11:00', false];
    }

    #[DataProvider('saleWindows')]
    public function testIsOnSale(EventStatus $status, ?string $salesStart, ?string $salesEnd, string $eventStart, bool $expected): void
    {
        $event = (new Event())->setStartsAt(new \DateTimeImmutable($eventStart));
        $event->setStatus($status);

        $ticketType = (new TicketType())
            ->setEvent($event)
            ->setSalesStartAt(null === $salesStart ? null : new \DateTimeImmutable($salesStart))
            ->setSalesEndAt(null === $salesEnd ? null : new \DateTimeImmutable($salesEnd));

        self::assertSame($expected, $ticketType->isOnSale(new \DateTimeImmutable(self::NOW)));
    }

    public function testRemainingNeverGoesNegative(): void
    {
        // ... quota 10 → 10 restantes ; quota 0 → 0 restante, épuisé
    }
}
```

C'est ici que le choix de passer `$now` en paramètre paie : la date « maintenant » est **fixée** (`2026-06-01 12:00`), le test donnera le même résultat dans dix ans. Chaque `yield` a une clé lisible : en cas d'échec, PHPUnit affiche `with data set "sales closed"`.

Ici, le test appelle `setStatus()` directement : c'est un test unitaire qui prépare un état, pas du code applicatif. La règle « passer par le workflow » s'applique au code de production.

`api/tests/Unit/Entity/TicketAndPromoCodeTest.php` vérifie le scan unique d'un billet et l'utilisabilité d'un code promo :

```php
    public function testTicketCanBeScannedOnlyOnce(): void
    {
        $customer = (new User())->setEmail('a@b.fr')->setFirstName('Lova')->setLastName('Rasoa');
        $order = new Order($customer, new Event(), 'FT-TEST0001', new \DateTimeImmutable('+15 minutes'));
        $item = $order->addItem((new TicketType())->setName('Standard')->setPriceCents(1000), 1);
        $item->issueTickets();
        $ticket = $order->getTickets()[0];
        $staff = (new User())->setEmail('staff@b.fr');

        self::assertSame('Lova Rasoa', $ticket->getHolderName());
        self::assertMatchesRegularExpression('/^[0-9A-F]{20}$/', $ticket->getCode());

        $ticket->markUsed($staff, new \DateTimeImmutable('2026-06-01 20:05'));
        self::assertSame(TicketStatus::Used, $ticket->getStatus());
        self::assertSame($staff, $ticket->getScannedBy());

        $this->expectException(\LogicException::class);
        $ticket->markUsed($staff, new \DateTimeImmutable('2026-06-01 20:06'));
    }

    public function testPromoCodeUsability(): void
    {
        $now = new \DateTimeImmutable('2026-06-01 12:00');
        $promo = (new PromoCode())->setCode(' summer-26 ')->setPercentOff(20);

        self::assertSame('SUMMER-26', $promo->getCode());
        self::assertTrue($promo->isUsable($now));

        self::assertFalse((clone $promo)->setActive(false)->isUsable($now));
        self::assertFalse((clone $promo)->setExpiresAt(new \DateTimeImmutable('2026-05-31'))->isUsable($now));
        self::assertTrue((clone $promo)->setMaxUses(1)->isUsable($now), 'usedCount 0 < maxUses 1');
    }
```

L'astuce `(clone $promo)->...` fait varier un seul paramètre à la fois à partir d'un même objet de base : chaque assertion teste une seule raison d'être inutilisable.

### 13.4 Les tests d'intégration

`api/tests/Integration/Repository/TicketTypeRepositoryTest.php` :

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

        self::assertTrue($repository->reserve($ticketType, 2));
        self::assertTrue($ticketType->isSoldOut());
    }

    public function testReleaseGivesSeatsBack(): void
    {
        $ticketType = TicketTypeFactory::createOne(['quota' => 5]);
        $repository = self::getContainer()->get(TicketTypeRepository::class);

        $repository->reserve($ticketType, 4);
        $repository->release($ticketType, 4);

        self::assertSame(0, $ticketType->getSold());
    }

    public function testDatabaseRejectsOversellingEvenWithoutTheRepository(): void
    {
        $ticketType = TicketTypeFactory::createOne(['quota' => 5]);
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $this->expectException(DriverException::class); // CHECK constraint chk_ticket_types_stock

        $connection->executeStatement('UPDATE ticket_types SET sold = 6 WHERE id = ?', [$ticketType->getId()->toRfc4122()]);
    }

    public function testPromoCodeConsumptionRespectsMaxUses(): void
    {
        $promo = PromoCodeFactory::createOne(['maxUses' => 1]);
        $repository = self::getContainer()->get(PromoCodeRepository::class);

        self::assertTrue($repository->consume($promo));
        self::assertFalse($repository->consume($promo));
        self::assertSame(1, $promo->getUsedCount());

        $repository->release($promo);
        self::assertSame(0, $promo->getUsedCount());
    }
}
```

Le troisième test est le plus intéressant : il **contourne volontairement** le repository et l'ORM, en envoyant du SQL brut via la connexion DBAL. Il prouve que, même si un développeur écrit un jour du code fautif, la base refuse la survente. `DriverException` est la classe parente des erreurs SQL de Doctrine, dont la violation de contrainte CHECK.

> [!ASTUCE]
> `$ticketType` est ici un objet `TicketType` normal : depuis Foundry 2, `createOne()` renvoie l'entité elle-même (un *proxy* transparent), que tu peux passer directement à `reserve()`.

`api/tests/Integration/WorkflowAndSlugTest.php` vérifie les machines à états et le slug :

```php
final class WorkflowAndSlugTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testPublishingAnEventSetsPublishedAt(): void
    {
        $event = EventFactory::createOne();
        $workflow = $this->workflow('event_publishing');

        self::assertSame(['publish', 'cancel'], array_map(static fn ($t) => $t->getName(), $workflow->getEnabledTransitions($event)));

        $workflow->apply($event, 'publish');

        self::assertSame(EventStatus::Published, $event->getStatus());
        self::assertNotNull($event->getPublishedAt());
    }

    public function testADraftEventCannotBeCompleted(): void
    {
        $event = EventFactory::createOne();

        $this->expectException(NotEnabledTransitionException::class);

        $this->workflow('event_publishing')->apply($event, 'complete');
    }

    public function testAPendingOrderCannotBeRefunded(): void
    {
        $order = new Order(UserFactory::createOne(), EventFactory::createOne(), 'FT-TEST0001', new \DateTimeImmutable('+15 minutes'));
        $workflow = $this->workflow('order');

        self::assertFalse($workflow->can($order, 'refund'));

        $workflow->apply($order, 'pay');
        self::assertSame(OrderStatus::Paid, $order->getStatus());
        self::assertTrue($workflow->can($order, 'refund'));
        self::assertFalse($workflow->can($order, 'expire'), 'a paid order never expires');
    }

    public function testSlugsAreUniqueAndReadable(): void
    {
        $first = EventFactory::createOne(['title' => 'Jazz & Blues à Lyon']);
        $second = EventFactory::createOne(['title' => 'Jazz & Blues à Lyon']);

        self::assertSame('jazz-blues-a-lyon', $first->getSlug());
        self::assertSame('jazz-blues-a-lyon-2', $second->getSlug());
    }

    private function workflow(string $name): WorkflowInterface
    {
        $workflow = self::getContainer()->get('state_machine.'.$name);
        \assert($workflow instanceof WorkflowInterface);

        return $workflow;
    }
}
```

On récupère le workflow par son **identifiant de service** (`state_machine.order`) depuis le conteneur de test. En test, le conteneur rend accessibles même les services privés.

### 13.5 Lancer les tests

Prépare la base de test (une seule fois, puis à chaque nouvelle migration) :

```bash
docker compose exec -e APP_ENV=test php bin/console doctrine:database:create --if-not-exists
docker compose exec -e APP_ENV=test php bin/console doctrine:migrations:migrate --no-interaction
```

Puis lance la suite :

```bash
docker compose exec php bin/phpunit
```

**Point de contrôle** — résultat attendu :

```text
PHPUnit 12.x by Sebastian Bergmann and contributors.

.......................                                           23 / 23 (100%)

Time: 00:01.234, Memory: 48.00 MB

OK (23 tests, 58 assertions)
```

Le compte : 5 tests dans `OrderTest`, 8 dans `TicketTypeTest` (7 jeux de données + 1), 2 dans `TicketAndPromoCodeTest`, 4 dans `TicketTypeRepositoryTest` et 4 dans `WorkflowAndSlugTest`. Le nombre d'assertions et le temps peuvent légèrement varier.

> [!ATTENTION]
> Erreurs fréquentes :
> - `SQLSTATE[08006] ... database "app_test" does not exist` : tu as oublié la création de la base de test ci-dessus.
> - `Foundry is not yet booted` : l'extension `FoundryExtension` manque dans `phpunit.dist.xml`, ou le test oublie `use Factories;`.
> - Le test de slug renvoie `jazz-blues-a-lyon-3` : des données d'un test précédent n'ont pas été annulées. Vérifie que l'extension DAMA est bien déclarée **avant** Foundry dans `phpunit.dist.xml`.
> - `Unable to find the workflow "state_machine.order"` / `ServiceNotFoundException` : le fichier `workflow.yaml` n'est pas chargé (faute d'indentation YAML ?). Vérifie avec `docker compose exec php bin/console debug:container state_machine`.

Termine par les outils qualité installés au Module 1 :

```bash
docker compose exec php vendor/bin/phpstan analyse
docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff
```

PHPStan niveau 8 doit répondre `[OK] No errors`. S'il se plaint de `getResult()` qui renvoie `mixed`, ajoute le commentaire `/** @var list<...> */` comme dans nos repositories.

Quand tout est vert, compare ton travail avec la référence (`git show 016fb7a --stat` dans `D:\Projects\fety`) et commite dans `fety-tuto` :

```bash
git add -A
git commit -m "feat api: domain model, workflows and oversell-safe stock"
```

## Ce qu'un recruteur peut te demander

**1. Pourquoi des UUID v7 plutôt que des entiers auto-incrémentés ?**
Les UUID ne sont pas devinables (pas d'énumération des ressources), l'objet a son identité avant l'insertion en base, et la v7 est ordonnée dans le temps, ce qui évite la fragmentation d'index des UUID v4 aléatoires.

**2. Comment empêches-tu la survente de billets ?**
Par un `UPDATE ... SET sold = sold + :q WHERE id = :id AND sold + :q <= quota` : vérification et écriture dans la même instruction atomique, sérialisée par le verrou de ligne de PostgreSQL. Le nombre de lignes affectées dit si la réservation a réussi. En dernier rempart, une contrainte `CHECK (sold <= quota)`.

**3. Pourquoi pas un simple `if` en PHP avant le `flush()` ?**
C'est un read-modify-write : entre la lecture et l'écriture, une autre requête peut lire la même valeur. Sous charge, deux clients obtiennent la dernière place.

**4. À quoi sert le composant Workflow et pourquoi `state_machine` ?**
Il centralise les états et transitions autorisés d'un objet, refuse les transitions invalides et émet des événements pour brancher guards et effets de bord. `state_machine` car une commande n'est que dans un seul état à la fois.

**5. Pourquoi des contraintes CHECK alors que tu valides déjà en PHP ?**
Parce que PHP n'est pas le seul chemin vers la base : SQL manuel, scripts, requêtes DQL brutes. La base est le dernier rempart des invariants critiques.

**6. Pourquoi stocker des montants en centimes entiers ?**
Les `float` ne représentent pas exactement les décimaux (`0.1 + 0.2 != 0.3`). Les entiers sont exacts ; on arrondit explicitement (vers le bas pour une remise).

**7. Pourquoi copier le prix dans `OrderItem` ?**
Pour figer le prix et le libellé au moment de l'achat : une modification ultérieure du tarif ne doit pas changer une commande passée (exigence légale et comptable).

**8. Comment gères-tu les fuseaux horaires ?**
Toutes les dates sont stockées en UTC via un type Doctrine personnalisé ; chaque événement porte son fuseau IANA pour l'affichage.

## Résumé du module

- Le **modèle de domaine** traduit le métier : 9 entités, dont `RefreshToken` préparée pour le Module 3.
- Chaque invariant est protégé **au plus près des données** : méthodes d'entité (`markUsed()`, `recalculate()`), absence de setters dangereux (`sold`, `usedCount`, totaux), machine à états, `UPDATE` atomique, contraintes `CHECK`.
- Les identifiants sont des **UUID v7** générés en PHP ; les statuts sont des **enums** adossés.
- Le composant **Workflow** (`state_machine`) décrit les cycles de vie `event_publishing` et `order` ; on applique une transition avec `apply()`, jamais avec `setStatus()`.
- `TicketTypeRepository::reserve()` / `release()` et `PromoCodeRepository::consume()` / `release()` modifient les compteurs en **une seule instruction SQL**, puis `refresh()` l'entité.
- Les dates sont stockées en **UTC** grâce à `UtcDateTimeImmutableType`.
- Un **entity listener** génère des slugs uniques et stables.
- **Foundry** fabrique les données (factories + `DemoStory`), **DAMA** isole chaque test dans une transaction annulée.
- Les méthodes qui dépendent du temps reçoivent **`$now`** en paramètre : elles deviennent testables.
- Point de contrôle final : `bin/phpunit` → `OK (23 tests)`.

## Mémo des commandes

| Commande | Rôle |
|---|---|
| `docker compose exec php bin/console doctrine:mapping:info` | lister les entités mappées et détecter les erreurs |
| `docker compose exec php bin/console doctrine:migrations:diff` | générer une migration depuis le mapping |
| `docker compose exec php bin/console doctrine:migrations:migrate --no-interaction` | appliquer les migrations |
| `docker compose exec php bin/console doctrine:schema:validate` | vérifier mapping et synchro du schéma |
| `docker compose exec php bin/console doctrine:fixtures:load --no-interaction` | vider la base et charger `DemoStory` |
| `docker compose exec php bin/console dbal:run-sql "SELECT ..."` | lancer une requête SQL rapide |
| `docker compose exec php bin/console workflow:dump order` | dessiner une machine à états (format dot) |
| `docker compose exec php bin/console debug:container state_machine` | trouver les services de workflow |
| `docker compose exec php bin/console make:factory` | générer une factory Foundry |
| `docker compose exec -e APP_ENV=test php bin/console doctrine:migrations:migrate -n` | migrer la base de test |
| `docker compose exec php bin/phpunit` | lancer les tests |
| `docker compose exec php bin/phpunit --filter TicketTypeRepositoryTest` | lancer une seule classe de tests |

## Exercices

Pour chaque exercice, crée une branche dans `fety-tuto` : `git switch -c exo/2-1` (puis `exo/2-2`, etc.) à partir de ta branche `etape-02-modele`.

### Exercice 2.1 — Lire le schéma réel ⭐

**Objectif** : relier les attributs Doctrine aux objets SQL générés.

**Consignes** :
1. Ouvre ta migration initiale.
2. Pour la table `orders`, liste tous les index et précise d'où vient chacun (attribut d'entité ou `unique: true`).
3. Pour chaque clé étrangère de `tickets`, note son comportement à la suppression (`CASCADE`, `SET NULL` ou rien) et explique le choix métier en une phrase.

**Vérification** : tu dois trouver 6 index sur `orders` et 3 clés étrangères sur `tickets`.

### Exercice 2.2 — Un nouveau cas d'enum ⭐

**Objectif** : ajouter une catégorie d'événement et constater l'aide du typage.

**Consignes** :
1. Ajoute `case Cinema = 'cinema';` à `EventCategory`, sans toucher `label()`.
2. Lance PHPStan. Observe le message.
3. Complète `label()` avec le libellé « Cinéma ».
4. Écris un petit test unitaire `EventCategoryTest` qui vérifie que **chaque** cas de l'enum a un libellé non vide.

**Indice** : `EventCategory::cases()` renvoie la liste des cas.

**Vérification** : PHPStan est vert, le nouveau test passe. Faut-il une migration ? Justifie.

### Exercice 2.3 — Prouver la survente naïve ⭐⭐

**Objectif** : constater par un test qu'un read-modify-write est dangereux même sans concurrence réelle.

**Consignes** :
1. Dans `TicketTypeRepositoryTest`, écris un test `testStaleEntityWouldOversell` : crée un `TicketType` de quota 5 ; récupère deux fois **la même ligne** dans deux EntityManager différents (simule deux requêtes) ; dans chacun, lis `sold`, ajoute 3 « à la main » via SQL brut `UPDATE ticket_types SET sold = :valeurLue + 3`.
2. Observe ce que fait la contrainte CHECK.
3. Écris ensuite la même séquence avec deux appels à `reserve($ticketType, 3)` et montre que le second renvoie `false`.

**Indice** : un second EntityManager s'obtient avec `self::getContainer()->get('doctrine')->resetManager()` ou, plus simplement, en relisant la valeur avec `$connection->fetchOne('SELECT sold FROM ticket_types WHERE id = ?', [...])` deux fois **avant** d'écrire.

**Vérification** : la version naïve écrit `sold = 3` deux fois (et « perd » 3 places vendues) ; la version `reserve()` refuse la seconde réservation.

### Exercice 2.4 — Une contrainte CHECK de plus ⭐⭐

**Objectif** : écrire une migration manuelle propre.

**Consignes** :
1. Règle métier : `max_per_order` doit être entre 1 et 20, et `quota` strictement positif.
2. Génère une migration vide : `docker compose exec php bin/console doctrine:migrations:generate`.
3. Écris `up()` **et** `down()`, avec des noms de contraintes explicites.
4. Ajoute un test d'intégration qui prouve que `UPDATE ticket_types SET max_per_order = 0` échoue.

**Vérification** : `doctrine:migrations:migrate` puis `migrate prev` puis `migrate` fonctionnent sans erreur ; le test passe.

### Exercice 2.5 — Une transition de plus : remettre en brouillon ⭐⭐

**Objectif** : faire évoluer une machine à états.

**Consignes** :
1. Un organisateur veut pouvoir « dépublier » un événement publié (retour en brouillon) **tant qu'aucun billet n'a été vendu**. Ajoute la transition `unpublish` (published → draft) dans `workflow.yaml`.
2. Ajoute un test d'intégration qui vérifie qu'on peut publier, dépublier, puis republier, et que `publishedAt` n'est **pas** modifié à la republication.
3. Réfléchis : la condition « aucun billet vendu » peut-elle s'écrire dans le YAML ? Où la placerais-tu ? (Rédige la réponse, sans l'implémenter.)

**Vérification** : `workflow:dump event_publishing` montre la nouvelle flèche ; le test passe.

### Exercice 2.6 — Une factory d'état « complet » ⭐

**Objectif** : enrichir une factory Foundry.

**Consignes** :
1. Ajoute à `TicketTypeFactory` un état `soldOut()`.
2. Problème : il n'y a pas de `setSold()`. Trouve une solution qui **ne** rajoute **pas** de setter public à l'entité.
3. Utilise l'état dans un test : `reserve($ticketType, 1)` doit renvoyer `false`.

**Indice** : Foundry sait écrire dans une propriété privée si tu le lui demandes (`Instantiator`/`alwaysForce`), ou tu peux appeler le repository dans un `afterPersist()`.

**Vérification** : ton test passe et `TicketType` n'a toujours pas de `setSold()`.

### Exercice 2.7 — Le code promo expiré ne s'applique pas ⭐⭐

**Objectif** : protéger un invariant dans l'entité.

**Consignes** :
1. Aujourd'hui, `Order::applyPromoCode()` accepte n'importe quel code, même inactif ou expiré. Modifie la méthode pour qu'elle reçoive `\DateTimeImmutable $now` et lève une `\DomainException` si le code n'est pas utilisable **ou** n'appartient pas au même événement que la commande.
2. Adapte les tests existants et ajoute deux tests unitaires pour les nouveaux refus.

**Vérification** : `bin/phpunit` vert ; les nouveaux tests échouent si tu retires tes vérifications.

### Exercice 2.8 — Mini-projet : la liste de favoris ⭐⭐⭐

**Objectif** : concevoir seul une entité complète, de l'idée au test.

**Consignes** :
1. Un client peut mettre un événement en favori, une seule fois par événement. Crée l'entité `Favorite` (UUID v7, `user`, `event`, `createdAt` via le trait).
2. Choisis les comportements de suppression des clés étrangères et justifie-les.
3. Garantis l'unicité `(user_id, event_id)` en base **et** par validation.
4. Écris un repository avec `countForEvent(Event $event): int` et `isFavorite(User $user, Event $event): bool`.
5. Crée `FavoriteFactory`, ajoute quelques favoris dans `DemoStory`.
6. Génère et applique la migration.
7. Écris au moins trois tests d'intégration : comptage, détection, et refus d'un doublon par la base.

**Vérification** : `doctrine:schema:validate` OK ; `bin/phpunit` vert ; `doctrine:fixtures:load` fonctionne.

## Corrigés

### Corrigé 2.1

Index de `orders` dans la migration :

| Index | Origine |
|---|---|
| `UNIQ_E52FFDEEAEA34913` sur `reference` | `#[ORM\Column(length: 16, unique: true)]` |
| `UNIQ_E52FFDEEED8A663B` sur `payment_reference` | `#[ORM\Column(..., unique: true, nullable: true)]` |
| `idx_order_status_expires` sur `(status, expires_at)` | `#[ORM\Index(...)]` de la classe |
| `IDX_E52FFDEE9395C3F3` sur `customer_id` | index automatique de la jointure `ManyToOne` |
| `IDX_E52FFDEE71F7E88B` sur `event_id` | idem |
| `IDX_E52FFDEE2FAE4625` sur `promo_code_id` | idem |

Clés étrangères de `tickets` :

- `order_item_id → order_items` **ON DELETE CASCADE** : un billet n'existe pas sans sa ligne de commande.
- `event_id → events` **sans clause** : on refuse de supprimer un événement qui a des billets émis (historique et obligations envers les clients).
- `scanned_by_id → users` **ON DELETE SET NULL** : si le compte du contrôleur est supprimé, le billet reste « utilisé », on perd seulement l'information de qui l'a scanné.

Remarque : PostgreSQL ne crée pas d'index automatiquement sur une clé étrangère ; c'est Doctrine qui les ajoute (`IDX_...`). Ils accélèrent les jointures et les vérifications lors d'une suppression côté parent.

### Corrigé 2.2

Après l'ajout du cas seul, PHPStan signale que le `match` n'est pas exhaustif (message du type `Match expression does not handle remaining value: App\Enum\EventCategory::Cinema`). À l'exécution, `label()` lèverait `\UnhandledMatchError`.

```php
            self::Workshop => 'Atelier',
            self::Cinema => 'Cinéma',
            self::Other => 'Autre',
```

`api/tests/Unit/Enum/EventCategoryTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\EventCategory;
use PHPUnit\Framework\TestCase;

final class EventCategoryTest extends TestCase
{
    public function testEveryCategoryHasALabel(): void
    {
        foreach (EventCategory::cases() as $category) {
            self::assertNotSame('', $category->label(), $category->value);
        }
    }
}
```

**Pas de migration** : la colonne est un `VARCHAR(20)` ; `'cinema'` (6 caractères) y tient. `doctrine:migrations:diff` répondra `No changes detected`. Attention en revanche si tu **supprimes** ou **renommes** un cas : les lignes existantes contenant l'ancienne valeur feraient planter l'hydratation ; il faudrait une migration de données (`UPDATE events SET category = ... WHERE category = ...`).

### Corrigé 2.3

```php
    public function testStaleReadWouldLoseSales(): void
    {
        $ticketType = TicketTypeFactory::createOne(['quota' => 5]);
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $id = $ticketType->getId()->toRfc4122();

        // Deux "requêtes" lisent la même valeur avant d'écrire.
        $readByA = (int) $connection->fetchOne('SELECT sold FROM ticket_types WHERE id = ?', [$id]);
        $readByB = (int) $connection->fetchOne('SELECT sold FROM ticket_types WHERE id = ?', [$id]);

        $connection->executeStatement('UPDATE ticket_types SET sold = ? WHERE id = ?', [$readByA + 3, $id]);
        $connection->executeStatement('UPDATE ticket_types SET sold = ? WHERE id = ?', [$readByB + 3, $id]);

        // 6 places "vendues", mais le compteur dit 3 : 3 ventes perdues, et la CHECK n'a rien vu.
        self::assertSame(3, (int) $connection->fetchOne('SELECT sold FROM ticket_types WHERE id = ?', [$id]));
    }

    public function testAtomicReserveRefusesTheSecondBuyer(): void
    {
        $ticketType = TicketTypeFactory::createOne(['quota' => 5]);
        $repository = self::getContainer()->get(TicketTypeRepository::class);

        self::assertTrue($repository->reserve($ticketType, 3));
        self::assertFalse($repository->reserve($ticketType, 3));
        self::assertSame(3, $ticketType->getSold());
    }
```

Leçon importante : la contrainte `CHECK (sold <= quota)` **n'a rien détecté** dans la version naïve, car la valeur finale (3) est valide. Le CHECK empêche un compteur absurde, il n'empêche pas une **mise à jour perdue** (*lost update*). Seule l'opération atomique `sold = sold + :q` règle ce problème. Les deux protections sont complémentaires.

### Corrigé 2.4

```bash
docker compose exec php bin/console doctrine:migrations:generate
```

```php
    public function getDescription(): string
    {
        return 'Ticket types: CHECK on max_per_order and quota';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ticket_types ADD CONSTRAINT chk_ticket_types_max_per_order CHECK (max_per_order BETWEEN 1 AND 20)');
        $this->addSql('ALTER TABLE ticket_types ADD CONSTRAINT chk_ticket_types_quota CHECK (quota > 0)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ticket_types DROP CONSTRAINT chk_ticket_types_quota');
        $this->addSql('ALTER TABLE ticket_types DROP CONSTRAINT chk_ticket_types_max_per_order');
    }
```

Test :

```php
    public function testDatabaseRejectsAZeroMaxPerOrder(): void
    {
        $ticketType = TicketTypeFactory::createOne();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();

        $this->expectException(DriverException::class);

        $connection->executeStatement('UPDATE ticket_types SET max_per_order = 0 WHERE id = ?', [$ticketType->getId()->toRfc4122()]);
    }
```

Vérification aller-retour :

```bash
docker compose exec php bin/console doctrine:migrations:migrate -n
docker compose exec php bin/console doctrine:migrations:migrate prev -n
docker compose exec php bin/console doctrine:migrations:migrate -n
```

N'oublie pas d'appliquer aussi la migration à la base de test (`-e APP_ENV=test`). Attention : si des lignes existantes violaient déjà la règle, `ADD CONSTRAINT` échouerait ; il faudrait d'abord corriger les données dans la même migration.

### Corrigé 2.5

Dans `workflow.yaml`, sous `event_publishing.transitions` :

```yaml
                unpublish:
                    from: published
                    to: draft
```

Test :

```php
    public function testAnEventCanBeUnpublishedAndKeepsItsFirstPublicationDate(): void
    {
        $event = EventFactory::createOne();
        $workflow = $this->workflow('event_publishing');

        $workflow->apply($event, 'publish');
        $firstPublication = $event->getPublishedAt();

        $workflow->apply($event, 'unpublish');
        self::assertSame(EventStatus::Draft, $event->getStatus());

        $workflow->apply($event, 'publish');
        self::assertSame($firstPublication, $event->getPublishedAt());
    }
```

`publishedAt` reste inchangé grâce au `??=` de `Event::setStatus()`.

Attention : le test existant `testPublishingAnEventSetsPublishedAt` vérifie la liste exacte des transitions d'un brouillon (`['publish', 'cancel']`) ; elle n'a pas changé, car `unpublish` part de `published`.

La condition « aucun billet vendu » ne s'écrit pas proprement en YAML (une option `guard` avec une expression existe, mais elle ne peut pas interroger facilement la base). La bonne place est un **guard listener** : un service qui écoute `workflow.event_publishing.guard.unpublish` et appelle `$event->setBlocked(true, 'Des billets ont déjà été vendus.')` si la somme des `sold` est positive. C'est exactement la technique du Module 4.

### Corrigé 2.6

Une première idée serait un `afterPersist()` qui appelle `TicketTypeRepository::reserve()` ; elle respecte la règle « le stock ne bouge que par `reserve()` », mais oblige la factory à récupérer le repository Doctrine, ce qui l'alourdit. Plus simple et tout aussi correct : forcer la propriété privée à l'instanciation, puisque Foundry sait écrire dans une propriété sans setter quand on le lui demande. Avec Foundry 2 :

```php
use Zenstruck\Foundry\Object\Instantiator;

    public function soldOut(): self
    {
        return $this
            ->instantiateWith(Instantiator::withConstructor()->alwaysForce())
            ->with(static fn (array $attributes): array => ['sold' => $attributes['quota'] ?? 100, 'quota' => $attributes['quota'] ?? 100]);
    }
```

Variante la plus lisible, qui fonctionne quelle que soit la version : créer puis réserver dans le test lui-même.

```php
    public function testASoldOutTicketTypeRefusesReservations(): void
    {
        $ticketType = TicketTypeFactory::createOne(['quota' => 2]);
        $repository = self::getContainer()->get(TicketTypeRepository::class);
        $repository->reserve($ticketType, 2);

        self::assertTrue($ticketType->isSoldOut());
        self::assertFalse($repository->reserve($ticketType, 1));
    }
```

Choisis la version `alwaysForce()` si tu as besoin de l'état dans beaucoup de tests (catalogue « complet » au Module 4), sinon la dernière : elle passe par le vrai chemin métier. Dans tous les cas, l'entité garde son absence de `setSold()`.

### Corrigé 2.7

```php
    public function applyPromoCode(PromoCode $promoCode, \DateTimeImmutable $now): void
    {
        if ($promoCode->getEvent() !== $this->event) {
            throw new \DomainException('Ce code promo ne concerne pas cet événement.');
        }
        if (!$promoCode->isUsable($now)) {
            throw new \DomainException('Ce code promo n\'est plus valable.');
        }

        $this->promoCode = $promoCode;
        $this->recalculate();
    }
```

Le test existant doit relier le code à l'événement de la commande et passer `$now` :

```php
    public function testPromoCodeDiscountIsRoundedDown(): void
    {
        $order = $this->newOrder();
        $order->addItem($this->ticketType(999), 1);
        $promo = (new PromoCode())->setEvent($order->getEvent())->setCode('TEST')->setPercentOff(15);
        $order->applyPromoCode($promo, new \DateTimeImmutable('2026-06-01'));

        self::assertSame(149, $order->getDiscountCents());
    }

    public function testAnExpiredPromoCodeIsRefused(): void
    {
        $order = $this->newOrder();
        $promo = (new PromoCode())->setEvent($order->getEvent())->setCode('OLD')
            ->setExpiresAt(new \DateTimeImmutable('2026-05-01'));

        $this->expectException(\DomainException::class);
        $order->applyPromoCode($promo, new \DateTimeImmutable('2026-06-01'));
    }

    public function testAPromoCodeOfAnotherEventIsRefused(): void
    {
        $order = $this->newOrder();
        $promo = (new PromoCode())->setEvent(new Event())->setCode('OTHER');

        $this->expectException(\DomainException::class);
        $order->applyPromoCode($promo, new \DateTimeImmutable('2026-06-01'));
    }
```

Remarque : `isUsable()` vérifie `usedCount < maxUses` sur la valeur **en mémoire**. Elle ne remplace pas `PromoCodeRepository::consume()`, qui reste la garantie en concurrence. Le dépôt de référence a gardé `applyPromoCode()` simple et fait ces vérifications dans le service de commande du Module 5 : les deux approches se défendent, l'important est qu'elles existent quelque part de **non contournable**.

### Corrigé 2.8

`api/src/Entity/Favorite.php` :

```php
<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Trait\TimestampableTrait;
use App\Repository\FavoriteRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: FavoriteRepository::class)]
#[ORM\Table(name: 'favorites')]
#[ORM\UniqueConstraint(name: 'uniq_favorite_user_event', columns: ['user_id', 'event_id'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['user', 'event'], message: 'Cet événement est déjà dans tes favoris.')]
class Favorite
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    public function __construct(User $user, Event $event)
    {
        $this->id = Uuid::v7();
        $this->user = $user;
        $this->event = $event;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }
}
```

Justification des `CASCADE` : un favori n'a aucune valeur historique ; si le compte ou l'événement disparaît, le favori n'a plus de sens. Contrairement aux commandes, on ne veut pas bloquer la suppression.

`api/src/Repository/FavoriteRepository.php` :

```php
/**
 * @extends ServiceEntityRepository<Favorite>
 */
class FavoriteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Favorite::class);
    }

    public function countForEvent(Event $event): int
    {
        return $this->count(['event' => $event]);
    }

    public function isFavorite(User $user, Event $event): bool
    {
        return null !== $this->findOneBy(['user' => $user, 'event' => $event]);
    }
}
```

`api/src/Factory/FavoriteFactory.php` — comme `Favorite` a un constructeur à arguments, Foundry les remplit à partir des attributs du même nom :

```php
/**
 * @extends PersistentObjectFactory<Favorite>
 */
final class FavoriteFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Favorite::class;
    }

    protected function defaults(): array
    {
        return [
            'user' => UserFactory::new(),
            'event' => EventFactory::new()->published(),
        ];
    }
}
```

Dans `DemoStory::build()`, à la fin :

```php
        FavoriteFactory::createOne(['user' => $customer, 'event' => EventFactory::find(['title' => 'Jazz au Hangar'])]);
        FavoriteFactory::createOne(['user' => $customer, 'event' => EventFactory::find(['title' => 'Nuit Salegy & Afro-House'])]);
```

Migration :

```bash
docker compose exec php bin/console doctrine:migrations:diff
docker compose exec php bin/console doctrine:migrations:migrate -n
docker compose exec -e APP_ENV=test php bin/console doctrine:migrations:migrate -n
```

Tests, `api/tests/Integration/Repository/FavoriteRepositoryTest.php` :

```php
final class FavoriteRepositoryTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testCountAndDetection(): void
    {
        $event = EventFactory::createOne();
        $lova = UserFactory::createOne();
        FavoriteFactory::createOne(['user' => $lova, 'event' => $event]);
        FavoriteFactory::createOne(['event' => $event]);
        $repository = self::getContainer()->get(FavoriteRepository::class);

        self::assertSame(2, $repository->countForEvent($event));
        self::assertTrue($repository->isFavorite($lova, $event));
        self::assertFalse($repository->isFavorite(UserFactory::createOne(), $event));
    }

    public function testTheDatabaseRefusesADuplicate(): void
    {
        $favorite = FavoriteFactory::createOne();

        $this->expectException(UniqueConstraintViolationException::class);

        FavoriteFactory::createOne(['user' => $favorite->getUser(), 'event' => $favorite->getEvent()]);
    }

    public function testDeletingTheEventDeletesItsFavorites(): void
    {
        $favorite = FavoriteFactory::createOne();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $eventId = $favorite->getEvent()->getId()->toRfc4122();

        $connection->executeStatement('DELETE FROM events WHERE id = ?', [$eventId]);

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM favorites WHERE event_id = ?', [$eventId]));
    }
}
```

`UniqueConstraintViolationException` vient de `Doctrine\DBAL\Exception`. Le dernier test supprime un événement **sans billet** : les catégories (`CASCADE`) et les favoris (`CASCADE`) partent avec lui. Pour aller plus loin, exposer les favoris en API (`POST /api/me/favorites`) sera un bon exercice après le Module 4.
