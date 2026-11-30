# Module 4 — Catalogue & back-office organisateur

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - transformer une entité Doctrine en ressource API Platform riche : plusieurs opérations, URI personnalisées, opérations « métier » (`/publish`, `/cancel`) ;
> - contrôler précisément ce que l'API montre et accepte grâce aux **groupes de sérialisation** ;
> - écrire des filtres de recherche modernes avec `QueryParameter` (FreeText, Or, Partial, Exact, Comparison, Sort) ;
> - protéger chaque objet avec des **voters** (« seul l'organisateur propriétaire peut modifier ») ;
> - cacher des lignes entières avec des **extensions Doctrine** (un brouillon renvoie 404, pas 403) ;
> - affecter le propriétaire côté serveur avec un **processor** qui décore le processor Doctrine ;
> - piloter un workflow Symfony depuis l'API, avec des **guard listeners** qui renvoient toutes les erreurs d'un coup ;
> - écrire une **contrainte de validation personnalisée** ;
> - repérer et éviter le problème **N+1**.
>
> **Prérequis** : Modules 1, 2, 3 (+ Tome 1 Modules API Platform, sécurité et tests). **Durée estimée** : 8 à 10 heures. **Commit de référence** : `39d0fd7`.

## 1. Pourquoi cette étape ?

Au Module 2, tu as construit le **modèle de domaine** : `Event`, `TicketType`, `Venue`, `PromoCode`… Ce sont de simples entités Doctrine. Au Module 3, tu as ajouté l'authentification : l'API sait maintenant *qui* parle. Mais aucune de ces entités n'est encore exposée. Un visiteur ne peut pas voir le catalogue, un organisateur ne peut pas créer son concert.

Ce module ouvre deux portes :

1. **Le catalogue public** : n'importe qui (même non connecté) liste les événements publiés et à venir, cherche « jazz », filtre par ville, trie par date, ouvre la page d'un événement.
2. **Le back-office organisateur** : un organisateur crée ses salles, ses événements (en brouillon), ses types de billets, ses codes promo, puis publie ou annule.

Ça paraît simple : « on met `#[ApiResource]` sur les entités et c'est fini ». C'est exactement ce que ferait un débutant. Voyons ce qui casserait.

| Approche naïve | Ce qui se passe en production |
|---|---|
| `#[ApiResource]` sans groupes | L'API renvoie **tout** : l'e-mail de l'organisateur, le nombre de billets vendus (secret commercial), le mot de passe haché si une relation pointe vers `User`… |
| Pas de groupes d'écriture | Un client envoie `"status": "published"` ou `"sold": 0` dans son JSON et contourne toutes les règles métier. |
| `"organizer": "/api/users/42"` accepté dans le corps | Un organisateur crée un événement **au nom d'un autre**. |
| Sécurité seulement par rôle (`ROLE_ORGANIZER`) | L'organisateur A modifie le concert de l'organisateur B : ils ont tous les deux le rôle. |
| Le catalogue liste toutes les lignes de `events` | Les brouillons (pas encore annoncés) et les événements passés apparaissent au public. |
| Un brouillon d'un autre renvoie 403 | 403 dit « ça existe, mais pas pour toi » : on révèle l'existence d'un projet secret. |
| Le statut modifié par `PATCH` | On publie un événement sans billet, ou on « dépublie » un événement déjà vendu. |
| Les quotas vérifiés nulle part | 1 500 billets pour une salle de 350 places. |
| Dates stockées « comme reçues » | Un concert à 20 h à Tana (`+03:00`) devient 20 h UTC, soit 23 h à Tana. |

Chacune de ces lignes est un vrai bug, souvent une faille de sécurité. Ce module les traite une par une, avec l'outil Symfony ou API Platform le plus adapté. Tu vas voir que le bon outil n'est pas toujours le même :

```text
   Question posée                         Outil                       Réponse si non
  ─────────────────────────────────────  ──────────────────────────  ────────────────
   Quels champs montrer / accepter ?      Groupes de sérialisation    (champ absent)
   Quelles lignes la requête voit ?       Extension Doctrine          404 / liste vide
   Ai-je le droit sur CET objet ?         Voter                       403
   Les données sont-elles cohérentes ?    Contrainte de validation    422
   La transition est-elle permise ?       Workflow + guard listener   422
   Qui est le propriétaire ?              Processor                   (imposé)
```

Garde ce tableau en tête : en entretien, savoir dire *pourquoi* on met une règle dans un voter plutôt que dans une extension est une vraie marque de séniorité.

> [!NOTE]
> Le code de ce module correspond au commit `39d0fd7` (« feat api: event catalog, organizer back-office and access rules »). Pour voir la liste des fichiers touchés :
>
> ```bash
> git show 39d0fd7 --stat
> ```
>
> Et pour voir l'état complet du dépôt à cette étape : `git switch --detach 39d0fd7` (reviens ensuite avec `git switch main`).

### 1.1 Les endpoints que tu vas construire

Voici, tirée de `api/README.md`, la carte de ce que tu auras à la fin :

| Endpoint | Qui |
|---|---|
| `GET /api/events` | Public : publiés, à venir |
| `GET /api/events/{id}` | Public (brouillon : 404 sauf organisateur/admin) |
| `POST/PATCH/DELETE /api/events…` | Organisateur propriétaire (DELETE : brouillons) |
| `POST /api/events/{id}/publish` | Workflow + règles (billets, capacité, date) |
| `POST /api/events/{id}/cancel` | Workflow, raison obligatoire |
| `GET /api/organizer/events[/{id}]` | Ses événements, tous statuts, avec ventes |
| `POST/PATCH/DELETE /api/ticket_types…` | Quotas ≤ capacité de la salle, quota ≥ vendus |
| `/api/promo_codes` | Organisateur, ses événements uniquement |
| `/api/venues` | Lecture publique, écriture par le créateur |

Filtres du catalogue : `q` (titre, salle, ville), `category`, `city`, `slug`, `startsAt[gte|lte|between]`, `order[startsAt|title|publishedAt]`, `page`, `itemsPerPage`.

### 1.2 L'ordre de construction

On avance du plus « fondation » au plus « métier » :

1. préparer le terrain (dépendances, dates en UTC, coordonnées GPS) ;
2. exposer `Event` avec ses groupes de sérialisation ;
3. ajouter les filtres du catalogue ;
4. exposer `Venue`, `TicketType`, `PromoCode` ;
5. imposer le propriétaire (processor) ;
6. écrire les voters ;
7. écrire les extensions Doctrine (visibilité) ;
8. brancher le workflow (publier / annuler) et ses règles ;
9. écrire la contrainte de capacité ;
10. vérifier le nombre de requêtes SQL (N+1) ;
11. tester tout ça.

Dans ton dépôt `fety-tuto`, crée une branche pour l'étape :

```bash
cd D:\Projects\fety-tuto
git switch -c etape-4-catalogue
```

## 2. Préparer le terrain

### 2.1 Deux composants Symfony en plus

Le commit ajoute deux paquets dans `api/composer.json` :

- **symfony/clock** : une horloge injectable (`ClockInterface`). Au lieu d'appeler `new \DateTimeImmutable()` partout, on demande « l'heure » à un service. En test, on peut **figer le temps** (« nous sommes le 1er décembre à 10 h ») : indispensable pour tester « un événement déjà commencé ne peut pas être publié ».
- **symfony/intl** : les données internationales (liste des pays, des devises). Les contraintes `#[Assert\Country]` et `#[Assert\Currency]` en ont besoin.

```bash
cd api
docker compose exec php composer require symfony/clock:8.1.* symfony/intl:8.1.*
```

Résultat attendu (fin de sortie) :

```text
./composer.json has been updated
...
  - Installing symfony/intl (v8.1.x)
  - Installing symfony/clock (v8.1.x)
...
No security vulnerability advisories found.
```

> [!ATTENTION]
> Si tu vois `The "Symfony\Component\Validator\Constraints\Country" constraint requires the Intl component`, c'est que `symfony/intl` n'est pas installé dans **le conteneur**. Lancer `composer require` sur ton Windows (hors Docker) installe les paquets dans un `vendor/` que le conteneur ne voit pas : rappelle-toi, au Module 1, on a mis `vendor/` dans un **volume nommé** pour les performances.

### 2.2 Toutes les dates en UTC : un type Doctrine personnalisé

Voici un piège sournois. PostgreSQL a deux types de date : `TIMESTAMP WITH TIME ZONE` et `TIMESTAMP WITHOUT TIME ZONE`. Doctrine utilise par défaut le second pour `datetime_immutable`. Ce type stocke « 2026-12-20 20:00:00 », **sans fuseau**.

Imagine un organisateur de Tana qui envoie `2026-12-20T20:00:00+03:00`. Doctrine formate la date avec `Y-m-d H:i:s` : le décalage `+03:00` est **jeté**. En base : `20:00:00`. À la relecture, PHP l'interprète dans le fuseau du serveur (UTC dans notre conteneur) : 20 h UTC, soit **23 h à Tana**. Les spectateurs arrivent trois heures en retard.

La solution professionnelle : **tout stocker en UTC**, et laisser l'affichage dans le fuseau local au front (chaque `Event` porte son propre fuseau IANA, par exemple `Indian/Antananarivo`).

Un **type Doctrine** est une classe qui convertit une valeur PHP en valeur SQL (`convertToDatabaseValue`) et inversement (`convertToPHPValue`). On peut remplacer un type existant par le nôtre. Crée `api/src/Doctrine/Type/UtcDateTimeImmutableType.php` :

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

Lis-le en trois temps :

- **À l'écriture** : si c'est une date, on la convertit en UTC (`setTimezone`) *avant* que le parent la formate. `20:00+03:00` devient `17:00 UTC`, et c'est `17:00:00` qui part en base. L'instant est conservé.
- **À la lecture** : on crée la date en précisant explicitement le fuseau `UTC`. On ne dépend plus du fuseau par défaut du serveur.
- **`self::$utc ??= …`** : petite optimisation, on ne crée l'objet `DateTimeZone` qu'une fois (l'opérateur `??=` affecte seulement si la valeur est `null`).

Puis on dit à Doctrine d'utiliser cette classe à la place du type standard, dans `api/config/packages/doctrine.yaml` :

```yaml
doctrine:
    dbal:
        # ...
        profiling_collect_backtrace: '%kernel.debug%'

        # All dates are stored in UTC, whatever offset the client sent.
        types:
            datetime_immutable: App\Doctrine\Type\UtcDateTimeImmutableType
```

Comme on **remplace** le type `datetime_immutable` (même nom), toutes les colonnes déjà déclarées `Types::DATETIME_IMMUTABLE` en profitent sans rien changer aux entités. Aucune migration n'est nécessaire : la colonne SQL reste la même, seule la conversion PHP change.

> [!ANALOGIE]
> C'est comme une banque qui tient tous ses comptes en ariary, même si un client dépose des euros. La conversion se fait au guichet (le type Doctrine), le coffre ne contient qu'une seule monnaie. À l'affichage, chacun reconvertit dans la sienne (le front, avec le fuseau de l'événement).

Le test `testDatesAreStoredInUtc` (on le verra en section 12) envoie `20:00+03:00` et vérifie que l'API renvoie `17:00+00:00`.

### 2.3 Les coordonnées GPS en `float`

Au Module 2, `Venue::$latitude` était un `DECIMAL(9,6)`, que Doctrine représente en PHP par une **chaîne** (`'48.835800'`), pour ne pas perdre de précision. Mais en JSON, une API publique doit renvoyer un nombre, pas une chaîne. Et une précision au millionième de degré (≈ 10 cm) est inutile pour placer une salle sur une carte.

Dans `api/src/Entity/Venue.php`, on remplace :

```php
    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: -90, max: 90)]
    #[Groups(['venue:read', 'venue:write', 'event:item'])]
    private ?float $latitude = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: -180, max: 180)]
    #[Groups(['venue:read', 'venue:write', 'event:item'])]
    private ?float $longitude = null;
```

(et les getters/setters passent de `?string` à `?float`). Sans `type:`, Doctrine déduit le type du typage PHP : `float` → `DOUBLE PRECISION`. Génère la migration :

```bash
docker compose exec php bin/console doctrine:migrations:diff
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
```

Le dépôt de référence contient `api/migrations/Version20261123164902.php` :

```php
    public function getDescription(): string
    {
        return 'Venue coordinates stored as double precision';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE venues ALTER latitude TYPE DOUBLE PRECISION');
        $this->addSql('ALTER TABLE venues ALTER longitude TYPE DOUBLE PRECISION');
    }
```

Pense aussi à `api/src/Story/DemoStory.php` : les fixtures passaient `'latitude' => '48.835800'` (chaîne). Avec `declare(strict_types=1)`, il faut maintenant `'latitude' => 48.835800` (nombre), sinon Foundry lève une `TypeError`.

> [!ASTUCE]
> Donne toujours une description à une migration (`getDescription()`). Dans `doctrine:migrations:status` ou `doctrine:migrations:list`, c'est elle qui te dit en une ligne à quoi sert chaque fichier six mois plus tard.

**Point de contrôle** : `docker compose exec php bin/console doctrine:schema:validate` doit afficher `[OK] The mapping files are correct.` et `[OK] The database schema is in sync with the mapping files.`

## 3. Les groupes de sérialisation : choisir ce que l'API montre

### 3.1 Rappel — sérialisation et normalisation

> [!NOTE]
> **Rappel — Tome 1, module API Platform.** Le **Serializer** de Symfony transforme un objet PHP en JSON en deux temps : la **normalisation** (objet → tableau PHP) puis l'**encodage** (tableau → texte JSON). Dans l'autre sens, **dénormalisation** (tableau → objet) après décodage. API Platform utilise ce composant pour chaque réponse et chaque corps de requête. Les **groupes** (`#[Groups([...])]`) sont des étiquettes posées sur les propriétés : on dit au Serializer « normalise seulement les propriétés du groupe X ».

Dans le Tome 1, tu utilisais typiquement deux groupes : `read` et `write`. Pour un vrai catalogue, ce n'est pas assez fin. Fety distingue **quatre** besoins pour un événement, documentés en tête de `api/src/Entity/Event.php` :

```php
/**
 * Serialization groups:
 *  - event:list   fields of the catalog cards
 *  - event:item   + details of the event page
 *  - event:owner  + figures only the organizer sees (quotas, sales)
 *  - event:write  what the organizer may send
 */
```

Pense à l'écran du front :

```text
  ┌───────────── Catalogue (event:list) ─────────────┐
  │ [image]  Jazz à Lyon          à partir de 25 €   │   titre, date, ville,
  │          Sam. 12 déc. · Le Transbordeur          │   prix min., complet ?
  └──────────────────────────────────────────────────┘
  ┌──────── Page événement (event:list + event:item) ┐
  │  + description longue, adresse, GPS,             │
  │  + par billet : description, max par commande,   │
  │    dates d'ouverture des ventes                  │
  └──────────────────────────────────────────────────┘
  ┌──── Back-office (event:list + event:owner [+item]) ┐
  │  + quota et vendus par billet, total vendu,      │
  │    capacité de la salle                          │
  └──────────────────────────────────────────────────┘
```

Les groupes se **cumulent** : la page événement demande `['event:list', 'event:item']`, donc elle a tout ce qu'a la carte, plus les détails. On n'écrit chaque attribut qu'une fois.

### 3.2 Poser les groupes sur `Event`

Voici les propriétés de `api/src/Entity/Event.php` avec leurs groupes (les attributs ORM et de validation viennent du Module 2) :

```php
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['event:list'])]
    private Uuid $id;

    /** Set server-side from the authenticated organizer (AssignOwnerProcessor). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['event:list'])]
    private ?User $organizer = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    #[Groups(['event:list', 'event:write'])]
    private ?Venue $venue = null;

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank]
    #[Assert\Length(min: 3, max: 150)]
    #[Groups(['event:list', 'event:write'])]
    private string $title = '';

    /** Generated from the title on creation (see EventSlugListener). */
    #[ORM\Column(length: 180, unique: true)]
    #[Groups(['event:list'])]
    private string $slug = '';

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 10000)]
    #[Groups(['event:item', 'event:write'])]
    private string $description = '';

    // ... category, startsAt, endsAt, timezone, currency, coverImageUrl :
    //     #[Groups(['event:list', 'event:write'])]

    /** Managed only by the "event_publishing" workflow. */
    #[ORM\Column(length: 20, enumType: EventStatus::class)]
    #[Groups(['event:list'])]
    private EventStatus $status = EventStatus::Draft;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups(['event:item'])]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    #[Groups(['event:list'])]
    private ?string $cancellationReason = null;

    /** @var Collection<int, TicketType> */
    #[ORM\OneToMany(targetEntity: TicketType::class, mappedBy: 'event', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    #[Groups(['event:list'])]
    private Collection $ticketTypes;
```

Observe trois choses, ce sont les décisions importantes :

1. **`organizer`, `slug`, `status`, `cancellationReason`, `ticketTypes` n'ont pas `event:write`.** Le client peut les *lire* mais ne peut pas les *écrire*. Si un organisateur envoie `"status": "published"` dans un `POST`, le Serializer **ignore** silencieusement le champ (le test `testAnOrganizerCreatesADraftTheyOwn` le vérifie). Le statut ne change que par le workflow ; l'organisateur est imposé par le serveur ; le slug est généré par le listener du Module 2.
2. **`description` n'est pas dans `event:list`.** Une description fait jusqu'à 10 000 caractères. Sur une page de 30 cartes, ça ferait 300 Ko pour rien. On ne l'envoie que sur la page de l'événement.
3. **`venue` est dans `event:write`** : à la création, le client envoie une **IRI** (`"venue": "/api/venues/0193…"`), qu'API Platform transforme en entité `Venue`. On verra que la contrainte de capacité dépend de ce champ.

Une **IRI** (*Internationalized Resource Identifier*) est, pour API Platform, l'adresse unique d'une ressource : `/api/venues/{id}`. C'est le moyen standard de désigner une relation dans un JSON d'entrée.

### 3.3 Exposer des valeurs calculées

Le catalogue veut afficher « à partir de 25 € » et un bandeau « Complet ». Ce ne sont pas des colonnes : ce sont des **calculs**. Le Serializer sait normaliser une **méthode** (getter `getXxx()` ou `isXxx()`) si on lui pose un groupe :

```php
    #[Groups(['event:owner'])]
    public function getTotalSold(): int
    {
        $total = 0;
        foreach ($this->ticketTypes as $ticketType) {
            $total += $ticketType->getSold();
        }

        return $total;
    }

    /** Cheapest ticket ("à partir de" on catalog cards), null when no ticket type yet. */
    #[Groups(['event:list'])]
    public function getMinPriceCents(): ?int
    {
        $prices = $this->ticketTypes->map(static fn (TicketType $t): int => $t->getPriceCents())->toArray();

        return [] === $prices ? null : min($prices);
    }

    #[Groups(['event:list'])]
    public function isSoldOut(): bool
    {
        return !$this->ticketTypes->isEmpty() && $this->ticketTypes->forAll(static fn (int $i, TicketType $t): bool => $t->isSoldOut());
    }
```

En JSON, `getMinPriceCents()` devient `minPriceCents`, `isSoldOut()` devient `soldOut` (le préfixe `get`/`is` est retiré). `totalSold` est dans `event:owner` : c'est un chiffre d'affaires, seul l'organisateur le voit.

> [!ATTENTION]
> `isSoldOut()` sur un événement **sans** billet renvoie `false` (grâce à `!$this->ticketTypes->isEmpty()`). Sans cette précaution, `forAll()` sur une collection vide renvoie `true` (« tous les éléments d'un ensemble vide vérifient n'importe quoi ») et un brouillon tout neuf serait affiché « Complet ».

### 3.4 Les groupes traversent les relations

Quand le Serializer normalise `Event` avec le groupe `event:list`, il descend dans `organizer` (un `User`), `venue` (un `Venue`) et `ticketTypes`. Pour **chaque objet lié**, il ne garde que les propriétés qui portent **un des groupes demandés**. C'est pour ça que le commit ajoute `event:list` sur certaines propriétés des *autres* entités :

Dans `api/src/Entity/User.php` :

```php
    /** Name displayed publicly as the organizer of an event. */
    #[Groups(['event:list'])]
    public function getDisplayName(): string
    {
        return $this->organizationName ?? $this->getFullName();
    }
```

C'est **la seule** information de `User` exposée dans le catalogue. Pas l'e-mail, pas le téléphone : le test `testCatalogCardsExposeAvailabilityButNotSalesFigures` vérifie `assertArrayNotHasKey('email', $card['organizer'])`.

Dans `api/src/Entity/Venue.php`, `name`, `city`, `country` ont `event:list` ; `address`, `latitude`, `longitude` ont `event:item` (page détail seulement) ; `capacity` a `event:owner`.

Dans `api/src/Entity/TicketType.php`, regarde la répartition (extrait) :

```php
    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:list'])]
    private string $name = '';

    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:item'])]
    private ?string $description = null;

    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:list'])]
    private int $priceCents = 0;

    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:owner'])]
    private int $quota = 0;

    #[Groups(['ticket_type:read', 'event:owner'])]
    private int $sold = 0;
```

et les deux méthodes calculées :

```php
    #[Groups(['ticket_type:read', 'event:list'])]
    public function getRemaining(): int
    {
        return max(0, $this->quota - $this->sold);
    }

    /**
     * Can be bought right now: on sale and not sold out. Uses the global clock
     * (Symfony Clock) so tests can freeze time.
     */
    #[Groups(['ticket_type:read', 'event:list'])]
    public function isAvailable(): bool
    {
        return !$this->isSoldOut() && $this->isOnSale(Clock::get()->now());
    }
```

Le public voit `remaining` (« plus que 12 places ») mais **ni `quota` ni `sold`** : un concurrent ne peut pas calculer tes ventes. L'organisateur, lui, voit tout via `event:owner`.

> [!NOTE]
> `Clock::get()` est l'horloge **globale** de `symfony/clock`. Dans une entité, on ne peut pas injecter de service ; `Clock::get()` est le compromis officiel : en production c'est l'heure système, en test `ClockSensitiveTrait::mockTime()` la remplace. C'est mieux que `new \DateTimeImmutable()`, impossible à figer.

> [!ASTUCE]
> Convention de nommage : `ressource:usage`. Un groupe `event:list` posé sur `Venue::$name` se lit « ce champ de Venue apparaît quand on liste des événements ». En lisant n'importe quelle propriété, tu sais immédiatement dans quelles réponses elle sort.

## 4. `#[ApiResource]` avancé sur `Event`

### 4.1 Vue d'ensemble

Voici l'attribut complet posé sur la classe `Event` (on détaillera les filtres en section 5) :

```php
#[ApiResource(
    operations: [
        new GetCollection(
            description: 'Catalogue public : événements publiés.',
            normalizationContext: ['groups' => ['event:list']],
            order: ['startsAt' => 'ASC'],
            parameters: [
                // ... filtres, voir section 5
            ],
        ),
        new Get(),
        new Post(
            description: 'Crée un événement (brouillon).',
            security: "is_granted('ROLE_ORGANIZER')",
            validationContext: ['groups' => ['Default', 'event:create']],
            processor: AssignOwnerProcessor::class,
        ),
        new Patch(security: "is_granted('EVENT_EDIT', object)"),
        new Delete(security: "is_granted('EVENT_DELETE', object)"),
        new Post(
            uriTemplate: '/events/{id}/publish',
            status: 200,
            description: 'Publie l\'événement : il apparaît au catalogue et les ventes ouvrent.',
            security: "is_granted('EVENT_MANAGE', object)",
            read: true,
            deserialize: false,
            validate: false,
            processor: EventTransitionProcessor::class,
            extraProperties: ['transition' => 'publish'],
            name: 'event_publish',
        ),
        new Post(
            uriTemplate: '/events/{id}/cancel',
            status: 200,
            description: 'Annule l\'événement (les acheteurs seront remboursés).',
            security: "is_granted('EVENT_MANAGE', object)",
            denormalizationContext: ['groups' => ['event:cancel']],
            input: CancelEventRequest::class,
            read: true,
            processor: EventTransitionProcessor::class,
            extraProperties: ['transition' => 'cancel'],
            name: 'event_cancel',
        ),
        new GetCollection(
            uriTemplate: '/organizer/events',
            description: 'Back-office : les événements de l\'organisateur connecté, tous statuts.',
            security: "is_granted('ROLE_ORGANIZER')",
            normalizationContext: ['groups' => ['event:list', 'event:owner']],
            order: ['startsAt' => 'DESC'],
            parameters: [
                'status' => new QueryParameter(filter: new ExactFilter(), property: 'status'),
                'q' => new QueryParameter(filter: new PartialSearchFilter(), property: 'title'),
            ],
            name: EventVisibilityExtension::ORGANIZER_COLLECTION,
        ),
        new Get(
            uriTemplate: '/organizer/events/{id}',
            security: "is_granted('EVENT_MANAGE', object)",
            normalizationContext: ['groups' => ['event:list', 'event:item', 'event:owner']],
            name: 'organizer_event',
        ),
    ],
    normalizationContext: ['groups' => ['event:list', 'event:item']],
    denormalizationContext: ['groups' => ['event:write']],
)]
class Event
```

Ça fait beaucoup. Décortiquons-le opération par opération. Une **opération** API Platform = une route HTTP + sa configuration (sécurité, groupes, processor…).

### 4.2 Les valeurs par défaut au niveau de la ressource

Les deux dernières lignes s'appliquent à **toutes** les opérations qui ne les redéfinissent pas :

- `normalizationContext: ['groups' => ['event:list', 'event:item']]` : par défaut, on renvoie la page détail. C'est le cas de `Get`, `Post`, `Patch`.
- `denormalizationContext: ['groups' => ['event:write']]` : par défaut, on n'accepte que les champs `event:write`.

Chaque opération peut **surcharger** : le catalogue (`GetCollection`) ne renvoie que `event:list`, plus léger.

### 4.3 Les opérations CRUD et leur sécurité

- **`GetCollection` / `Get`** : pas d'attribut `security` → public. Mais public ne veut pas dire « tout » : l'extension Doctrine (section 8) filtrera les lignes.
- **`Post`** : `security: "is_granted('ROLE_ORGANIZER')"`. Ici un rôle suffit : on vérifie juste que l'utilisateur *peut* créer des événements. Il n'y a pas encore d'objet à protéger.
- **`Patch`** : `is_granted('EVENT_EDIT', object)`. Le deuxième argument, `object`, est l'événement chargé depuis la base. Ce n'est plus un rôle : c'est une **permission sur un objet**, décidée par un voter (section 7).
- **`Delete`** : `is_granted('EVENT_DELETE', object)`. Le voter n'autorise la suppression que des brouillons.

> [!NOTE]
> L'expression `security` est évaluée **après** le chargement de l'objet mais **avant** la désérialisation du corps. Pour un `Patch`, `object` contient donc l'événement *tel qu'il est en base*, pas tel que le client voudrait le modifier. C'est ce qu'on veut : « as-tu le droit de toucher à CET événement ? ». Il existe aussi `securityPostDenormalize`, évaluée *après* application du corps ; on l'utilisera pour `TicketType` (section 6).

Remarque l'absence d'opération `Put`. `PUT` remplace la ressource entière : le client devrait renvoyer tous les champs. `PATCH` (au format `application/merge-patch+json`) ne modifie que ce qu'on envoie. Pour un back-office, c'est plus sûr et plus simple.

### 4.4 Le groupe de validation `event:create`

```php
        new Post(
            // ...
            validationContext: ['groups' => ['Default', 'event:create']],
            processor: AssignOwnerProcessor::class,
        ),
```

Sur la propriété `startsAt` :

```php
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Assert\NotNull]
    #[Assert\GreaterThan('now', message: 'L\'événement doit commencer dans le futur.', groups: ['event:create'])]
    #[Groups(['event:list', 'event:write'])]
    private ?\DateTimeImmutable $startsAt = null;
```

Les **groupes de validation** fonctionnent comme les groupes de sérialisation, mais pour les contraintes. Par défaut, une contrainte est dans le groupe `Default`. Ici, « doit commencer dans le futur » est dans le groupe `event:create` seulement, et seul le `Post` valide ce groupe.

Pourquoi ? Imagine qu'on mette la contrainte dans `Default`. Le soir du concert, l'organisateur corrige une faute dans la description (`PATCH`). La validation s'exécute sur **tout l'objet** : `startsAt` est maintenant dans le passé → 422 « L'événement doit commencer dans le futur ». L'organisateur ne peut plus rien modifier. Le groupe `event:create` limite la règle au seul moment où elle a du sens.

### 4.5 Une collection « back-office » distincte

```php
        new GetCollection(
            uriTemplate: '/organizer/events',
            // ...
            security: "is_granted('ROLE_ORGANIZER')",
            normalizationContext: ['groups' => ['event:list', 'event:owner']],
            order: ['startsAt' => 'DESC'],
            // ...
            name: EventVisibilityExtension::ORGANIZER_COLLECTION,
        ),
```

On aurait pu réutiliser `/api/events` avec un paramètre `?mine=1`. Mauvaise idée : le catalogue et le back-office ont des règles **opposées** (le public ne voit que les publiés ; l'organisateur voit tous les statuts de ses événements, y compris brouillons et annulés), des groupes différents (`event:owner` contient les ventes), un tri différent. Deux URI = deux contrats clairs, deux configurations simples.

Le **`name`** de l'opération est important : c'est par ce nom que l'extension Doctrine reconnaîtra « je suis dans le back-office » (`self::ORGANIZER_COLLECTION === $operation?->getName()`). Utiliser une constante de classe plutôt qu'une chaîne recopiée évite la faute de frappe qui désactiverait silencieusement le filtre.

### 4.6 Les opérations « métier » : `/publish` et `/cancel`

En REST strict, on publierait avec `PATCH {"status": "published"}`. Mais on a décidé que le statut n'est **pas** inscriptible : il appartient au workflow. On expose donc chaque transition comme une **action**, avec sa propre URI :

```php
        new Post(
            uriTemplate: '/events/{id}/publish',
            status: 200,
            // ...
            security: "is_granted('EVENT_MANAGE', object)",
            read: true,
            deserialize: false,
            validate: false,
            processor: EventTransitionProcessor::class,
            extraProperties: ['transition' => 'publish'],
            name: 'event_publish',
        ),
```

Chaque option compte :

| Option | Rôle |
|---|---|
| `uriTemplate: '/events/{id}/publish'` | URI de l'action. `{id}` identifie l'événement. |
| `status: 200` | Un `Post` renvoie 201 *Created* par défaut. Ici on ne crée rien : 200 *OK*. |
| `read: true` | Charge l'événement `{id}` depuis la base (un `Post` ne lit rien par défaut). Indispensable pour avoir `object` dans `security`. |
| `deserialize: false` | Le corps de la requête est ignoré (publier ne prend aucun paramètre). |
| `validate: false` | Pas de validation Symfony : les règles de publication sont dans le workflow. |
| `processor` | Le code qui applique la transition (section 9). |
| `extraProperties` | Données libres attachées à l'opération : ici, le nom de la transition. Le même processor sert pour `publish` et `cancel`. |

L'opération `/cancel` est presque identique, mais elle **lit un corps** (la raison de l'annulation) : elle déclare un `input` DTO et son propre groupe de dénormalisation. On y revient en section 9.3, car il y a un piège.

> [!DANS-LE-CODE]
> Ouvre `api/src/Entity/Event.php` et compte : 9 opérations pour une seule entité. C'est normal pour une ressource centrale. Si ça devient illisible, API Platform permet de déplacer la configuration dans un fichier YAML/XML ou de séparer la ressource de l'entité (DTO de lecture, Module 8). Pour Fety, on a gardé les attributs : tout est au même endroit que les données.

**Point de contrôle** : `docker compose exec php bin/console debug:router | grep events` liste les nouvelles routes :

```text
  _api_/events{._format}_get_collection    GET      ANY   ANY   /api/events.{_format}
  _api_/events/{id}{._format}_get          GET      ANY   ANY   /api/events/{id}.{_format}
  _api_/events{._format}_post              POST     ANY   ANY   /api/events.{_format}
  ...
  event_publish                            POST     ANY   ANY   /api/events/{id}/publish
  event_cancel                             POST     ANY   ANY   /api/events/{id}/cancel
  organizer_events                         GET      ANY   ANY   /api/organizer/events
  organizer_event                          GET      ANY   ANY   /api/organizer/events/{id}
```

(Les noms exacts peuvent légèrement varier ; l'important est de voir les huit chemins.) Sous Windows sans `grep`, utilise `| findstr events` dans PowerShell ou lance la commande dans Git Bash.

## 5. Les filtres du catalogue avec `QueryParameter`

### 5.1 L'ancienne et la nouvelle manière

Dans le Tome 1, tu as peut-être utilisé `#[ApiFilter(SearchFilter::class, properties: [...])]`. API Platform 4 puis 5 ont introduit une syntaxe plus explicite : les **paramètres** d'opération. Chaque paramètre d'URL est déclaré par une `QueryParameter` qui associe **un nom** (`q`, `category`…) à **un filtre** et à **une ou plusieurs propriétés**. Avantages : le nom public est libre (on expose `q`, pas `title`), la documentation OpenAPI est exacte, et les filtres se **composent**.

Voici les paramètres du catalogue :

```php
            parameters: [
                'q' => new QueryParameter(
                    filter: new FreeTextQueryFilter(new OrFilter(new PartialSearchFilter())),
                    properties: ['title', 'venue.name', 'venue.city'],
                    description: 'Recherche dans le titre, la salle et la ville.',
                ),
                'category' => new QueryParameter(filter: new ExactFilter(), property: 'category'),
                'city' => new QueryParameter(filter: new PartialSearchFilter(), property: 'venue.city'),
                'slug' => new QueryParameter(filter: new ExactFilter(), property: 'slug'),
                'startsAt' => new QueryParameter(
                    filter: new ComparisonFilter(new ExactFilter()),
                    property: 'startsAt',
                    description: 'Ex. startsAt[gte]=2026-12-01T00:00:00Z',
                ),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['startsAt', 'title', 'publishedAt']),
            ],
```

### 5.2 Les filtres un par un

- **`ExactFilter`** : égalité stricte. `?category=concert` → `WHERE category = 'concert'`. Idéal pour un enum ou un slug.
- **`PartialSearchFilter`** : recherche partielle, insensible à la casse. `?city=antana` → `WHERE LOWER(city) LIKE '%antana%'`. Note `property: 'venue.city'` : le filtre traverse la relation `venue` (API Platform ajoute la jointure).
- **`ComparisonFilter(new ExactFilter())`** : enveloppe un filtre pour lui donner des opérateurs : `startsAt[gte]=…`, `[gt]`, `[lte]`, `[lt]`, `[between]`. Parfait pour « les événements à partir du 1er décembre ».
- **`SortFilter`** avec le nom spécial `order[:property]` : `?order[title]=desc`. `:property` est un **joker** remplacé par chacune des propriétés listées. On n'autorise le tri que sur trois champs indexables ou utiles ; trier sur `description` (texte de 10 000 caractères) serait coûteux et sans intérêt.
- **`FreeTextQueryFilter(new OrFilter(new PartialSearchFilter()))`** : c'est la recherche libre du champ « Rechercher ». Lis-la de l'intérieur vers l'extérieur :
  1. `PartialSearchFilter` : un `LIKE` partiel ;
  2. `OrFilter` : combine les conditions avec **OU** au lieu de **ET** ;
  3. `FreeTextQueryFilter` : applique **la même valeur** à **toutes** les `properties`.

Résultat pour `?q=lyon` :

```sql
WHERE (LOWER(e.title) LIKE '%lyon%'
    OR LOWER(v.name)  LIKE '%lyon%'
    OR LOWER(v.city)  LIKE '%lyon%')
```

### 5.3 Le piège du ET

> [!ATTENTION]
> **Piège réel rencontré pendant la construction.** La première version utilisait `FreeTextQueryFilter(new PartialSearchFilter())` sans `OrFilter`. Résultat : `?q=lyon` générait `title LIKE '%lyon%' AND venue.name LIKE '%lyon%' AND venue.city LIKE '%lyon%'`. Il fallait que « lyon » soit à la fois dans le titre, le nom de la salle **et** la ville. Le catalogue renvoyait presque toujours une liste vide, sans aucune erreur. Par défaut, plusieurs conditions sont combinées en **ET** ; l'`OrFilter` est indispensable pour une recherche multi-champs.

Le test `testSearchAndFilters` protège contre ce piège :

```php
        self::assertSame(['Jazz à Lyon', 'Théâtre de rue'], $titles('q=lyon'), 'matches the venue city');
        self::assertSame(['Rock au Zénith'], $titles('q=z%C3%A9nith'), 'matches the venue name');
        self::assertSame(['Jazz à Lyon', 'Rock au Zénith'], $titles('category=concert'));
        self::assertSame(['Jazz à Lyon'], $titles('q=lyon&category=concert'), 'filters are combined with AND');
```

« Théâtre de rue » ne contient pas « lyon » dans son titre : il est trouvé parce que sa **salle** est à Lyon. Et entre **paramètres différents** (`q` et `category`), on veut bien un ET : c'est la dernière assertion.

### 5.4 Tri par défaut et pagination

`order: ['startsAt' => 'ASC']` sur l'opération donne un tri par défaut : les événements les plus proches d'abord. Sans tri explicite, PostgreSQL renvoie les lignes dans un ordre **non garanti**, qui peut changer d'une page à l'autre : un événement apparaîtrait en page 1 *et* en page 2, un autre jamais.

La pagination vient de `api/config/packages/api_platform.yaml` (posée au Module 1) :

```yaml
    defaults:
        stateless: true
        pagination_items_per_page: 20
        pagination_maximum_items_per_page: 100
        pagination_client_items_per_page: true
```

20 éléments par page ; le client peut demander `?itemsPerPage=50`, mais jamais plus de 100. Sans ce plafond, `?itemsPerPage=1000000` permettrait à n'importe qui de faire travailler ta base pendant de longues secondes : c'est une petite attaque par déni de service.

> [!ASTUCE]
> Pour voir les filtres documentés, ouvre `http://localhost/api/docs` (Swagger UI) : chaque `QueryParameter` y apparaît avec sa `description`. C'est la documentation que lira le développeur front au Module 10.

**Point de contrôle** : avec les fixtures chargées (`docker compose exec php bin/console doctrine:fixtures:load --no-interaction`, l'équivalent de `make fixtures`), essaie :

```bash
curl -s "http://localhost/api/events?q=lyon" -H "Accept: application/json"
curl -s "http://localhost/api/events?order[title]=desc&category=concert" -H "Accept: application/json"
```

Résultat attendu : un tableau JSON d'événements publiés, sans champ `description`, `quota` ni `sold`.

## 6. Les autres ressources et le propriétaire imposé

### 6.1 `Venue` : lecture publique, écriture par le créateur

Dans `api/src/Entity/Venue.php` :

```php
#[ApiResource(
    operations: [
        new GetCollection(
            order: ['name' => 'ASC'],
            parameters: [
                'q' => new QueryParameter(filter: new FreeTextQueryFilter(new OrFilter(new PartialSearchFilter())), properties: ['name', 'city']),
                'city' => new QueryParameter(filter: new PartialSearchFilter(), property: 'city'),
            ],
        ),
        new Get(),
        new Post(security: "is_granted('ROLE_ORGANIZER')", processor: AssignOwnerProcessor::class),
        new Patch(security: "is_granted('VENUE_EDIT', object)"),
    ],
    normalizationContext: ['groups' => ['venue:read']],
    denormalizationContext: ['groups' => ['venue:write']],
)]
class Venue
```

Une salle est une donnée partagée : l'organisateur A peut créer « Esplanade d'Anosy », l'organisateur B peut y organiser un concert. La lecture est donc publique (le formulaire de création d'événement propose une recherche de salle via `?q=`). Mais seul celui qui a enregistré la salle (ou un admin) peut la **modifier** : sinon, B pourrait réduire la capacité à 10 places pour saboter A.

Il n'y a **pas** d'opération `Delete` : une salle référencée par des événements passés doit rester (historique, billets). Ne pas déclarer une opération est la meilleure des sécurités : la route n'existe pas (405 *Method Not Allowed*).

### 6.2 `TicketType` : la ressource d'écriture de l'organisateur

```php
#[ORM\Entity(repositoryClass: TicketTypeRepository::class)]
#[ORM\Table(name: 'ticket_types')]
#[ORM\HasLifecycleCallbacks]
#[WithinVenueCapacity]
#[ApiResource(
    operations: [
        new Get(security: "is_granted('EVENT_MANAGE', object.getEvent())"),
        new Post(
            denormalizationContext: ['groups' => ['ticket_type:create', 'ticket_type:write']],
            securityPostDenormalize: "is_granted('EVENT_EDIT', object.getEvent())",
        ),
        new Patch(security: "is_granted('EVENT_EDIT', object.getEvent())"),
        new Delete(security: "is_granted('TICKET_TYPE_DELETE', object)"),
    ],
    normalizationContext: ['groups' => ['ticket_type:read']],
    denormalizationContext: ['groups' => ['ticket_type:write']],
)]
class TicketType
```

Le commentaire de classe dit l'essentiel : *« The public reads ticket types embedded in their event; this resource is the organizer's write side. »* Il n'y a pas de `GetCollection` : personne n'a besoin de lister tous les billets de toutes les plateformes. Le public les lit **à l'intérieur** de l'événement (groupe `event:list`).

Trois idées à retenir :

**1. La sécurité délègue à l'événement.** `is_granted('EVENT_EDIT', object.getEvent())` : « tu peux modifier ce billet si tu peux modifier son événement ». On ne réécrit pas la règle de propriété : on la réutilise. Si demain la règle change (un « collaborateur » peut éditer), on ne la modifie qu'à un endroit, dans `EventVoter`.

**2. `securityPostDenormalize` pour la création.** Au moment d'un `POST`, il n'y a pas encore d'objet en base : `security` n'aurait pas d'`object`. Avec `securityPostDenormalize`, API Platform construit d'abord le `TicketType` à partir du JSON (dont `event`, résolu depuis l'IRI), **puis** évalue l'expression. On vérifie donc : « l'événement que tu cibles dans ton JSON est-il le tien ? ». C'est ce que teste `testAnotherOrganizerCannotAddTicketTypesToMyEvent` : 403.

**3. Le champ `event` n'est inscriptible qu'à la création.**

```php
    /** Writable on creation only: a ticket type never moves to another event. */
    #[ORM\ManyToOne(inversedBy: 'ticketTypes')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['ticket_type:read', 'ticket_type:create'])]
    private ?Event $event = null;
```

Le groupe `ticket_type:create` n'est utilisé **que** par le `Post` (`denormalizationContext: ['groups' => ['ticket_type:create', 'ticket_type:write']]`). Le `Patch` utilise le défaut `ticket_type:write` : il ignore `event`. Pourquoi c'est vital ? Sans ça, un organisateur ferait `PATCH /api/ticket_types/X {"event": "/api/events/<événement d'un autre>"}`. La sécurité `security` est évaluée *avant* la désérialisation, sur l'ancien événement (le sien) → accordée. Puis le billet changerait d'événement. Rendre le champ non modifiable ferme la porte.

Enfin, deux contraintes métier sur le quota :

```php
    /** Number of tickets put on sale. */
    #[ORM\Column]
    #[Assert\Positive]
    #[Assert\GreaterThanOrEqual(propertyPath: 'sold', message: 'Le quota ne peut pas être inférieur aux {{ compared_value }} billets déjà vendus.')]
    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:owner'])]
    private int $quota = 0;
```

`propertyPath: 'sold'` compare à une autre propriété du même objet. Si 30 billets sont vendus, on ne peut pas descendre le quota à 20 (`testQuotaCannotGoBelowTicketsAlreadySold`). Et l'attribut de classe `#[WithinVenueCapacity]` est notre contrainte personnalisée (section 10).

### 6.3 `PromoCode` : privé à l'organisateur

```php
#[ApiResource(
    operations: [
        // Restricted to the organizer's own events by PromoCodeOwnerExtension.
        new GetCollection(
            security: "is_granted('ROLE_ORGANIZER')",
            parameters: ['event' => new QueryParameter(filter: new IriFilter(), property: 'event')],
        ),
        new Get(security: "is_granted('EVENT_MANAGE', object.getEvent())"),
        new Post(
            denormalizationContext: ['groups' => ['promo:create', 'promo:write']],
            securityPostDenormalize: "is_granted('EVENT_MANAGE', object.getEvent())",
        ),
        new Patch(security: "is_granted('EVENT_MANAGE', object.getEvent())"),
        new Delete(security: "is_granted('EVENT_MANAGE', object.getEvent())"),
    ],
    normalizationContext: ['groups' => ['promo:read']],
    denormalizationContext: ['groups' => ['promo:write']],
)]
class PromoCode
```

Même schéma que `TicketType` (`promo:create` pour `event` et `code`, non modifiables ensuite). Nouveauté : **`IriFilter`**, qui filtre une relation par IRI : `GET /api/promo_codes?event=/api/events/0193…` liste les codes d'un événement. `usedCount` est en lecture seule (`promo:read`) : seul le tunnel de commande (Module 5) le fait évoluer, de façon atomique.

Les codes sont saisis en minuscules ou avec des espaces par l'organisateur ? Le setter (Module 2) normalise : `strtoupper(trim($code))`. Le test envoie `noel-26` et reçoit `NOEL-26`. Et `#[UniqueEntity(fields: ['event', 'code'])]` donne un 422 propre pour un doublon, au lieu d'une erreur SQL 500.

Remarque l'expression `security` de `GetCollection` : un simple rôle. Elle n'empêche pas un organisateur de **lister les codes des autres**. C'est l'extension `PromoCodeOwnerExtension` (section 8) qui restreint les lignes. Le commentaire `// Restricted to the organizer's own events by PromoCodeOwnerExtension.` est là pour le prochain développeur qui croirait à une faille.

### 6.4 `AssignOwnerProcessor` : le propriétaire vient du jeton, jamais du corps

Un **processor** (ou *state processor*) est la classe qu'API Platform appelle pour « traiter » les données d'une opération d'écriture : par défaut, le `PersistProcessor` de Doctrine fait `persist()` + `flush()`. On peut fournir le nôtre.

Problème : quand un organisateur crée un événement, qui renseigne `organizer` ? Pas le client : le champ n'a pas `event:write`, donc il est ignoré. Il faut le remplir côté serveur, **avant** l'enregistrement. Crée `api/src/State/AssignOwnerProcessor.php` :

```php
<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Doctrine\Common\State\PersistProcessor;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Event;
use App\Entity\User;
use App\Entity\Venue;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * On creation, the owner of an Event/Venue is the authenticated user — never a
 * value taken from the request body. Then delegates to API Platform's Doctrine
 * persist processor (decoration by composition).
 *
 * @implements ProcessorInterface<Event|Venue, Event|Venue>
 */
final readonly class AssignOwnerProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<Event|Venue, Event|Venue> $persistProcessor
     */
    public function __construct(
        #[Autowire(service: PersistProcessor::class)]
        private ProcessorInterface $persistProcessor,
        private Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Event|Venue
    {
        $user = $this->security->getUser();
        \assert($user instanceof User);

        match (true) {
            $data instanceof Event => $data->setOrganizer($user),
            $data instanceof Venue => $data->setCreatedBy($user),
        };

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
```

Points clés :

- **Composition** : on n'hérite pas du `PersistProcessor`, on le **reçoit** et on l'appelle à la fin. `#[Autowire(service: PersistProcessor::class)]` dit au conteneur quel service injecter (il y a plusieurs `ProcessorInterface` dans l'application, l'autowiring seul ne saurait pas lequel choisir). C'est le motif **décorateur** : on ajoute un comportement avant, puis on délègue.
- **`\assert($user instanceof User)`** : l'opération a `security: "is_granted('ROLE_ORGANIZER')"`, donc un utilisateur est forcément connecté ici. L'`assert` documente cette certitude et rassure PHPStan (qui sait que `getUser()` peut renvoyer `null`).
- **`match (true)`** sans `default` : si un jour on branche ce processor sur une autre classe, PHP lève une `\UnhandledMatchError` immédiatement. Mieux vaut une erreur bruyante qu'un objet sans propriétaire.
- **Un seul processor pour deux entités** : `Event` (`organizer`) et `Venue` (`createdBy`). Il est branché sur `Post` des deux ressources (`processor: AssignOwnerProcessor::class`).

Le test `testAnOrganizerCreatesADraftTheyOwn` envoie volontairement `'organizer' => '/api/users/<un autre>'` et `'status' => 'published'`, puis vérifie `status = draft` et `organizer.displayName = Tana Live`. Les deux tentatives de triche sont ignorées.

> [!ATTENTION]
> Erreur classique : mettre `organizer` dans `event:write` « pour que le front puisse l'envoyer », puis vérifier dans un validateur que c'est bien l'utilisateur connecté. Plus de code, plus de risques d'oubli. La règle d'or : **ce que le serveur sait, le client ne l'envoie pas.** Le propriétaire, les prix, les totaux, les statuts sont calculés côté serveur.

**Point de contrôle** : `docker compose exec php php bin/phpunit --filter EventManagementTest::testAnOrganizerCreatesADraftTheyOwn` passe… quand tu auras aussi écrit le voter, car `Patch`/`Delete` y font référence. Continuons.

## 7. Les voters : « ai-je le droit sur CET objet ? »

### 7.1 Rappel et principe

> [!NOTE]
> **Rappel — Tome 1, module sécurité.** `is_granted('ROLE_X')` vérifie un **rôle**, attaché à l'utilisateur. Un **voter** est une classe qui répond à une question plus riche : `is_granted('ATTRIBUT', $objet)`. Symfony interroge tous les voters ; chacun dit s'il **supporte** la question (`supports()`), puis **vote** (`voteOnAttribute()` renvoie `true` = accordé, `false` = refusé). Par défaut, un seul « oui » suffit (stratégie *affirmative*).

Un rôle répond à « es-tu organisateur ? ». Un voter répond à « es-tu **l'**organisateur de **cet** événement, et l'événement est-il dans un état qui permet cette action ? ».

### 7.2 `EventVoter`

Crée `api/src/Security/Voter/EventVoter.php` :

```php
<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Event;
use App\Entity\User;
use App\Enum\EventStatus;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who may do what with an event.
 *
 *  - EVENT_VIEW   anyone for a non-draft event; drafts: their organizer or an admin
 *  - EVENT_EDIT   organizer or admin, while the event is a draft or published
 *  - EVENT_DELETE organizer or admin, drafts only (a published event is cancelled, never deleted)
 *  - EVENT_MANAGE organizer or admin: publish/cancel, sales figures, ticket scanning
 *
 * @extends Voter<string, Event>
 */
final class EventVoter extends Voter
{
    public const string VIEW = 'EVENT_VIEW';
    public const string EDIT = 'EVENT_EDIT';
    public const string DELETE = 'EVENT_DELETE';
    public const string MANAGE = 'EVENT_MANAGE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::EDIT, self::DELETE, self::MANAGE], true)
            && $subject instanceof Event;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $isManager = $this->isOrganizerOrAdmin($subject, $token);

        return match ($attribute) {
            self::VIEW => EventStatus::Draft !== $subject->getStatus() || $isManager,
            self::EDIT => $isManager && \in_array($subject->getStatus(), [EventStatus::Draft, EventStatus::Published], true),
            self::DELETE => $isManager && EventStatus::Draft === $subject->getStatus(),
            self::MANAGE => $isManager,
            default => false,
        };
    }

    private function isOrganizerOrAdmin(Event $event, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        return $event->getOrganizer()?->getId()->equals($user->getId()) ?? false;
    }
}
```

Le docblock est une **matrice de droits**. Écris-la toujours avant le code : c'est ce que tu montreras au client ou au recruteur.

```text
                 Visiteur   Client   Autre orga   Orga proprio   Admin
  EVENT_VIEW     non-draft  non-draft non-draft   tout           tout
  EVENT_EDIT     non        non      non          draft|publié   draft|publié
  EVENT_DELETE   non        non      non          draft          draft
  EVENT_MANAGE   non        non      non          oui            oui
```

Détails qui comptent :

- **Le statut fait partie du droit.** Un événement annulé est « gelé » : `EDIT` renvoie `false` → 403 (`testCancellingRequiresAReason` vérifie que le `PATCH` après annulation est refusé). Un événement publié ne se supprime pas (des billets existent peut-être), il s'annule : `DELETE` réservé aux brouillons (`testOnlyDraftsCanBeDeleted`).
- **Les constantes** `EVENT_EDIT` etc. évitent les fautes de frappe dans le PHP. Dans les attributs `security: "is_granted('EVENT_EDIT', object)"`, on est dans une chaîne d'expression : la faute de frappe y est possible, et elle se traduit par… un refus (aucun voter ne supporte `EVENT_EDTI`, donc personne ne vote oui). C'est un échec « sûr », mais les tests sont là pour l'attraper.
- **`AccessDecisionManagerInterface`** plutôt que `in_array('ROLE_ADMIN', $user->getRoles())` : le gestionnaire de décision respecte la **hiérarchie des rôles** (`role_hierarchy` dans `security.yaml`). Si un jour `ROLE_SUPER_ADMIN` hérite de `ROLE_ADMIN`, ça marchera sans toucher au voter.
- **Comparer les identifiants, pas les objets** : `getId()->equals($user->getId())`. Selon la façon dont l'utilisateur a été chargé (par le jeton JWT ou par Doctrine), les deux objets `User` peuvent être des instances différentes de la même ligne. `===` serait alors `false` à tort. Comparer des UUID est fiable.
- **`?->` et `?? false`** : un événement en cours de création n'a pas encore d'organisateur ; l'opérateur *nullsafe* évite une erreur fatale.

> [!NOTE]
> La signature `voteOnAttribute(..., ?Vote $vote = null)` est celle de Symfony 8 : l'objet `Vote` permet d'ajouter des **raisons** au refus (utile pour le débogage dans le profiler). Fety ne s'en sert pas encore ; garde la signature pour être compatible.

### 7.3 `VenueVoter` et `TicketTypeVoter`

`api/src/Security/Voter/VenueVoter.php` (cœur du vote) :

```php
    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::EDIT === $attribute && $subject instanceof Venue;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        return $this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])
            || ($subject->getCreatedBy()?->getId()->equals($user->getId()) ?? false);
    }
```

`api/src/Security/Voter/TicketTypeVoter.php` est plus intéressant : il **compose** un autre voter et ajoute une règle métier.

```php
/**
 * TICKET_TYPE_DELETE: allowed to whoever may edit the event, as long as no
 * order ever referenced this ticket type (even expired ones: history is kept).
 *
 * @extends Voter<self::DELETE, TicketType>
 */
final class TicketTypeVoter extends Voter
{
    public const string DELETE = 'TICKET_TYPE_DELETE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly OrderItemRepository $orderItems,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::DELETE === $attribute && $subject instanceof TicketType;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $event = $subject->getEvent();

        return null !== $event
            && $this->accessDecisionManager->decide($token, [EventVoter::EDIT], $event)
            && 0 === $this->orderItems->count(['ticketType' => $subject]);
    }
}
```

On redemande `EVENT_EDIT` sur l'événement **via le gestionnaire de décision** (donc via `EventVoter`), puis on vérifie qu'aucune ligne de commande ne référence ce billet. Une commande expirée compte aussi : on garde l'historique. Sans cette règle, la suppression échouerait de toute façon sur la clé étrangère `order_items.ticket_type_id`… mais avec une erreur 500 et un message SQL. Le voter donne un 403 propre et explicable.

> [!ASTUCE]
> On pourrait débattre : « billet déjà commandé » est-ce une question de **droit** (403) ou de **règle métier** (422) ? Fety a choisi 403 pour la suppression (l'action est interdite sur cet objet), mais 422 pour les transitions refusées (section 9). Ce qui compte en entretien, c'est d'avoir une règle et de l'appliquer de façon cohérente. On en reparle au Module 5 avec la distinction 409 / 422.

**Point de contrôle** : `docker compose exec php bin/console debug:security:voters` (ou `debug:container --tag=security.voter`) doit lister `App\Security\Voter\EventVoter`, `TicketTypeVoter` et `VenueVoter`. Grâce à l'autoconfiguration, toute classe qui étend `Voter` est enregistrée automatiquement.

## 8. Les extensions Doctrine : filtrer les lignes que la requête voit

### 8.1 Pourquoi un voter ne suffit pas

Le voter protège **un** objet. Mais pour une **collection**, API Platform exécute une requête SQL qui ramène 20 lignes, puis les sérialise. Le voter n'intervient pas ligne par ligne (et heureusement : vérifier 20 objets un par un après coup casserait la pagination — la page 1 aurait 13 éléments, la page 2 en aurait 17…).

La bonne approche : ajouter la condition **dans la requête SQL elle-même**. C'est le rôle d'une **extension Doctrine** API Platform : une classe appelée pendant la construction du `QueryBuilder`, qui peut ajouter des `WHERE`, des jointures, des tris.

Deux interfaces :

- `QueryCollectionExtensionInterface::applyToCollection()` : pour les `GetCollection` ;
- `QueryItemExtensionInterface::applyToItem()` : pour les `Get`, `Patch`, `Delete`… (chargement d'un seul objet par son id).

API Platform fournit déjà ses propres extensions (pagination, tri, filtres, chargement anticipé) ; les nôtres s'ajoutent, grâce à l'autoconfiguration.

### 8.2 `EventVisibilityExtension`

Crée `api/src/Doctrine/Extension/EventVisibilityExtension.php` :

```php
<?php

declare(strict_types=1);

namespace App\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Event;
use App\Entity\User;
use App\Enum\EventStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Adds WHERE clauses to every event query built by API Platform:
 *
 *  - public catalog (GET /api/events): published events that are not over;
 *  - organizer back-office (GET /api/organizer/events): the organizer's own events, any status;
 *  - single event (GET/PATCH /api/events/{id}): a draft is invisible (404, not 403:
 *    its existence is not revealed) to everyone except its organizer and admins.
 */
final readonly class EventVisibilityExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public const string ORGANIZER_COLLECTION = 'organizer_events';

    public function __construct(
        private Security $security,
        private ClockInterface $clock,
    ) {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (Event::class !== $resourceClass) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];

        if (self::ORGANIZER_COLLECTION === $operation?->getName()) {
            if (!$this->security->isGranted('ROLE_ADMIN')) {
                $organizer = $queryNameGenerator->generateParameterName('organizer');
                $queryBuilder->andWhere(\sprintf('%s.organizer = :%s', $alias, $organizer))
                    ->setParameter($organizer, $this->security->getUser());
            }

            return;
        }

        // Public catalog: published events not over yet.
        $status = $queryNameGenerator->generateParameterName('status');
        $now = $queryNameGenerator->generateParameterName('now');
        $queryBuilder
            ->andWhere(\sprintf('%s.status = :%s', $alias, $status))
            ->andWhere(\sprintf('%s.endsAt > :%s', $alias, $now))
            ->setParameter($status, EventStatus::Published)
            ->setParameter($now, $this->clock->now(), Types::DATETIME_IMMUTABLE);
    }

    public function applyToItem(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, array $identifiers, ?Operation $operation = null, array $context = []): void
    {
        if (Event::class !== $resourceClass || $this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $draft = $queryNameGenerator->generateParameterName('draft');
        $user = $this->security->getUser();

        if (!$user instanceof User) {
            $queryBuilder->andWhere(\sprintf('%s.status != :%s', $alias, $draft))
                ->setParameter($draft, EventStatus::Draft);

            return;
        }

        $organizer = $queryNameGenerator->generateParameterName('organizer');
        $queryBuilder->andWhere(\sprintf('(%s.status != :%s OR %s.organizer = :%s)', $alias, $draft, $alias, $organizer))
            ->setParameter($draft, EventStatus::Draft)
            ->setParameter($organizer, $user);
    }
}
```

Décortiquons.

**Le premier `if`** : une extension est appelée pour **toutes** les ressources. On sort immédiatement si ce n'est pas `Event`.

**L'alias racine** : `getRootAliases()[0]` donne l'alias de l'entité principale dans la requête (souvent `o`). Ne le code jamais en dur : il est choisi par API Platform.

**`generateParameterName()`** : les filtres et autres extensions ajoutent aussi des paramètres. Si deux extensions utilisaient `:status`, la seconde écraserait la première. Le générateur produit un nom unique (`status_a1`…). C'est une règle à respecter dans toute extension.

**Le catalogue** : `status = published AND endsAt > now`. Remarque `endsAt` et non `startsAt` : un festival de trois jours reste visible pendant qu'il se déroule. Et `$this->clock->now()` (horloge injectée) plutôt que `new \DateTimeImmutable()` : les tests peuvent figer le temps.

**Le back-office** : l'organisateur ne voit que les siens ; un admin voit tout (pas de condition). Le `return` évite d'appliquer *aussi* la condition du catalogue : le back-office doit voir les brouillons et les annulés.

**Un seul objet (`applyToItem`)** : c'est la partie la plus subtile.

```text
  GET /api/events/{id d'un brouillon}

  Qui demande ?           Condition SQL ajoutée                    Résultat
  ──────────────────────  ───────────────────────────────────────  ────────
  visiteur anonyme        status != 'draft'                        404
  autre organisateur      (status != 'draft' OR organizer = moi)   404
  organisateur proprio    (status != 'draft' OR organizer = moi)   200
  admin                   (aucune)                                 200
```

### 8.3 404 plutôt que 403 : ne pas révéler l'existence

Pourquoi ne pas laisser le voter `EVENT_VIEW` répondre 403 ? Parce que 403 signifie « cette ressource existe, mais tu n'y as pas droit ». Un concurrent qui tombe sur l'UUID d'un brouillon (dans un lien partagé par erreur, une capture d'écran) apprendrait que le projet existe. Avec l'extension, la requête SQL ne trouve **aucune ligne** : API Platform répond 404, exactement comme pour un identifiant inventé. Le test le vérifie explicitement :

```php
        static::client()->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'existence of a draft is not revealed');
```

> [!NOTE]
> Bonus : `applyToItem` s'applique aussi au `PATCH` et au `DELETE` (ils chargent l'objet de la même façon). Un autre organisateur qui tente `PATCH` sur un brouillon reçoit 404 avant même que le voter soit consulté. Sur un événement **publié** qui n'est pas à lui, la ligne est visible, et c'est le voter `EVENT_EDIT` qui renvoie 403 (`testAnOrganizerCannotEditSomeoneElsesEvent`). Les deux couches se complètent.

### 8.4 `PromoCodeOwnerExtension` : une jointure

```php
final readonly class PromoCodeOwnerExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private Security $security,
    ) {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (PromoCode::class !== $resourceClass || $this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $event = $queryNameGenerator->generateJoinAlias('event');
        $organizer = $queryNameGenerator->generateParameterName('organizer');

        $queryBuilder
            ->innerJoin(\sprintf('%s.event', $alias), $event)
            ->andWhere(\sprintf('%s.organizer = :%s', $event, $organizer))
            ->setParameter($organizer, $this->security->getUser());
    }
}
```

Le code promo n'a pas de champ « organisateur » : il appartient à un événement, qui appartient à un organisateur. On **joint** l'événement (`generateJoinAlias()`, même logique que pour les paramètres) et on filtre sur son organisateur. Pas de `applyToItem` ici : pour un seul code, le `security` de l'opération (`EVENT_MANAGE` sur `object.getEvent()`) suffit.

> [!ATTENTION]
> Une extension qui oublie le test `$resourceClass` s'applique à **toutes** les ressources. Symptôme typique : `[Semantical Error] Class App\Entity\Venue has no field or association named organizer`. Si tu vois cette erreur sur une ressource qui n'a rien à voir, cherche l'extension coupable.

**Point de contrôle** : à ce stade, `docker compose exec php php bin/phpunit tests/Api/Catalog/EventCatalogTest.php` doit passer (5 tests).

## 9. Publier et annuler : piloter le workflow depuis l'API

### 9.1 Rappel du workflow `event_publishing`

Au Module 2, tu as déclaré dans `api/config/packages/workflow.yaml` une **machine à états** (`state_machine`) :

```yaml
        event_publishing:
            type: state_machine
            # ...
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
```

```text
              publish                complete
   ┌───────┐ ─────────► ┌───────────┐ ─────────► ┌───────────┐
   │ draft │            │ published │            │ completed │
   └───┬───┘            └─────┬─────┘            └───────────┘
       │ cancel               │ cancel
       └──────────►┌───────────┐◄─────┘
                   │ cancelled │
                   └───────────┘
```

Le workflow sait déjà dire « on ne publie pas un événement annulé » (la transition `publish` ne part que de `draft`). Mais il ne connaît pas les **règles métier** : « il faut au moins un type de billet », « la date ne doit pas être passée », « les quotas tiennent dans la salle ». C'est le rôle des **guards**.

### 9.2 Le guard listener : toutes les erreurs d'un coup

Un **guard** est un écouteur appelé quand le workflow se demande « cette transition est-elle possible ? » (via `can()`, `getEnabledTransitions()`, `buildTransitionBlockerList()` ou `apply()`). Il peut ajouter un **bloqueur** (`TransitionBlocker`) avec un message et un code.

Crée `api/src/EventListener/EventWorkflowGuardListener.php` :

```php
<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Event;
use Psr\Clock\ClockInterface;
use Symfony\Component\Workflow\Attribute\AsGuardListener;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\TransitionBlocker;

/**
 * Business rules of the "event_publishing" workflow. Every failed rule adds a
 * blocker: the API returns all of them at once instead of the first one only.
 */
final readonly class EventWorkflowGuardListener
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param GuardEvent<Event> $guardEvent
     */
    #[AsGuardListener(workflow: 'event_publishing', transition: 'publish')]
    public function guardPublish(GuardEvent $guardEvent): void
    {
        $event = $guardEvent->getSubject();

        if ($event->getTicketTypes()->isEmpty()) {
            $guardEvent->addTransitionBlocker(new TransitionBlocker('Ajoutez au moins un type de billet avant de publier.', 'no_ticket_type'));
        }

        if ($event->hasStarted($this->clock->now())) {
            $guardEvent->addTransitionBlocker(new TransitionBlocker('Impossible de publier un événement déjà commencé.', 'already_started'));
        }

        $capacity = $event->getVenue()?->getCapacity() ?? 0;
        if ($event->getTotalQuota() > $capacity) {
            $guardEvent->addTransitionBlocker(new TransitionBlocker(
                \sprintf('Le total des billets (%d) dépasse la capacité de la salle (%d).', $event->getTotalQuota(), $capacity),
                'over_capacity',
            ));
        }
    }

    /**
     * @param GuardEvent<Event> $guardEvent
     */
    #[AsGuardListener(workflow: 'event_publishing', transition: 'cancel')]
    public function guardCancel(GuardEvent $guardEvent): void
    {
        $event = $guardEvent->getSubject();

        if (null !== $event->getEndsAt() && $event->getEndsAt() < $this->clock->now()) {
            $guardEvent->addTransitionBlocker(new TransitionBlocker('Un événement terminé ne peut plus être annulé.', 'already_ended'));
        }
    }
}
```

L'attribut `#[AsGuardListener(workflow: ..., transition: ...)]` enregistre la méthode sur l'événement `workflow.event_publishing.guard.publish`. Pas de YAML à écrire.

Remarque l'usage de `addTransitionBlocker()` au lieu de `setBlocked(true)` : chaque règle violée ajoute **son** bloqueur, sans `return` anticipé. Si l'organisateur clique « Publier » sur un brouillon sans billet dont la date est passée, il reçoit **les deux** messages. Sinon, il corrigerait le premier, recliquerait, découvrirait le second… Une mauvaise expérience, et des allers-retours inutiles.

Le **code** (`no_ticket_type`, `over_capacity`…) est destiné aux machines : le front peut s'en servir pour afficher un bouton « Ajouter un billet » à côté de l'erreur, sans analyser un texte en français susceptible de changer.

> [!NOTE]
> Pourquoi les règles sont-elles dans le workflow et pas dans le processor ? Parce que le workflow est interrogé **ailleurs** : `getEnabledTransitions()` pourra alimenter le front (« afficher le bouton Publier ? »), une commande console pourra publier, un test d'intégration pourra vérifier. Avec les règles dans le guard, **toutes** ces voies les respectent. C'est ce que vérifie `tests/Integration/WorkflowAndSlugTest.php`, modifié dans ce commit :
>
> ```php
>         // Guard listener: no ticket type yet → publish is blocked.
>         self::assertSame(['cancel'], array_map(static fn ($t) => $t->getName(), $workflow->getEnabledTransitions($event)));
> ```

### 9.3 `EventTransitionProcessor` : des bloqueurs à la réponse 422

Crée `api/src/State/Event/EventTransitionProcessor.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Event;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Dto\Event\CancelEventRequest;
use App\Entity\Event;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Workflow\TransitionBlocker;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * POST /api/events/{id}/publish and POST /api/events/{id}/cancel.
 *
 * The transition name comes from the operation's extra property "transition".
 * Business rules live in the workflow (guard listeners), not here: when a
 * transition is blocked, the blockers' messages become a 422 response.
 *
 * @implements ProcessorInterface<Event|CancelEventRequest, Event>
 */
final readonly class EventTransitionProcessor implements ProcessorInterface
{
    public function __construct(
        #[Target('event_publishing')]
        private WorkflowInterface $workflow,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Event
    {
        // With an input DTO, $data is the DTO and the loaded entity is in previous_data/read_data.
        $event = $data instanceof Event ? $data : ($context['request']?->attributes->get('read_data'));
        \assert($event instanceof Event);

        $transition = $operation->getExtraProperties()['transition'] ?? throw new \LogicException('Missing "transition" extra property.');

        $blockers = $this->workflow->buildTransitionBlockerList($event, $transition);
        if (!$blockers->isEmpty()) {
            $violations = new ConstraintViolationList();
            foreach ($blockers as $blocker) {
                $message = TransitionBlocker::BLOCKED_BY_MARKING === $blocker->getCode()
                    ? \sprintf('Action « %s » impossible : l\'événement est au statut « %s ».', $transition, $event->getStatus()->value)
                    : $blocker->getMessage();
                $violations->add(new ConstraintViolation($message, null, [], $event, '', null, null, $blocker->getCode()));
            }

            throw new ValidationException($violations);
        }

        if ($data instanceof CancelEventRequest) {
            $event->setCancellationReason($data->reason);
        }

        $this->workflow->apply($event, $transition);
        $this->entityManager->flush();

        return $event;
    }
}
```

Le déroulé :

1. **Retrouver l'événement.** Pour `/publish` (`deserialize: false`), `$data` est l'entité chargée. Pour `/cancel`, `$data` est le DTO `CancelEventRequest` ; l'entité chargée par `read: true` se trouve dans l'attribut de requête `read_data`.
2. **Lire le nom de la transition** depuis `extraProperties`. L'opérateur `?? throw` (PHP 8) lève une exception claire si un développeur oublie de configurer l'opération.
3. **`#[Target('event_publishing')]`** : il y a deux workflows dans l'application (`event_publishing` et `order`). `Target` choisit lequel injecter.
4. **`buildTransitionBlockerList()`** : demande au workflow **tous** les bloqueurs, sans appliquer la transition. Si la liste n'est pas vide, on transforme chaque bloqueur en `ConstraintViolation` et on lève une `ValidationException` : API Platform la convertit en réponse **422** au format standard `{"violations": [{"propertyPath": "", "message": "...", "code": "..."}]}`. Le front traite donc une erreur de publication exactement comme une erreur de formulaire.
5. **Le cas `BLOCKED_BY_MARKING`** : quand l'événement n'est pas dans la bonne « place » (publier un événement déjà publié), Symfony produit un bloqueur au message technique en anglais. On le remplace par un message lisible.
6. **Appliquer et enregistrer** : `apply()` change le statut (et déclenche les autres listeners du Module 2, comme celui qui renseigne `publishedAt`), puis `flush()`.

Pourquoi 422 et pas 409 (*Conflict*) ou 400 ? **422 Unprocessable Content** = « j'ai compris ta requête, elle est bien formée, mais elle viole une règle métier ». C'est la même famille qu'une erreur de validation. Au Module 5, tu verras où se place le 409.

### 9.4 Le DTO d'annulation et le piège du groupe

L'annulation exige une raison, qui sera affichée aux acheteurs (et utilisée dans l'e-mail de remboursement). Plutôt que d'ajouter un champ « raison » inscriptible sur `Event`, on crée un **DTO d'entrée** (*Data Transfer Object*), une petite classe qui ne représente que le corps de cette requête. Crée `api/src/Dto/Event/CancelEventRequest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Dto\Event;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/events/{id}/cancel. The reason is shown to ticket holders.
 *
 * Needs its own serialization group: the Event resource's default
 * denormalization group ("event:write") would otherwise filter it out.
 */
final readonly class CancelEventRequest
{
    public function __construct(
        #[Groups(['event:cancel'])]
        #[Assert\NotBlank(message: 'Indiquez la raison de l\'annulation : elle sera communiquée aux participants.')]
        #[Assert\Length(min: 5, max: 500)]
        public string $reason = '',
    ) {
    }
}
```

et l'opération :

```php
        new Post(
            uriTemplate: '/events/{id}/cancel',
            // ...
            denormalizationContext: ['groups' => ['event:cancel']],
            input: CancelEventRequest::class,
            read: true,
            processor: EventTransitionProcessor::class,
            // ...
        ),
```

> [!ATTENTION]
> **Piège réel rencontré pendant la construction.** La première version n'avait ni `#[Groups(['event:cancel'])]` ni `denormalizationContext` sur l'opération. Symptôme : même avec `{"reason": "Artiste malade"}`, l'API répondait toujours 422 « Indiquez la raison de l'annulation ». Explication : l'opération **hérite** du `denormalizationContext` de la ressource (`event:write`). Le Serializer ne remplit que les propriétés du groupe `event:write`… que `reason` n'a pas. Le DTO restait vide, la contrainte `NotBlank` échouait. **Un DTO d'entrée sur une ressource qui a des groupes de dénormalisation par défaut doit avoir son propre groupe.**

Ici, la validation est **active** (pas de `validate: false`) : c'est le DTO qui est validé, avant le processor. Un `reason` vide donne un 422 sur `propertyPath: reason`, sans même toucher au workflow.

**Point de contrôle** : `docker compose exec php php bin/phpunit --filter "testCancellingRequiresAReason|testPublishingRequiresTicketTypesWithinCapacity"`. Le second échoue encore à l'étape « over capacity » : il manque la contrainte. C'est la suite.

## 10. Une contrainte de validation personnalisée : la capacité de la salle

### 10.1 Le besoin

Une salle de 350 places, un organisateur crée « Fosse » (300) puis « Balcon » (100). Le total (400) dépasse la capacité. Il faut refuser le second billet **au moment de sa création**, avec un message utile : combien de places restent disponibles.

Cette règle ne porte pas sur un champ isolé : elle concerne le billet, son événement, la salle de l'événement et **les autres** billets de l'événement. Aucune contrainte standard ne fait ça. On écrit une **contrainte de classe** personnalisée.

Une contrainte Symfony, c'est **deux classes** :

- la **contrainte** (`Constraint`) : la configuration (message, options), posée en attribut ;
- le **validateur** (`ConstraintValidator`) : la logique. Par convention, son nom est celui de la contrainte suffixé par `Validator` ; Symfony le trouve tout seul.

### 10.2 La contrainte

`api/src/Validator/WithinVenueCapacity.php` :

```php
<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Class-level constraint on TicketType: the quotas of all the ticket types of
 * an event, this one included, must fit in the venue.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class WithinVenueCapacity extends Constraint
{
    public string $message = 'Capacité de la salle dépassée : {{ total }} billets pour {{ capacity }} places ({{ available }} encore disponibles).';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
```

`#[\Attribute(\Attribute::TARGET_CLASS)]` autorise l'usage en attribut PHP sur une classe ; `getTargets()` dit à Symfony de passer **l'objet entier** au validateur (et non la valeur d'une propriété).

### 10.3 Le validateur

`api/src/Validator/WithinVenueCapacityValidator.php` :

```php
final class WithinVenueCapacityValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof WithinVenueCapacity) {
            throw new UnexpectedTypeException($constraint, WithinVenueCapacity::class);
        }
        if (!$value instanceof TicketType) {
            throw new UnexpectedValueException($value, TicketType::class);
        }

        $event = $value->getEvent();
        $venue = $event?->getVenue();
        if (null === $event || null === $venue) {
            return; // NotNull on "event" reports that case
        }

        // Other ticket types of the event + this one (new or being edited).
        $others = 0;
        foreach ($event->getTicketTypes() as $ticketType) {
            if (!$ticketType->getId()->equals($value->getId())) {
                $others += $ticketType->getQuota();
            }
        }
        $total = $others + $value->getQuota();

        if ($total > $venue->getCapacity()) {
            $this->context->buildViolation($constraint->message)
                ->atPath('quota')
                ->setParameter('{{ total }}', (string) $total)
                ->setParameter('{{ capacity }}', (string) $venue->getCapacity())
                ->setParameter('{{ available }}', (string) max(0, $venue->getCapacity() - $others))
                ->addViolation();
        }
    }
}
```

Les points délicats :

- **Les deux gardes au début** : vérifier le type de la contrainte et de la valeur. C'est la forme standard ; elle protège contre une mauvaise utilisation et satisfait PHPStan.
- **Pas d'événement ou de salle → on ne dit rien.** Une autre contrainte (`NotNull` sur `event`) signale déjà ce problème. Une contrainte ne doit valider **que** sa règle, sinon l'utilisateur reçoit deux messages pour une seule erreur.
- **Exclure le billet lui-même** de la somme des « autres ». En modification (`PATCH quota 100 → 120`), le billet est déjà dans `$event->getTicketTypes()` avec son **nouveau** quota (c'est le même objet en mémoire) ; on le compterait deux fois. En création, il n'y est pas encore… ou si : selon l'ordre des opérations, la collection inverse peut ne pas être à jour. Comparer les identifiants règle les deux cas : on additionne les autres, puis on ajoute celui-ci, une seule fois.
- **`atPath('quota')`** : la violation est rattachée au champ `quota`, pas à l'objet entier. Le front affiche le message sous le bon champ.
- **`{{ available }}`** : le message dit combien il reste. « Capacité dépassée » seul obligerait l'organisateur à faire le calcul.

On pose la contrainte sur la classe `TicketType` : `#[WithinVenueCapacity]` (déjà vu en 6.2).

### 10.4 L'autre sens : changer de salle

Et si l'organisateur change la **salle** de l'événement pour une plus petite ? La contrainte sur `TicketType` ne se déclenche pas (on modifie un `Event`). Le commit ajoute donc une méthode `#[Assert\Callback]` dans `Event` :

```php
    /**
     * Changing the venue of an event must keep the ticket quotas within its capacity.
     */
    #[Assert\Callback]
    public function validateCapacity(ExecutionContextInterface $context): void
    {
        $capacity = $this->venue?->getCapacity();
        if (null !== $capacity && $this->getTotalQuota() > $capacity) {
            $context->buildViolation('Cette salle ({{ capacity }} places) est trop petite pour les {{ total }} billets déjà prévus.')
                ->atPath('venue')
                ->setParameter('{{ capacity }}', (string) $capacity)
                ->setParameter('{{ total }}', (string) $this->getTotalQuota())
                ->addViolation();
        }
    }
```

`#[Assert\Callback]` est la solution légère : une méthode de l'entité appelée pendant la validation. Pratique pour une règle qui n'utilise que les données de l'objet. Dès qu'une règle a besoin d'un **service** (un repository, l'horloge…) ou doit être réutilisée sur plusieurs classes, on préfère une vraie contrainte avec son validateur (un validateur est un service, il peut recevoir des dépendances).

> [!NOTE]
> On a donc **trois** gardes sur la capacité : la contrainte sur `TicketType`, le callback sur `Event`, et le guard `over_capacity` à la publication. Redondant ? Non : chacune protège une **porte d'entrée** différente (ajouter un billet, changer de salle, publier un brouillon créé par fixtures ou par une vieille version). La défense en profondeur est une habitude professionnelle.

**Point de contrôle** : `docker compose exec php php bin/phpunit tests/Api/Catalog` doit maintenant tout passer.

## 11. Le problème N+1 : compter les requêtes

### 11.1 Ce qu'est un N+1

Le catalogue affiche 20 événements. Pour chacun, on sérialise son organisateur, sa salle, et ses types de billets. Avec le chargement **paresseux** (*lazy loading*) par défaut de Doctrine, voici ce qui peut se passer :

```text
  1 requête  : SELECT * FROM events WHERE ... LIMIT 20
  20 requêtes: SELECT * FROM venues WHERE id = ?        (une par événement)
  20 requêtes: SELECT * FROM users WHERE id = ?         (une par événement)
  20 requêtes: SELECT * FROM ticket_types WHERE event_id = ?
  ────────────
  61 requêtes pour une seule page
```

C'est le **problème N+1** : 1 requête pour la liste, puis N requêtes (une par élément) pour chaque relation. En local, avec la base sur la même machine, ça passe inaperçu (quelques millisecondes chacune). En production, avec la base sur un autre serveur (Neon au Module 11), chaque aller-retour coûte 2 à 20 ms : la page met une seconde.

### 11.2 Ce qu'API Platform fait pour toi

API Platform contient une extension Doctrine intégrée, l'**EagerLoadingExtension**. Avec l'option `force_eager` (vraie par défaut), elle examine les **groupes de sérialisation** de l'opération et ajoute des **jointures** (`LEFT JOIN ... addSelect`) pour les relations qui seront sérialisées. Les objets liés arrivent dans la même requête que les événements.

C'est une raison de plus de bien poser les groupes : une relation **sans** groupe dans l'opération n'est pas jointe (on ne charge pas ce qu'on n'affiche pas), une relation **avec** groupe est jointe.

Avec une collection (`ticketTypes`) jointe et une pagination, Doctrine ne peut pas simplement faire `LIMIT 20` (une jointure sur une collection multiplie les lignes : 20 événements × 3 billets = 60 lignes). Le **Paginator** de Doctrine s'en sort en faisant d'abord une requête qui sélectionne les 20 identifiants, puis une requête qui charge ces 20 événements avec leurs jointures, plus une requête de comptage pour le total. On passe donc de « 1 + N par relation » à **un petit nombre fixe de requêtes**, quel que soit le nombre d'événements par page.

### 11.3 Le vérifier soi-même

Ne crois jamais un livre sur parole pour la performance : **mesure**.

1. En environnement `dev`, fais une requête dans le navigateur : `http://localhost/api/events?itemsPerPage=20`.
2. Ouvre le profiler Symfony (`http://localhost/_profiler`, dernière requête) — le `symfony/web-profiler-bundle` est installé en dev depuis le Module 1.
3. Onglet **Doctrine** : le nombre de requêtes et leur SQL.

Le nombre de requêtes ne doit **pas** grandir avec `itemsPerPage`. Fais l'essai avec 5 puis 50 : si tu passes de 4 à 4 requêtes, c'est gagné ; si tu passes de 16 à 151, tu as un N+1.

> [!ATTENTION]
> Les **méthodes calculées** sont un piège classique de N+1. `getMinPriceCents()` et `isSoldOut()` parcourent `$this->ticketTypes`. Si la collection n'était pas jointe, chaque appel déclencherait une requête. Ici, `ticketTypes` a le groupe `event:list`, donc elle est jointe et déjà en mémoire. Mais si tu ajoutes un jour un calcul sur une relation **non** sérialisée (par exemple compter les commandes d'un événement), tu réintroduiras un N+1 sans t'en rendre compte. Dans ce cas, préfère une requête SQL agrégée (Module 8).

> [!EXEMPLE]
> Un développeur ajoute dans `Event` :
>
> ```php
> #[Groups(['event:list'])]
> public function getOrdersCount(): int
> {
>     return $this->orders->count();   // relation non jointe
> }
> ```
>
> Sur une page de 20 événements, le profiler affiche 20 requêtes `SELECT COUNT(*) FROM orders WHERE event_id = ?` en plus. La correction : ne pas exposer ce chiffre dans le catalogue, ou le calculer en une seule requête `GROUP BY event_id` pour toute la page.

## 12. Tester ce qu'on a construit

### 12.1 Les trois fichiers de tests

Le commit ajoute trois classes dans `api/tests/Api/Catalog/` (21 tests au total) :

| Fichier | Ce qu'il prouve |
|---|---|
| `EventCatalogTest.php` (5 tests) | visibilité du catalogue, champs exposés, filtres, brouillon en 404, page détail |
| `EventManagementTest.php` (12 tests) | création, propriétaire imposé, UTC, date future, droits d'édition, publication, quotas, suppression, annulation, back-office |
| `PromoCodeAndVenueTest.php` (4 tests) | codes promo privés, unicité, salles publiques, validation |

Ils héritent tous de `App\Tests\Api\ApiTestCase` (Module 3), qui fournit `client()` (anonyme) et `clientAs($user)` (connecté avec un vrai JWT).

### 12.2 Lire un test comme une spécification

Prends `testPublishingRequiresTicketTypesWithinCapacity` : il raconte une histoire complète.

```php
    public function testPublishingRequiresTicketTypesWithinCapacity(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $event = EventFactory::new()->startingIn(10)->create(['organizer' => $organizer, 'venue' => VenueFactory::createOne(['capacity' => 100])]);
        $client = static::clientAs($organizer);

        $client->request('POST', '/api/events/'.$event->getId().'/publish');
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['message' => 'Ajoutez au moins un type de billet avant de publier.', 'code' => 'no_ticket_type']]]);

        // Over capacity: refused by the WithinVenueCapacity constraint.
        $client->request('POST', '/api/ticket_types', ['json' => ['event' => '/api/events/'.$event->getId(), 'name' => 'Standard', 'priceCents' => 2000, 'quota' => 150]]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'quota']]]);

        $client->request('POST', '/api/ticket_types', ['json' => ['event' => '/api/events/'.$event->getId(), 'name' => 'Standard', 'priceCents' => 2000, 'quota' => 100]]);
        self::assertResponseStatusCodeSame(201);

        $client->request('POST', '/api/events/'.$event->getId().'/publish');
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['status' => 'published']);

        $client->request('POST', '/api/events/'.$event->getId().'/publish');
        self::assertResponseStatusCodeSame(422, 'already published');
    }
```

Cinq étapes, cinq règles : pas de billet → 422 avec code ; quota trop grand → 422 sur `quota` ; quota correct → 201 ; publication → 200 ; republication → 422 (`BLOCKED_BY_MARKING`). Un recruteur qui lit ce test comprend le métier sans ouvrir le code de production.

### 12.3 Le piège du client partagé

> [!ATTENTION]
> **Piège réel rencontré pendant la construction.** Dans `testVenuesArePublicAndEditableByTheirCreatorOnly`, la première version écrivait :
>
> ```php
> $client = static::clientAs($creator);
> // ...
> static::clientAs($autreOrga)->request('PATCH', ...);   // 403 attendu
> $client->request('PATCH', ...);                          // 200 attendu... 403 obtenu !
> ```
>
> Le client de test d'API Platform est un **service partagé** du conteneur : `clientAs()` modifie les en-têtes de **ce même objet**. Après le second `clientAs()`, la variable `$client` porte l'identité de l'autre organisateur. La correction, visible dans le vrai test : rappeler `static::clientAs($creator)` avant la dernière requête, avec un commentaire :
>
> ```php
>         // API Platform's test client is a shared service: log the creator in again.
>         static::clientAs($creator)->request('PATCH', '/api/venues/'.$venue['id'], [
> ```
>
> Le commit a aussi ajouté un avertissement dans le docblock de `clientAs()` dans `api/tests/Api/ApiTestCase.php`.

### 12.4 Lancer la suite

```bash
docker compose exec php sh -c "APP_ENV=test php bin/console doctrine:database:create --if-not-exists -q && APP_ENV=test php bin/console doctrine:migrations:migrate -n -q && php bin/phpunit"
```

(C'est exactement ce que fait `make test` du `api/Makefile`.) Résultat attendu :

```text
PHPUnit 13.x by Sebastian Bergmann and contributors.
...
OK (61 tests, ... assertions)
```

Tu avais 34 tests à la fin du Module 3 ; ce module en ajoute 21. Si tu as des échecs :

- `Expected status code 404, got 200` sur un brouillon → l'extension n'est pas appliquée : vérifie le test `Event::class !== $resourceClass` et que la classe est bien dans `src/` (autoconfiguration).
- `Expected 403, got 201` sur un ticket type d'un autre → tu as mis `security` au lieu de `securityPostDenormalize` sur le `Post`.
- `Expected 200, got 422 "Indiquez la raison"` → le piège du groupe `event:cancel` (section 9.4).
- `Failed asserting that two strings are identical` sur une date → le type UTC n'est pas enregistré dans `doctrine.yaml`.

Lance aussi l'analyse statique :

```bash
docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G
```

Résultat attendu : `[OK] No errors`. Les annotations `@extends Voter<string, Event>`, `@implements ProcessorInterface<...>` et `@param GuardEvent<Event>` sont là pour que PHPStan niveau 8 connaisse les types exacts.

Enfin, commite ton étape :

```bash
git add -A
git commit -m "feat api: event catalog, organizer back-office and access rules"
```

Compare avec la référence : `git -C D:\Projects\fety show 39d0fd7 --stat`.

## Ce qu'un recruteur peut te demander

**1. Quelle différence entre un voter et une extension Doctrine API Platform ?**
Le voter décide pour **un objet déjà chargé** (« as-tu le droit de modifier CET événement ? ») et produit un 403. L'extension modifie **la requête SQL** avant l'exécution : elle restreint les lignes visibles, ce qui donne une liste filtrée ou un 404. Pour une collection paginée, seule l'extension est correcte ; pour cacher l'existence d'une ressource, on préfère aussi l'extension.

**2. Pourquoi renvoyer 404 et pas 403 pour le brouillon d'un autre ?**
403 confirme que la ressource existe. Pour des données confidentielles (brouillon, projet non annoncé), on ne veut rien révéler : la ressource est simplement introuvable pour cet utilisateur. GitHub fait pareil avec les dépôts privés.

**3. Comment empêches-tu un client de modifier un champ comme `status` ou `organizer` ?**
Par les groupes de dénormalisation : le champ n'a pas le groupe d'écriture, donc le Serializer l'ignore. Le statut ne change que via le workflow (opérations `/publish`, `/cancel`), le propriétaire est imposé par un processor à partir de l'utilisateur authentifié. Principe : ce que le serveur sait, le client ne l'envoie pas.

**4. À quoi sert `securityPostDenormalize` ?**
À vérifier un droit qui dépend **du contenu envoyé**. À la création d'un type de billet, il n'y a pas d'objet en base ; on désérialise d'abord le JSON (dont l'événement ciblé), puis on vérifie `EVENT_EDIT` sur cet événement. `security` est évalué avant, sur l'objet existant.

**5. Pourquoi mettre les règles de publication dans un guard de workflow plutôt que dans le contrôleur/processor ?**
Pour qu'elles s'appliquent quel que soit le chemin (API, commande console, test, futur back-office) et que `getEnabledTransitions()` reflète la réalité. Avec `addTransitionBlocker()`, on accumule toutes les raisons et on renvoie un 422 complet.

**6. Qu'est-ce que le problème N+1 et comment API Platform l'atténue ?**
Une requête pour la liste puis une par élément et par relation. API Platform ajoute des jointures (EagerLoadingExtension) pour les relations présentes dans les groupes de sérialisation ; le Paginator de Doctrine garde un nombre de requêtes fixe. On le vérifie dans le profiler, et on se méfie des méthodes calculées qui touchent une relation non jointe.

**7. Pourquoi stocker les dates en UTC ?**
Parce qu'une colonne `TIMESTAMP WITHOUT TIME ZONE` perd le décalage : 20 h à Tana deviendrait 20 h UTC. On convertit en UTC à l'écriture (type Doctrine personnalisé), on garde le fuseau IANA de l'événement pour l'affichage côté front.

**8. Quand écrire une contrainte personnalisée plutôt qu'un `Assert\Callback` ?**
Callback : règle simple qui n'utilise que l'objet. Contrainte + validateur : règle réutilisable, ou qui a besoin de services injectés (repository, horloge), ou qu'on veut tester isolément.

## Résumé du module

- Une ressource API Platform sérieuse a **plusieurs opérations** avec chacune sa sécurité, ses groupes et parfois son processor. Les actions métier (`/publish`, `/cancel`) sont des `Post` dédiés avec `read: true`, `status: 200` et `extraProperties`.
- Les **groupes de sérialisation** (`event:list`, `event:item`, `event:owner`, `event:write`) contrôlent ce qui sort et ce qui entre ; ils traversent les relations et s'appliquent aussi aux méthodes calculées.
- Les filtres **`QueryParameter`** se composent : `FreeTextQueryFilter(new OrFilter(new PartialSearchFilter()))` pour une recherche multi-champs en OU ; sans `OrFilter`, les conditions sont en ET.
- Le **propriétaire** est imposé par `AssignOwnerProcessor`, qui décore le `PersistProcessor` de Doctrine.
- Les **voters** décident sur un objet (propriété + statut) ; ils se composent entre eux via `AccessDecisionManagerInterface`.
- Les **extensions Doctrine** filtrent les lignes : catalogue public, back-office, brouillon invisible (404).
- Le **workflow** porte les règles de transition via un **guard listener** ; le processor transforme les bloqueurs en 422.
- Un **DTO d'entrée** sur une ressource à groupes par défaut a besoin de son propre groupe.
- La capacité est protégée à trois endroits : **contrainte de classe** `WithinVenueCapacity`, `Assert\Callback` sur `Event`, guard `over_capacity`.
- On **mesure** le N+1 dans le profiler au lieu de le supposer.
- 21 tests API documentent tout ça ; la suite passe à 61 tests (en comptant les cas des DataProviders).

## Mémo des commandes

| Besoin | Commande (depuis `api/`) |
|---|---|
| Installer Clock et Intl | `docker compose exec php composer require symfony/clock:8.1.* symfony/intl:8.1.*` |
| Générer / appliquer une migration | `docker compose exec php bin/console doctrine:migrations:diff` puis `... doctrine:migrations:migrate --no-interaction` |
| Vérifier le mapping | `docker compose exec php bin/console doctrine:schema:validate` |
| Lister les routes | `docker compose exec php bin/console debug:router` |
| Voir les voters | `docker compose exec php bin/console debug:container --tag=security.voter` |
| Dessiner le workflow | `docker compose exec php bin/console workflow:dump event_publishing` |
| Charger les fixtures | `docker compose exec php bin/console doctrine:fixtures:load --no-interaction` |
| Lancer un fichier de tests | `docker compose exec php php bin/phpunit tests/Api/Catalog` |
| Lancer un seul test | `docker compose exec php php bin/phpunit --filter testSearchAndFilters` |
| PHPStan | `docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G` |

## Exercices

Tous les exercices se font dans `D:\Projects\fety-tuto`, chacun sur sa branche (`git switch -c exo/4-1`, etc.) à partir de ton étape 4 terminée.

### Exercice 4.1 — Filtrer le catalogue par pays ⭐

**Objectif** : ajouter un paramètre de catalogue `country` (code ISO, ex. `MG`).

**Consignes** :
1. Dans l'opération `GetCollection` du catalogue (`Event`), ajoute un `QueryParameter` nommé `country`.
2. Choisis le bon filtre (égalité stricte) et la bonne propriété (à travers la salle).
3. Écris un test `testFilterByCountry` dans `EventCatalogTest` : deux événements publiés, l'un à Antananarivo (`MG`), l'autre à Paris (`FR`) ; `?country=MG` ne renvoie que le premier.

**Vérification** : le test passe ; `http://localhost/api/docs` montre le paramètre `country`.

### Exercice 4.2 — Prouver ce que le public ne voit pas ⭐

**Objectif** : écrire un test qui protège la confidentialité de la capacité de la salle.

**Consignes** :
1. Crée un événement publié dans une salle de 800 places, avec un type de billet.
2. En anonyme, `GET /api/events/{id}` : la clé `capacity` ne doit pas être présente dans `venue`.
3. En tant qu'organisateur propriétaire, `GET /api/organizer/events/{id}` : `venue.capacity` doit valoir 800.

**Indice** : quel groupe porte `capacity` ? Quelle opération le demande ?

**Vérification** : le test passe. Retire temporairement `event:owner` de `Venue::$capacity` : le test doit échouer (puis remets-le).

### Exercice 4.3 — Lire et corriger une extension buggée ⭐⭐

**Objectif** : repérer les erreurs classiques dans une extension Doctrine.

**Consignes** : un collègue propose cette extension pour cacher les salles « archivées ». Trouve au moins **trois** problèmes et réécris-la.

```php
final readonly class VenueArchivedExtension implements QueryCollectionExtensionInterface
{
    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $queryBuilder
            ->andWhere('o.archived = :archived')
            ->setParameter('archived', false);
    }
}
```

**Vérification** : compare avec le corrigé ; explique chaque problème en une phrase.

### Exercice 4.4 — Une règle de publication en plus ⭐⭐

**Objectif** : refuser la publication d'un événement dont la description fait moins de 50 caractères.

**Consignes** :
1. Ajoute la règle dans `EventWorkflowGuardListener::guardPublish()`, avec le code `description_too_short`.
2. Ne casse pas l'accumulation : la règle s'ajoute aux autres, elle ne remplace rien.
3. Écris un test API : un brouillon **sans billet** et avec une description de 10 caractères → `POST /publish` renvoie 422 avec **deux** violations (`no_ticket_type` et `description_too_short`).
4. Vérifie que les fixtures et les autres tests passent encore (les factories génèrent-elles des descriptions assez longues ?).

**Vérification** : `docker compose exec php php bin/phpunit tests/Api/Catalog` est vert.

### Exercice 4.5 — Supprimer une salle inutilisée ⭐⭐

**Objectif** : ajouter `DELETE /api/venues/{id}`, autorisé au créateur (ou admin) **seulement si aucun événement** n'utilise la salle.

**Consignes** :
1. Ajoute l'opération `Delete` sur `Venue` avec `security: "is_granted('VENUE_DELETE', object)"`.
2. Étends `VenueVoter` avec l'attribut `VENUE_DELETE` (réutilise la règle « créateur ou admin » et ajoute la condition « aucun événement »).
3. Écris deux tests : salle inutilisée → 204 ; salle utilisée par un événement → 403.

**Indice** : regarde comment `TicketTypeVoter` utilise `OrderItemRepository::count()`.

**Vérification** : les deux tests passent, `PromoCodeAndVenueTest` reste vert.

### Exercice 4.6 — Contrainte : fin des ventes avant la fin de l'événement ⭐⭐

**Objectif** : écrire une contrainte de classe `SalesEndBeforeEventEnd` sur `TicketType`.

**Consignes** :
1. Crée `api/src/Validator/SalesEndBeforeEventEnd.php` et son validateur.
2. Règle : si `salesEndAt` est renseigné et que l'événement a une date de fin, `salesEndAt` doit être ≤ `endsAt`. La violation est rattachée au chemin `salesEndAt`.
3. Si l'événement est absent, ne rien signaler.
4. Pose l'attribut sur `TicketType` et écris un test API (`POST /api/ticket_types` avec un `salesEndAt` postérieur à la fin → 422 sur `salesEndAt`).

**Vérification** : le test passe ; un billet sans `salesEndAt` est toujours accepté.

### Exercice 4.7 — Mesurer un N+1 ⭐

**Objectif** : provoquer volontairement un N+1, l'observer, puis l'expliquer.

**Consignes** :
1. Charge les fixtures. Ouvre `http://localhost/api/events?itemsPerPage=5` puis `?itemsPerPage=50`, et note le nombre de requêtes Doctrine dans le profiler.
2. Retire temporairement `event:list` de `Event::$ticketTypes`, **sans** toucher à `getMinPriceCents()` ni `isSoldOut()`. Recompte les requêtes pour 5 et 50 éléments.
3. Remets le code d'origine.
4. Réponds par écrit : pourquoi le nombre de requêtes a-t-il changé ? Que contient la réponse JSON dans la version modifiée ?

**Vérification** : compare ton explication avec le corrigé.

### Exercice 4.8 — Dupliquer un événement ⭐⭐⭐

**Objectif** : mini-projet complet. Ajouter `POST /api/events/{id}/duplicate`, qui crée un **brouillon** copie de l'événement pour l'organisateur (pratique pour une tournée).

**Consignes** :
1. Opération `Post` sur `Event` : `uriTemplate: '/events/{id}/duplicate'`, `status: 201`, `read: true`, `deserialize: false`, `validate: false`, sécurité `EVENT_MANAGE`, processor `DuplicateEventProcessor`, nom `event_duplicate`.
2. Le processor crée un nouvel `Event` : même salle, catégorie, description, fuseau, devise, image ; titre suffixé « (copie) » ; dates décalées de 7 jours ; organisateur = l'utilisateur connecté (pas forcément le même si un admin duplique… choisis et justifie) ; statut brouillon.
3. Il copie les types de billets (nom, description, prix, quota, max par commande, position), **sans** les ventes (`sold` reste 0) ni les dates de vente.
4. Il persiste la copie et la renvoie.
5. Tests : (a) le propriétaire duplique → 201, `status = draft`, même nombre de billets, `totalSold = 0` dans le back-office ; (b) un autre organisateur → 403 (ou 404 si l'original est un brouillon : pourquoi ?) ; (c) le slug de la copie est différent de l'original.

**Indice** : `Event::addTicketType()` relie le billet à l'événement. Le slug est généré par `EventSlugListener` au `prePersist`.

**Vérification** : les trois tests passent, PHPStan est vert.

## Corrigés

### Corrigé 4.1

Dans `api/src/Entity/Event.php`, tableau `parameters` du catalogue :

```php
                'country' => new QueryParameter(filter: new ExactFilter(), property: 'venue.country'),
```

Test dans `EventCatalogTest` :

```php
    public function testFilterByCountry(): void
    {
        $tana = VenueFactory::createOne(['city' => 'Antananarivo', 'country' => 'MG']);
        $paris = VenueFactory::createOne(['city' => 'Paris', 'country' => 'FR']);
        EventFactory::new()->published()->startingIn(5)->create(['title' => 'Hira Gasy', 'venue' => $tana]);
        EventFactory::new()->published()->startingIn(6)->create(['title' => 'Opéra', 'venue' => $paris]);

        $titles = array_column(static::client()->request('GET', '/api/events?country=MG')->toArray(), 'title');

        self::assertSame(['Hira Gasy'], $titles);
    }
```

`ExactFilter` et non `PartialSearchFilter` : un code pays est une valeur exacte ; `?country=M` ne doit pas renvoyer à la fois `MG` et `MA`.

### Corrigé 4.2

```php
    public function testVenueCapacityIsOnlyShownToTheOrganizer(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $event = EventFactory::new()->published()->startingIn(10)->create([
            'organizer' => $organizer,
            'venue' => VenueFactory::createOne(['capacity' => 800]),
        ]);
        TicketTypeFactory::createOne(['event' => $event, 'quota' => 100]);

        $public = static::client()->request('GET', '/api/events/'.$event->getId())->toArray();
        self::assertArrayNotHasKey('capacity', $public['venue']);

        $owner = static::clientAs($organizer)->request('GET', '/api/organizer/events/'.$event->getId())->toArray();
        self::assertSame(800, $owner['venue']['capacity']);
    }
```

`capacity` porte `event:owner`. Le `Get` public demande `['event:list', 'event:item']` ; l'opération `organizer_event` demande `['event:list', 'event:item', 'event:owner']`. Attention à l'ordre : on fait la requête anonyme **avant** `clientAs()`, à cause du client partagé.

### Corrigé 4.3

Problèmes :

1. **Pas de test sur `$resourceClass`** : l'extension s'applique à toutes les collections (`Event`, `PromoCode`…) et casse avec « has no field archived ».
2. **Alias `o` codé en dur** : l'alias racine est choisi par API Platform ; il faut `getRootAliases()[0]`.
3. **Nom de paramètre fixe `:archived`** : risque de collision avec un filtre ou une autre extension ; il faut `generateParameterName()`.
4. (Bonus) **Un admin** ne pourra jamais lister les salles archivées pour les restaurer ; à décider explicitement.

Version corrigée :

```php
final readonly class VenueArchivedExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private Security $security,
    ) {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (Venue::class !== $resourceClass || $this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $archived = $queryNameGenerator->generateParameterName('archived');

        $queryBuilder
            ->andWhere(\sprintf('%s.archived = :%s', $alias, $archived))
            ->setParameter($archived, false);
    }
}
```

### Corrigé 4.4

Dans `guardPublish()`, à la suite des autres règles (sans `return`) :

```php
        if (mb_strlen(trim($event->getDescription())) < 50) {
            $guardEvent->addTransitionBlocker(new TransitionBlocker(
                'La description doit faire au moins 50 caractères pour être publiée.',
                'description_too_short',
            ));
        }
```

`mb_strlen` et non `strlen` : « é » compte pour 2 octets en UTF-8.

Test :

```php
    public function testPublishingReportsEveryBrokenRule(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $event = EventFactory::new()->startingIn(10)->create(['organizer' => $organizer, 'description' => 'Trop court']);

        $response = static::clientAs($organizer)->request('POST', '/api/events/'.$event->getId().'/publish');

        self::assertResponseStatusCodeSame(422);
        $codes = array_column($response->toArray(false)['violations'], 'code');
        self::assertEqualsCanonicalizing(['no_ticket_type', 'description_too_short'], $codes);
    }
```

`toArray(false)` : sans `false`, le client de test lève une exception sur une réponse 4xx. Pour l'étape 4 : si `EventFactory` génère des descriptions courtes (par exemple une seule phrase de Faker), `testPublishingRequiresTicketTypesWithinCapacity` échouera. Corrige la factory (`self::faker()->paragraphs(2, true)` par exemple) plutôt que d'affaiblir la règle.

### Corrigé 4.5

Dans `Venue` : `new Delete(security: "is_granted('VENUE_DELETE', object)"),` (et `use ApiPlatform\Metadata\Delete;`).

`VenueVoter` modifié :

```php
final class VenueVoter extends Voter
{
    public const string EDIT = 'VENUE_EDIT';
    public const string DELETE = 'VENUE_DELETE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly EventRepository $events,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::EDIT, self::DELETE], true) && $subject instanceof Venue;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $isOwner = $this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])
            || ($subject->getCreatedBy()?->getId()->equals($user->getId()) ?? false);

        return match ($attribute) {
            self::EDIT => $isOwner,
            self::DELETE => $isOwner && 0 === $this->events->count(['venue' => $subject]),
            default => false,
        };
    }
}
```

Penser à mettre à jour l'annotation `@extends Voter<string, Venue>` pour PHPStan. Tests :

```php
    public function testAnUnusedVenueCanBeDeletedByItsCreator(): void
    {
        $creator = UserFactory::new()->organizer()->create();
        $used = VenueFactory::createOne(['createdBy' => $creator]);
        $unused = VenueFactory::createOne(['createdBy' => $creator]);
        EventFactory::createOne(['venue' => $used]);
        $client = static::clientAs($creator);

        $client->request('DELETE', '/api/venues/'.$used->getId());
        self::assertResponseStatusCodeSame(403);

        $client->request('DELETE', '/api/venues/'.$unused->getId());
        self::assertResponseStatusCodeSame(204);
    }
```

Ici, les deux requêtes utilisent la même identité : pas de problème de client partagé.

### Corrigé 4.6

`api/src/Validator/SalesEndBeforeEventEnd.php` :

```php
#[\Attribute(\Attribute::TARGET_CLASS)]
final class SalesEndBeforeEventEnd extends Constraint
{
    public string $message = 'Les ventes doivent se terminer avant la fin de l\'événement ({{ end }}).';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
```

`api/src/Validator/SalesEndBeforeEventEndValidator.php` :

```php
final class SalesEndBeforeEventEndValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof SalesEndBeforeEventEnd) {
            throw new UnexpectedTypeException($constraint, SalesEndBeforeEventEnd::class);
        }
        if (!$value instanceof TicketType) {
            throw new UnexpectedValueException($value, TicketType::class);
        }

        $salesEnd = $value->getSalesEndAt();
        $eventEnd = $value->getEvent()?->getEndsAt();
        if (null === $salesEnd || null === $eventEnd) {
            return;
        }

        if ($salesEnd > $eventEnd) {
            $this->context->buildViolation($constraint->message)
                ->atPath('salesEndAt')
                ->setParameter('{{ end }}', $eventEnd->format(\DATE_ATOM))
                ->addViolation();
        }
    }
}
```

Sur `TicketType` : `#[SalesEndBeforeEventEnd]` à côté de `#[WithinVenueCapacity]`. Test :

```php
    public function testSalesMustEndBeforeTheEvent(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $event = EventFactory::new()->startingIn(10)->create(['organizer' => $organizer]);

        static::clientAs($organizer)->request('POST', '/api/ticket_types', ['json' => [
            'event' => '/api/events/'.$event->getId(),
            'name' => 'Standard', 'priceCents' => 1000, 'quota' => 10,
            'salesEndAt' => $event->getEndsAt()?->modify('+1 day')->format(\DATE_ATOM),
        ]]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'salesEndAt']]]);
    }
```

Comparer deux `DateTimeImmutable` avec `>` compare des **instants**, quel que soit leur fuseau : pas besoin de convertir.

### Corrigé 4.7

Avec le code d'origine, le nombre de requêtes reste **stable** entre 5 et 50 éléments : `ticketTypes` est dans `event:list`, donc l'EagerLoadingExtension la joint ; `getMinPriceCents()` lit une collection déjà chargée.

Après avoir retiré `event:list` de `$ticketTypes` : la collection n'est plus jointe (elle n'est plus sérialisée, la clé `ticketTypes` disparaît du JSON), mais `getMinPriceCents()` et `isSoldOut()` sont toujours sérialisées et **parcourent** la collection. Doctrine la charge paresseusement, une requête `SELECT ... FROM ticket_types WHERE event_id = ?` **par événement**. Avec 5 éléments, ~5 requêtes en plus ; avec 50, ~50 en plus : c'est le N+1. Leçon : le chargement anticipé suit les **groupes des propriétés**, pas ce que tes méthodes calculées utilisent en cachette.
### Corrigé 4.8

Opération dans `Event` :

```php
        new Post(
            uriTemplate: '/events/{id}/duplicate',
            status: 201,
            description: 'Crée un brouillon copie de l\'événement (tournée, nouvelle date).',
            security: "is_granted('EVENT_MANAGE', object)",
            read: true,
            deserialize: false,
            validate: false,
            processor: DuplicateEventProcessor::class,
            name: 'event_duplicate',
        ),
```

`api/src/State/Event/DuplicateEventProcessor.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Event;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Event;
use App\Entity\TicketType;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProcessorInterface<Event, Event>
 */
final readonly class DuplicateEventProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Event
    {
        \assert($data instanceof Event);
        $user = $this->security->getUser();
        \assert($user instanceof User);

        $copy = (new Event())
            ->setOrganizer($data->getOrganizer() ?? $user)
            ->setVenue($data->getVenue())
            ->setTitle(mb_substr($data->getTitle().' (copie)', 0, 150))
            ->setDescription($data->getDescription())
            ->setCategory($data->getCategory())
            ->setStartsAt($data->getStartsAt()?->modify('+7 days'))
            ->setEndsAt($data->getEndsAt()?->modify('+7 days'))
            ->setTimezone($data->getTimezone())
            ->setCurrency($data->getCurrency())
            ->setCoverImageUrl($data->getCoverImageUrl());

        foreach ($data->getTicketTypes() as $original) {
            $copy->addTicketType((new TicketType())
                ->setName($original->getName())
                ->setDescription($original->getDescription())
                ->setPriceCents($original->getPriceCents())
                ->setQuota($original->getQuota())
                ->setMaxPerOrder($original->getMaxPerOrder())
                ->setPosition($original->getPosition()));
        }

        $this->entityManager->persist($copy);
        $this->entityManager->flush();

        return $copy;
    }
}
```

Choix pour l'organisateur : on garde l'**organisateur d'origine** (un admin qui duplique pour aider un organisateur ne doit pas devenir propriétaire). Le titre est tronqué à 150 caractères pour respecter `Length(max: 150)` (la validation est désactivée sur l'opération, mais la colonne SQL ferait échouer l'insertion). Les billets sont persistés grâce au `cascade: ['persist']` de `Event::$ticketTypes`. Vérifie dans ton entité que les setters utilisés renvoient bien `static` (c'est le cas dans Fety) et que `TicketType` a un `getPosition()`.

Tests :

```php
    public function testOrganizerDuplicatesAnEvent(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $event = EventFactory::new()->published()->startingIn(10)->create(['organizer' => $organizer]);
        $ticketType = TicketTypeFactory::createOne(['event' => $event, 'quota' => 50]);
        self::getContainer()->get(TicketTypeRepository::class)->reserve($ticketType, 5);
        $client = static::clientAs($organizer);

        $copy = $client->request('POST', '/api/events/'.$event->getId().'/duplicate')->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame('draft', $copy['status']);
        self::assertNotSame($event->getSlug(), $copy['slug']);

        $backOffice = $client->request('GET', '/api/organizer/events/'.$copy['id'])->toArray();
        self::assertCount(1, $backOffice['ticketTypes']);
        self::assertSame(0, $backOffice['totalSold']);
    }

    public function testAnotherOrganizerCannotDuplicate(): void
    {
        $published = EventFactory::new()->published()->startingIn(10)->create();
        $draft = EventFactory::new()->startingIn(10)->create();
        $client = static::clientAs(UserFactory::new()->organizer()->create());

        $client->request('POST', '/api/events/'.$published->getId().'/duplicate');
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', '/api/events/'.$draft->getId().'/duplicate');
        self::assertResponseStatusCodeSame(404);
    }
```

Pourquoi 404 pour le brouillon ? Parce que `read: true` charge l'objet en passant par `applyToItem()` de `EventVisibilityExtension` : pour un autre organisateur, le brouillon n'existe pas. Le voter n'est même pas consulté. C'est cohérent avec la section 8.3.
