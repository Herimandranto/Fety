# Module 8 — Statistiques organisateur & cache taggé

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - construire un **read model** avec API Platform : une ressource qui n'est pas une entité, alimentée par un *provider* ;
> - écrire des agrégats SQL professionnels avec DBAL : `COUNT(*) FILTER (...)`, `generate_series`, `AT TIME ZONE`, `date_bin` ;
> - mettre en cache des résultats coûteux dans un pool Symfony **taggé**, stocké dans PostgreSQL ;
> - invalider ce cache **après le COMMIT** (et comprendre la course qui apparaît si on le fait avant) ;
> - séparer ce qui peut être en cache (les ventes) de ce qui doit rester **en direct** (les entrées à la porte) ;
> - diagnostiquer et corriger un bug réel d'API Platform : l'IRI d'un utilisateur qui valait `/api/me` (commit `cced2cd`).
>
> **Prérequis** : Modules 2, 4, 5, 6, 7 (+ Tome 1, modules SQL / Doctrine et API Platform). **Durée estimée** : 7 heures. **Commit de référence** : `a9fb5d7` (+ correctif `cced2cd`).

## 1. Pourquoi cette étape ?

Jusqu'ici, Fety sait vendre : un client choisit des billets (Module 5), paie (Module 6), reçoit ses billets PDF et se fait scanner à la porte (Module 7). Mais un organisateur qui met en vente un concert veut surtout savoir **combien il a vendu**. Il ouvre son back-office et se pose des questions très concrètes :

- Combien de places vendues, combien encore bloquées par des paniers en attente de paiement, combien disponibles ?
- Quel chiffre d'affaires brut, combien remboursé, combien net ?
- Comment se répartissent les ventes par type de billet (Standard, VIP, Invitation) ?
- Comment évoluent les ventes jour après jour ? (pour savoir si sa campagne Facebook a marché)
- Le soir du concert : combien de personnes sont déjà entrées, combien manquent encore, à quel rythme arrivent-elles ?

On appelle cela un **tableau de bord** (*dashboard*). Il y en a deux dans Fety :

| Endpoint | Contenu |
|---|---|
| `GET /api/organizer/events/{id}/stats` | tableau de bord d'**un** événement |
| `GET /api/organizer/stats` | synthèse de **tous** les événements de l'organisateur connecté |

### 1.1 La façon naïve, et pourquoi elle casse

La première idée d'un junior est souvent la suivante : charger les entités et compter en PHP.

> [!EXEMPLE]
> ```php
> // NE PAS FAIRE : version naïve
> $orders = $orderRepository->findBy(['event' => $event]);
> $sold = 0;
> $revenue = 0;
> foreach ($orders as $order) {
>     if (OrderStatus::Paid === $order->getStatus()) {
>         foreach ($order->getItems() as $item) {   // 1 requête par commande (N+1)
>             $sold += $item->getQuantity();
>         }
>         $revenue += $order->getTotalCents();
>     }
> }
> ```

Avec 30 commandes en développement, c'est instantané. Avec 8 000 commandes pour un grand festival à Antananarivo, voici ce qui se passe :

1. Doctrine **hydrate** 8 000 objets `Order` (l'**hydratation** est la transformation d'une ligne SQL en objet PHP : c'est lent et ça consomme de la mémoire) ;
2. chaque `getItems()` déclenche une requête : c'est le problème **N+1** que tu as vu au Module 4 ;
3. la mémoire PHP explose (limite de 128 ou 256 Mo), la requête HTTP met plusieurs secondes.

Or PostgreSQL sait compter, sommer et grouper des millions de lignes en quelques millisecondes. La règle professionnelle est donc : **les agrégats se calculent dans la base, en SQL**. PHP ne reçoit que le résultat : quelques lignes.

### 1.2 Deuxième problème : la fréquence

Même rapides, ces requêtes ont un coût. Un organisateur garde souvent son tableau de bord ouvert et le rafraîchit. Le front (Module 10) le recharge à chaque visite. Si 200 organisateurs font cela, la base calcule 200 fois les mêmes chiffres… qui n'ont pas changé depuis la dernière commande.

D'où l'idée du **cache** : on garde le résultat calculé, et on le ressert tant qu'il est juste. Toute la difficulté est dans « tant qu'il est juste ». Il existe une phrase célèbre en informatique : *« Il n'y a que deux choses difficiles : l'invalidation de cache et nommer les choses. »* Ce module traite les deux.

### 1.3 Troisième problème : ce qui ne doit pas être en cache

Le soir du concert, l'organisateur regarde les entrées **en direct** : chaque scan à la porte doit apparaître tout de suite. Si on met ce chiffre en cache, il voit « 312 entrées » alors que 400 personnes sont déjà dans la salle. Donc on va **découper** le tableau de bord :

- les **ventes** (qui ne changent qu'avec une commande) : en cache ;
- les **entrées** (qui changent à chaque scan) : toujours lues en direct, avec une requête indexée très légère.

### 1.4 Ce que tu vas construire

```text
   GET /api/organizer/events/{id}/stats
                 |
                 v
     +------------------------+        +---------------------------+
     |  EventStatsProvider    |        |   StatsCache (pool taggé) |
     |  (API Platform)        |------->|   table cache_items       |
     +------------------------+  get   +---------------------------+
          |              |                 | miss : calcule
          |              |                 v
          |              |        +---------------------------+
          |              +------->|  StatsQueries (DBAL, SQL) |
          |    attendance (live)  +---------------------------+
          v
     EventStats (DTO ApiResource) --> JSON

   Écritures (commande, paiement, remboursement...)
          |
          v
   StatsCacheInvalidator (listener Doctrine) : note les tags "sales"
          |
          v  plus tard, APRÈS commit
   kernel.response / fin de message worker / fin de commande console
          |
          v
   invalidateTags([event-..., organizer-...])
```

### 1.5 Les fichiers de l'étape

Voici la liste des fichiers ajoutés ou modifiés par le commit `a9fb5d7` côté métier (on laisse de côté `composer.lock`, `config/reference.php` et `.gitlab-ci.yml`, qui seront traités au Module 9) :

```bash
git show a9fb5d7 --stat
```

Résultat attendu (extrait) :

```text
 api/config/packages/cache.yaml                     |  26 +-
 api/config/packages/messenger.yaml                 |   7 +
 api/migrations/Version20261130134655.php           |  29 +
 api/src/ApiResource/EventStats.php                 |  48 ++
 api/src/ApiResource/OrganizerDashboard.php         |  44 ++
 api/src/State/Stats/EventStatsProvider.php         |  68 +++
 api/src/State/Stats/OrganizerDashboardProvider.php |  55 ++
 api/src/Stats/Attendance.php                       |  27 +
 api/src/Stats/CheckInSlot.php                      |  15 +
 api/src/Stats/DailySales.php                       |  21 +
 api/src/Stats/InvalidateStatsMiddleware.php        |  35 ++
 api/src/Stats/Ratio.php                            |  14 +
 api/src/Stats/RevenueByCurrency.php                |  17 +
 api/src/Stats/SalesFigures.php                     |  28 +
 api/src/Stats/SalesSummary.php                     |  33 ++
 api/src/Stats/StatsCache.php                       |  59 ++
 api/src/Stats/StatsCacheInvalidator.php            | 101 ++++
 api/src/Stats/StatsQueries.php                     | 298 ++++++++++
 api/src/Stats/TicketTypeSales.php                  |  25 +
 api/src/Stats/UpcomingEvent.php                    |  18 +
 api/tests/Api/Stats/StatsTest.php                  | 230 ++++++++
```

Dans ton dépôt `fety-tuto`, crée une branche pour l'étape :

```bash
cd D:\Projects\fety-tuto
git switch -c etape-08-stats
```

On construit dans cet ordre : (2) les objets résultats, (3) les requêtes SQL, (4) les ressources API Platform et leurs providers, (5) le cache, (6) l'invalidation, (7) les tests, (8) le correctif IRI.

## 2. Le read model : des objets qui décrivent la réponse

### 2.1 Read model, écriture et lecture séparées

Toutes les ressources que tu as exposées jusqu'ici étaient des **entités** Doctrine : `Event`, `Order`, `TicketType`… API Platform les lit et les écrit directement. Un tableau de bord est différent :

- il n'est **jamais écrit** par un client ;
- il ne correspond à **aucune table** : c'est un calcul sur plusieurs tables ;
- sa forme est dictée par l'écran qui l'affiche, pas par le modèle de domaine.

On appelle cela un **read model** (modèle de lecture) : une représentation des données taillée pour la lecture. C'est l'idée de base de **CQRS** (*Command Query Responsibility Segregation*) : le côté « écriture » (les commandes, avec leurs règles, leurs verrous, leurs workflows) et le côté « lecture » (les écrans) n'ont pas besoin du même modèle. Fety n'applique pas un CQRS complet (une seule base, pas d'événements de domaine), mais il en prend l'idée utile : **les statistiques ont leurs propres classes et leurs propres requêtes**.

> [!ANALOGIE]
> Le grand livre de la caisse d'un épicier (le modèle d'écriture) note chaque vente, ligne par ligne. Le soir, l'épicier ne relit pas tout le livre : il regarde un petit tableau « ventes du jour par produit » (le modèle de lecture). Les deux décrivent la même réalité, mais pas sous la même forme.

### 2.2 Les objets valeur du dossier `api/src/Stats`

Chaque bloc du tableau de bord est un petit objet PHP `final readonly`. Un **objet valeur** (*value object*) est un objet sans identité, défini uniquement par ses valeurs, et immuable : on ne le modifie pas, on en crée un autre. `readonly` (PHP 8.2) garantit l'immuabilité : chaque propriété ne peut être écrite qu'une fois, dans le constructeur.

Crée le dossier `api/src/Stats` puis les fichiers suivants. Commence par le plus simple, `api/src/Stats/Ratio.php` :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

final class Ratio
{
    /** $part / $whole between 0 and 1, 4 decimals; 0 when there is nothing to divide. */
    public static function of(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole, 4) : 0.0;
    }
}
```

Pourquoi une classe pour une division ? Parce que le calcul « taux de remplissage » apparaît à **quatre** endroits (événement, type de billet, prochain événement, taux d'entrée). Sans fonction commune, l'un des quatre oubliera un jour le cas `0` et lèvera `DivisionByZeroError` sur un événement sans quota. Et l'arrondi à 4 décimales (`0.3333`) est le même partout : les tests peuvent comparer des valeurs exactes.

`api/src/Stats/SalesSummary.php` est le résumé chiffré d'un événement :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * Money definitions:
 *  - grossCents    every order that was ever paid (paid + later refunded)
 *  - refundedCents given back (refunded orders)
 *  - netCents      kept: grossCents - refundedCents
 *  - discountCents promo code discounts on the orders still paid
 */
final readonly class SalesSummary
{
    public function __construct(
        /** Sum of the ticket type quotas. */
        public int $capacity,
        public int $sold,
        public int $held,
        public int $available,
        /** sold / capacity */
        public float $fillRate,
        /** @var array<string, int> number of orders per status (all statuses present) */
        public array $orders,
        public int $grossCents,
        public int $refundedCents,
        public int $netCents,
        public int $discountCents,
        public int $averageOrderCents,
    ) {
    }
}
```

Regarde le commentaire de classe : il **définit** les mots « brut », « remboursé », « net ». Ce n'est pas du luxe. Dans une vraie entreprise, le jour où le comptable et l'organisateur ne trouvent pas le même chiffre, la première question sera « qu'est-ce que tu appelles le chiffre d'affaires ? ». Ici la réponse est écrite à côté du code :

- **brut** (`grossCents`) : tout ce qui a été encaissé un jour, y compris ce qui a été remboursé ensuite ;
- **remboursé** (`refundedCents`) : ce qui a été rendu ;
- **net** (`netCents`) : ce qui reste, donc brut − remboursé.

Rappel du Module 2 : tous les montants sont des **entiers en centimes** (`2500` = 25,00 €). Jamais de `float` pour de l'argent : `0.1 + 0.2` ne vaut pas `0.3` en virgule flottante.

`api/src/Stats/TicketTypeSales.php` donne une ligne par type de billet :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

final readonly class TicketTypeSales
{
    public function __construct(
        public string $id,
        public string $name,
        public int $priceCents,
        public int $quota,
        /** Seats of paid orders. */
        public int $sold,
        /** Seats held by orders waiting for payment. */
        public int $held,
        public int $available,
        /** sold / quota */
        public float $fillRate,
        /** Before order-level discounts. */
        public int $revenueCents,
    ) {
    }
}
```

`api/src/Stats/DailySales.php` est un point du graphique des ventes :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

/**
 * One day of the sales chart, in the event's time zone. Days without sales
 * are present with zeros: the front draws the series as is.
 */
final readonly class DailySales
{
    public function __construct(
        /** Y-m-d */
        public string $date,
        public int $orders,
        public int $tickets,
        public int $revenueCents,
    ) {
    }
}
```

Note la phrase « Days without sales are present with zeros ». C'est une décision de **contrat d'API** : le front n'a pas à boucher les trous. Si lundi a 3 ventes, mardi 0 et mercredi 5, l'API renvoie trois points, pas deux. On verra en section 3 comment SQL fabrique ces jours vides.

`api/src/Stats/SalesFigures.php` regroupe la partie **mise en cache** :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

use ApiPlatform\Metadata\ApiProperty;

/**
 * The cached part of an event's statistics: everything that only changes
 * when an order or a ticket type changes.
 */
final readonly class SalesFigures
{
    public function __construct(
        #[ApiProperty(genId: false)]
        public SalesSummary $summary,
        /** @var list<TicketTypeSales> */
        #[ApiProperty(genId: false)]
        public array $ticketTypes,
        /** @var list<DailySales> */
        #[ApiProperty(genId: false)]
        public array $salesByDay,
        /** When these figures were computed (they may come from the cache). */
        public \DateTimeImmutable $computedAt,
    ) {
    }
}
```

Deux détails importants :

- `computedAt` dit **quand** les chiffres ont été calculés. Si l'objet sort du cache, cette date est ancienne : le front peut afficher « chiffres de 14 h 02 ». C'est aussi ce qui permet au test de vérifier qu'une réponse vient du cache (section 7).
- `#[ApiProperty(genId: false)]` : en JSON-LD, API Platform donne un `@id` à chaque objet imbriqué. Pour un objet sans identité propre, il fabrique un **nœud anonyme** (*blank node*) du genre `"@id": "/.well-known/genid/3f2a..."`. Ces identifiants inutiles changent à chaque appel et polluent la réponse. `genId: false` les supprime.

`api/src/Stats/Attendance.php` est la partie **en direct** :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

use ApiPlatform\Metadata\ApiProperty;

/**
 * Door figures. Never cached: during the event the organizer watches them
 * live, and one indexed query (tickets.event_id, status) is cheap.
 */
final readonly class Attendance
{
    public function __construct(
        /** Valid + used tickets (cancelled ones excluded). */
        public int $ticketsIssued,
        public int $checkedIn,
        public int $notYetArrived,
        public float $checkInRate,
        public ?\DateTimeImmutable $lastCheckInAt,
        /** @var list<CheckInSlot> */
        #[ApiProperty(genId: false)]
        public array $checkInsBySlot,
    ) {
    }
}
```

Et son tranche horaire, `api/src/Stats/CheckInSlot.php` :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

/** Entries scanned during a 15-minute slot starting at $startsAt (UTC). */
final readonly class CheckInSlot
{
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public int $entries,
    ) {
    }
}
```

Pour la synthèse organisateur, deux objets encore. `api/src/Stats/RevenueByCurrency.php` :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

/** Amounts in different currencies are never added together. */
final readonly class RevenueByCurrency
{
    public function __construct(
        public string $currency,
        public int $paidOrders,
        public int $netCents,
        public int $refundedCents,
    ) {
    }
}
```

Le commentaire « Amounts in different currencies are never added together » est une règle métier essentielle. Un organisateur qui vend un concert à Paris en EUR et un autre à Antananarivo en MGA ne peut pas additionner 5 000 centimes d'euro et 5 000 ariary. On renvoie donc **une ligne par devise**.

`api/src/Stats/UpcomingEvent.php` :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

final readonly class UpcomingEvent
{
    public function __construct(
        public string $id,
        public string $title,
        public \DateTimeImmutable $startsAt,
        public int $capacity,
        public int $sold,
        public float $fillRate,
    ) {
    }
}
```

> [!NOTE]
> Pourquoi ces classes sont dans `App\Stats` et pas dans `App\ApiResource` ? Seules les deux classes racines (`EventStats`, `OrganizerDashboard`) sont des ressources API Platform, avec une URL. Les autres sont des morceaux de réponse, sans opération propre. Les mettre dans `ApiResource` ferait croire qu'elles ont leur propre endpoint.

**Point de contrôle** : à ce stade, rien n'est branché. Vérifie juste que la syntaxe est bonne :

```bash
cd api
docker compose exec php vendor/bin/phpstan analyse src/Stats --memory-limit=1G
```

Résultat attendu :

```text
 [OK] No errors
```

## 3. Les requêtes SQL agrégées avec DBAL

Toutes les requêtes vivent dans un seul fichier, `api/src/Stats/StatsQueries.php`. On va le construire méthode par méthode, en expliquant **chaque ligne de SQL**. Prends ton temps sur cette section : c'est elle qu'on te demandera de reproduire en entretien.

### 3.1 Pourquoi DBAL et pas Doctrine ORM ?

Rappel — Tome 1, module Doctrine : Doctrine a deux couches. **DBAL** (*Database Abstraction Layer*) envoie du SQL et renvoie des tableaux. **L'ORM**, au-dessus, transforme ces tableaux en objets (entités) et suit leurs modifications. Pour un agrégat, on ne veut pas d'entité : on veut des nombres. DBAL est donc l'outil juste : pas d'hydratation, pas d'*unit of work*, juste `fetchAssociative()` (une ligne en tableau associatif), `fetchAllAssociative()` (toutes les lignes), `fetchOne()` (une seule valeur) et `fetchAllKeyValue()` (un tableau `colonne1 => colonne2`).

On aurait pu écrire du DQL avec `SUM(CASE WHEN ...)`. Mais le DQL ne connaît ni `FILTER`, ni `generate_series`, ni `date_bin`, ni `AT TIME ZONE` : ce sont des fonctions propres à PostgreSQL. Fety assume ce choix : la base **est** PostgreSQL 16 (Module 1), autant utiliser ses forces.

### 3.2 L'en-tête de la classe

```php
<?php

declare(strict_types=1);

namespace App\Stats;

use App\Entity\Event;
use App\Entity\User;
use App\Enum\EventStatus;
use App\Enum\OrderStatus;
use App\Enum\TicketStatus;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Read side of the back-office: plain SQL aggregates (GROUP BY, FILTER,
 * generate_series), one round trip per block, whatever the number of orders.
 * Loading entities to count them in PHP would hydrate thousands of objects.
 *
 * Status values are inlined from the enums (constants of the code, never user
 * input); every user value goes through a bound parameter.
 */
final readonly class StatsQueries
{
    private const string PAID = OrderStatus::Paid->value;
    private const string PENDING = OrderStatus::Pending->value;
    private const string REFUNDED = OrderStatus::Refunded->value;

    public function __construct(
        private Connection $db,
        private ClockInterface $clock,
    ) {
    }
```

Trois choses à retenir.

**Les statuts sont écrits dans le SQL, les valeurs utilisateur sont des paramètres.** Tu vas voir des choses comme `WHERE o.status = '{$paid}'`. Est-ce une injection SQL ? Non, et le commentaire explique pourquoi : `$paid` vient d'une **constante du code** (`OrderStatus::Paid->value`, c'est-à-dire `'paid'`), jamais d'une saisie. En revanche, l'identifiant de l'événement, de l'organisateur, le fuseau horaire passent **toujours** par un **paramètre lié** (`:event`, `:organizer`, `:tz`). Un paramètre lié est envoyé à PostgreSQL séparément du texte SQL : il ne peut jamais être interprété comme du code. Retiens la règle : *on n'interpole que ce que le code contrôle à 100 %*.

**Les typed class constants** (`private const string PAID`) sont une nouveauté de PHP 8.3 : le type de la constante est déclaré. On les utilise parce qu'une constante peut être initialisée avec la valeur d'un enum (`OrderStatus::Paid->value`) : si quelqu'un renomme le cas de l'enum, PHPStan et PHP le verront.

**`ClockInterface`** : rappel du Module 5 — on ne fait jamais `new \DateTimeImmutable()` dans un service, on demande l'heure à l'horloge injectée. En test, on peut la figer (`ClockSensitiveTrait`).

### 3.3 Le point d'entrée : `salesFigures()`

```php
    public function salesFigures(Event $event): SalesFigures
    {
        $eventId = $event->getId()->toRfc4122();
        $ticketTypes = $this->ticketTypeSales($eventId);

        return new SalesFigures(
            summary: $this->summary($eventId, $ticketTypes),
            ticketTypes: $ticketTypes,
            salesByDay: $this->salesByDay($eventId, $event->getTimezone()),
            computedAt: $this->clock->now(),
        );
    }
```

`toRfc4122()` convertit l'UUID en chaîne standard `01936f7e-....` (rappel Module 2 : les identifiants sont des UUID v7, stockés en type `uuid` natif de PostgreSQL). Remarque que `summary()` reçoit les lignes par type de billet déjà calculées : on ne refait pas le calcul des places, on additionne en PHP **quelques lignes** (une par type de billet, en général moins de 10). Additionner 5 nombres en PHP, c'est très bien. Additionner 8 000 commandes en PHP, non.

### 3.4 Requête 1 — les ventes par type de billet (`FILTER`)

```php
    /**
     * One row per ticket type. ticket_types.sold counts paid AND held seats
     * (it is the anti-oversell counter); the split comes from the orders.
     *
     * @return list<TicketTypeSales>
     */
    private function ticketTypeSales(string $eventId): array
    {
        $paid = self::PAID;
        $pending = self::PENDING;

        $rows = $this->db->fetchAllAssociative(
            "SELECT tt.id, tt.name, tt.price_cents, tt.quota,
                    COALESCE(SUM(oi.quantity) FILTER (WHERE o.status = '{$paid}'), 0) AS sold,
                    COALESCE(SUM(oi.quantity) FILTER (WHERE o.status = '{$pending}'), 0) AS held,
                    COALESCE(SUM(oi.quantity * oi.unit_price_cents) FILTER (WHERE o.status = '{$paid}'), 0) AS revenue_cents
             FROM ticket_types tt
             LEFT JOIN order_items oi ON oi.ticket_type_id = tt.id
             LEFT JOIN orders o ON o.id = oi.order_id
             WHERE tt.event_id = :event
             GROUP BY tt.id
             ORDER BY tt.position, tt.name",
            ['event' => $eventId],
        );
```

Le commentaire de méthode contient un piège réel. La colonne `ticket_types.sold` existe déjà (Module 2) : c'est le **compteur anti-survente**, incrémenté atomiquement par `reserve()` dès qu'une commande bloque des places, **payée ou non**. Elle mélange donc « vendu » et « bloqué ». Pour le tableau de bord, on veut séparer les deux : on recompte à partir des commandes.

Lisons la requête ligne par ligne.

- `SELECT tt.id, tt.name, tt.price_cents, tt.quota,` : les colonnes du type de billet, qu'on renvoie telles quelles.
- `COALESCE(SUM(oi.quantity) FILTER (WHERE o.status = 'paid'), 0) AS sold,` : c'est le cœur. Décomposons de l'intérieur vers l'extérieur :
  - `SUM(oi.quantity)` additionne les quantités des lignes de commande du groupe ;
  - `FILTER (WHERE o.status = 'paid')` restreint **cette somme seulement** aux lignes dont la commande est payée. Le **FILTER** est une clause SQL standard (SQL:2003) que PostgreSQL supporte depuis la version 9.4 : il s'applique à **un agrégat**, pas à toute la requête ;
  - `COALESCE(..., 0)` : si aucune ligne ne passe le filtre, `SUM` renvoie `NULL` (et non `0` !). `COALESCE(a, b)` renvoie le premier argument non nul. Sans lui, un type de billet sans vente renverrait `null`.
- `... FILTER (WHERE o.status = 'pending') AS held,` : même principe pour les places bloquées par des commandes en attente de paiement.
- `SUM(oi.quantity * oi.unit_price_cents) FILTER (...) AS revenue_cents` : le chiffre d'affaires du type de billet. On multiplie par `unit_price_cents`, le prix **copié dans la ligne au moment de la commande** (Module 5), pas par `tt.price_cents` : si l'organisateur change le prix demain, les ventes passées ne changent pas.
- `FROM ticket_types tt` : on part des **types de billet**, pas des commandes. Pourquoi ? Pour qu'un type de billet sans aucune vente apparaisse quand même (avec des zéros).
- `LEFT JOIN order_items oi ON oi.ticket_type_id = tt.id` : `LEFT JOIN` garde le type de billet même s'il n'a aucune ligne de commande ; les colonnes `oi.*` valent alors `NULL`. Un `JOIN` simple (*inner join*) l'aurait fait disparaître.
- `LEFT JOIN orders o ON o.id = oi.order_id` : on rattache chaque ligne à sa commande pour connaître son statut.
- `WHERE tt.event_id = :event` : seulement les types de billet de cet événement. `:event` est un paramètre lié.
- `GROUP BY tt.id` : une ligne de résultat par type de billet. Pourquoi peut-on sélectionner `tt.name` sans le mettre dans le `GROUP BY` ? Parce que `tt.id` est la **clé primaire** : PostgreSQL sait que toutes les colonnes de `tt` sont déterminées par elle (dépendance fonctionnelle).
- `ORDER BY tt.position, tt.name` : l'ordre d'affichage choisi par l'organisateur, puis le nom pour départager.

> [!ASTUCE]
> Sans `FILTER`, on écrivait (et tu le verras dans du vieux code) :
> `SUM(CASE WHEN o.status = 'paid' THEN oi.quantity ELSE 0 END)`.
> C'est équivalent, portable sur MySQL, mais moins lisible. Avec `FILTER`, trois agrégats aux conditions différentes se calculent **en une seule passe** sur les lignes : c'est la vraie force de la clause.

Un piège classique du `LEFT JOIN` + `FILTER` : pourquoi ne pas avoir mis `AND o.status IN ('paid','pending')` dans le `WHERE` ? Parce qu'un `WHERE` sur une colonne de la table jointe à droite **annule** le `LEFT JOIN` : les types de billet sans commande ont `o.status = NULL`, ils seraient éliminés. Le filtrage par agrégat (`FILTER`) évite ce piège.

La suite de la méthode transforme les lignes en objets :

```php
        return array_map(static function (array $row): TicketTypeSales {
            $quota = (int) $row['quota'];
            $sold = (int) $row['sold'];
            $held = (int) $row['held'];

            return new TicketTypeSales(
                id: (string) $row['id'],
                name: (string) $row['name'],
                priceCents: (int) $row['price_cents'],
                quota: $quota,
                sold: $sold,
                held: $held,
                available: max(0, $quota - $sold - $held),
                fillRate: Ratio::of($sold, $quota),
                revenueCents: (int) $row['revenue_cents'],
            );
        }, $rows);
    }
```

Les `(int)` ne sont pas décoratifs : le pilote PDO PostgreSQL renvoie les résultats de `SUM` sous forme de **chaînes** (`"5"`), parce qu'un `bigint` ou un `numeric` peut dépasser la taille d'un entier PHP. On convertit explicitement. `max(0, ...)` protège d'un nombre négatif si l'organisateur a baissé un quota (le Module 4 l'interdit en dessous des vendus, mais la défense en profondeur ne coûte rien).

### 3.5 Requête 2 — le résumé (`GROUP BY status`)

```php
    /**
     * @param list<TicketTypeSales> $ticketTypes
     */
    private function summary(string $eventId, array $ticketTypes): SalesSummary
    {
        $orders = array_fill_keys(array_map(static fn (OrderStatus $s): string => $s->value, OrderStatus::cases()), 0);
        $totals = $discounts = [];

        foreach ($this->db->fetchAllAssociative(
            'SELECT status, COUNT(*) AS orders, SUM(total_cents) AS total_cents, SUM(discount_cents) AS discount_cents
             FROM orders WHERE event_id = :event GROUP BY status',
            ['event' => $eventId],
        ) as $row) {
            $status = (string) $row['status'];
            $orders[$status] = (int) $row['orders'];
            $totals[$status] = (int) $row['total_cents'];
            $discounts[$status] = (int) $row['discount_cents'];
        }
```

La requête est simple :

- `SELECT status, COUNT(*) AS orders, SUM(total_cents) AS total_cents, SUM(discount_cents) AS discount_cents` : pour chaque statut, le nombre de commandes, la somme des totaux, la somme des remises ;
- `FROM orders WHERE event_id = :event` : les commandes de l'événement ;
- `GROUP BY status` : au plus cinq lignes (`pending`, `paid`, `cancelled`, `expired`, `refunded`).

Le détail intéressant est **avant** la requête : `array_fill_keys(... OrderStatus::cases() ..., 0)` crée un tableau avec **tous** les statuts à zéro. Pourquoi ? Si aucune commande n'a expiré, SQL ne renvoie pas de ligne `expired`. Sans ce pré-remplissage, la clé `expired` serait absente du JSON et le front devrait tester son existence. Règle de contrat : *une clé documentée est toujours présente*. Le commentaire de `SalesSummary` le dit : « all statuses present ».

Puis le calcul final :

```php
        $capacity = $sold = $held = 0;
        foreach ($ticketTypes as $ticketType) {
            $capacity += $ticketType->quota;
            $sold += $ticketType->sold;
            $held += $ticketType->held;
        }

        $net = $totals[self::PAID] ?? 0;
        $refunded = $totals[self::REFUNDED] ?? 0;

        return new SalesSummary(
            capacity: $capacity,
            sold: $sold,
            held: $held,
            available: max(0, $capacity - $sold - $held),
            fillRate: Ratio::of($sold, $capacity),
            orders: $orders,
            grossCents: $net + $refunded,
            refundedCents: $refunded,
            netCents: $net,
            discountCents: $discounts[self::PAID] ?? 0,
            averageOrderCents: $orders[self::PAID] > 0 ? intdiv($net, $orders[self::PAID]) : 0,
        );
    }
```

On retrouve les définitions du commentaire : brut = payé + remboursé, net = payé. Le panier moyen utilise `intdiv()` (division entière) : on reste en centimes entiers.

> [!NOTE]
> Pourquoi le net est-il la somme des commandes `paid` et non « brut − remboursé » calculé autrement ? Parce que dans Fety un remboursement est **total** (Module 6) : une commande remboursée passe entièrement au statut `refunded`. Si tu ajoutes un jour des remboursements partiels, ces définitions devront changer — c'est justement pour cela qu'elles sont écrites noir sur blanc.

### 3.6 Requête 3 — les ventes par jour (`AT TIME ZONE` + `generate_series`)

C'est la requête la plus riche du module.

```php
    /**
     * Paid orders grouped by day of payment in the event's time zone (a sale
     * at 23:30 in Paris belongs to that evening, not to the next UTC day).
     * generate_series fills the days without sales.
     *
     * @return list<DailySales>
     */
    private function salesByDay(string $eventId, string $timezone): array
    {
        $paid = self::PAID;

        $rows = $this->db->fetchAllAssociative(
            "WITH daily AS (
                SELECT (o.paid_at AT TIME ZONE 'UTC' AT TIME ZONE :tz)::date AS day,
                       COUNT(*) AS orders,
                       SUM((SELECT SUM(oi.quantity) FROM order_items oi WHERE oi.order_id = o.id)) AS tickets,
                       SUM(o.total_cents) AS revenue_cents
                FROM orders o
                WHERE o.event_id = :event AND o.status = '{$paid}'
                GROUP BY day
            )
            SELECT d::date AS day,
                   COALESCE(daily.orders, 0) AS orders,
                   COALESCE(daily.tickets, 0) AS tickets,
                   COALESCE(daily.revenue_cents, 0) AS revenue_cents
            FROM generate_series((SELECT MIN(day) FROM daily), (SELECT MAX(day) FROM daily), INTERVAL '1 day') AS d
            LEFT JOIN daily ON daily.day = d::date
            ORDER BY d",
            ['event' => $eventId, 'tz' => $timezone],
        );
```

#### Le problème des fuseaux horaires

Rappel du Module 2 : toutes les dates de Fety sont stockées **en UTC**, dans des colonnes `TIMESTAMP` **sans** fuseau (`timestamp without time zone`), grâce au type Doctrine maison `UtcDateTimeImmutableType`. C'est la bonne pratique : une seule référence, pas d'ambiguïté. Mais un **jour** n'existe que dans un fuseau donné.

Prends une vente payée le 1er novembre à **23 h 30 UTC**. À Paris (UTC+1 en hiver), il est déjà **00 h 30 le 2 novembre**. À Antananarivo (UTC+3), il est **02 h 30 le 2 novembre**. Pour l'organisateur d'un concert à Paris, cette vente appartient au 2 novembre. Si on groupe par jour UTC, le graphique ment.

Chaque événement a donc une colonne `timezone` (par exemple `Europe/Paris` ou `Indian/Antananarivo`), et la requête regroupe par jour **dans ce fuseau**.

#### `AT TIME ZONE`, deux fois

`o.paid_at AT TIME ZONE 'UTC' AT TIME ZONE :tz` peut surprendre : pourquoi deux fois ? Parce que `AT TIME ZONE` ne fait **pas la même chose** selon le type de ce qu'on lui donne :

| Entrée | `x AT TIME ZONE 'Z'` donne | Sens |
|---|---|---|
| `timestamp` (sans fuseau) | `timestamptz` | « cette heure murale est une heure de la zone Z », on obtient un **instant** absolu |
| `timestamptz` (instant) | `timestamp` (sans fuseau) | « quelle heure affiche une horloge de la zone Z à cet instant ? » |

Déroulons sur l'exemple, avec `:tz = 'Europe/Paris'` :

```text
o.paid_at                                    2026-11-01 23:30:00        (timestamp, UTC "nu")
  AT TIME ZONE 'UTC'                         2026-11-01 23:30:00+00     (timestamptz : un instant)
  AT TIME ZONE 'Europe/Paris'                2026-11-02 00:30:00        (heure murale de Paris)
  ::date                                     2026-11-02                 (le jour à Paris)
```

1. Le premier `AT TIME ZONE 'UTC'` dit à PostgreSQL : « la valeur stockée est une heure UTC ». On obtient un instant précis.
2. Le second `AT TIME ZONE :tz` convertit cet instant en heure locale de l'événement.
3. `::date` est la syntaxe PostgreSQL de **conversion de type** (*cast*), équivalente à `CAST(... AS date)` : on garde le jour, on jette l'heure.

Si tu n'écris qu'un seul `AT TIME ZONE :tz` sur un `timestamp` sans fuseau, PostgreSQL fait l'inverse de ce que tu veux : il considère que `23:30` est une heure **de Paris** et renvoie l'instant UTC correspondant (`22:30+00`). Le jour serait faux une heure par jour. C'est un bug silencieux, très fréquent.

PostgreSQL gère aussi l'heure d'été : `Europe/Paris` est UTC+2 en été, UTC+1 en hiver ; la base connaît les règles (base de données IANA des fuseaux). C'est pour cela qu'on stocke un **nom de zone** (`Europe/Paris`) et pas un décalage fixe (`+01:00`).

#### La CTE `daily`

`WITH daily AS ( ... )` déclare une **CTE** (*Common Table Expression*) : une sous-requête nommée, qu'on utilise ensuite comme une table. Elle rend la requête lisible : on calcule d'abord les jours **qui ont des ventes**, puis on comble les trous.

Dans la CTE :

- `SELECT (...)::date AS day,` : le jour local, calculé comme on vient de voir ;
- `COUNT(*) AS orders,` : le nombre de commandes payées ce jour-là ;
- `SUM((SELECT SUM(oi.quantity) FROM order_items oi WHERE oi.order_id = o.id)) AS tickets,` : le nombre de billets. Une **sous-requête corrélée** (elle dépend de la ligne courante `o`) calcule le nombre de billets de **chaque** commande, puis le `SUM` externe les additionne par jour. Pourquoi pas un simple `JOIN order_items` ? Parce qu'une commande de 3 lignes apparaîtrait 3 fois après la jointure : `COUNT(*)` compterait 3 commandes au lieu d'une et `SUM(o.total_cents)` triplerait le montant. C'est le piège de la **jointure qui multiplie les lignes** (*fan-out*). La sous-requête l'évite ;
- `SUM(o.total_cents) AS revenue_cents` : le montant encaissé, remises déduites ;
- `FROM orders o WHERE o.event_id = :event AND o.status = 'paid'` : seulement les commandes payées de l'événement ;
- `GROUP BY day` : PostgreSQL accepte de grouper par l'alias d'une colonne du `SELECT`.

#### `generate_series` pour les jours vides

Si la CTE renvoie le 2 et le 4 novembre, le 3 est absent. Pour un graphique, c'est trompeur : la courbe relierait directement le 2 au 4. **`generate_series(début, fin, pas)`** est une fonction PostgreSQL qui **fabrique des lignes** : ici, une ligne par jour entre le premier et le dernier jour de vente.

- `FROM generate_series((SELECT MIN(day) FROM daily), (SELECT MAX(day) FROM daily), INTERVAL '1 day') AS d` : une ligne `d` par jour, du plus ancien au plus récent jour de vente. `d` est un `timestamp` (minuit de chaque jour) ;
- `LEFT JOIN daily ON daily.day = d::date` : on rattache à chaque jour généré ses ventes s'il y en a ; sinon les colonnes de `daily` valent `NULL` ;
- `SELECT d::date AS day, COALESCE(daily.orders, 0) AS orders, ...` : on remplace les `NULL` par `0` ;
- `ORDER BY d` : ordre chronologique.

Résultat sur l'exemple :

```text
 day        | orders | tickets | revenue_cents
------------+--------+---------+---------------
 2026-11-02 |      1 |       1 |             0
 2026-11-03 |      0 |       0 |             0
 2026-11-04 |      1 |       2 |             0
```

Et s'il n'y a **aucune** vente ? `MIN(day)` et `MAX(day)` valent `NULL`, et `generate_series(NULL, NULL, ...)` ne produit **aucune ligne**. Le résultat est un tableau vide, ce qui est exactement ce qu'on veut (« pas encore de ventes »). Pas besoin de cas particulier en PHP.

> [!ATTENTION]
> Le fuseau `:tz` est un paramètre lié, comme il se doit. Un nom de fuseau invalide (`Mars/Olympus`) ferait échouer la requête avec `SQLSTATE[22023]: Invalid parameter value: time zone "Mars/Olympus" not recognized`. Dans Fety, la colonne `events.timezone` est validée à l'écriture (contrainte `#[Assert\Timezone]` sur la propriété `timezone` de `Event`), donc cela n'arrive pas.

La fin de la méthode :

```php
        return array_map(static fn (array $row): DailySales => new DailySales(
            date: (string) $row['day'],
            orders: (int) $row['orders'],
            tickets: (int) $row['tickets'],
            revenueCents: (int) $row['revenue_cents'],
        ), $rows);
    }
```

Le `date` reste une chaîne `Y-m-d` : un jour n'est pas un instant, il n'a pas d'heure ni de fuseau. Le convertir en `DateTimeImmutable` réintroduirait une heure (minuit) et un fuseau… et le bug qu'on vient d'éviter.

### 3.7 Requête 4 — les entrées en direct (`FILTER` + `date_bin`)

```php
    public function attendance(Event $event): Attendance
    {
        $eventId = $event->getId()->toRfc4122();
        $used = TicketStatus::Used->value;
        $valid = TicketStatus::Valid->value;

        /** @var array{issued: int, checked_in: int, last_check_in: ?string} $row */
        $row = $this->db->fetchAssociative(
            "SELECT COUNT(*) FILTER (WHERE status IN ('{$valid}', '{$used}')) AS issued,
                    COUNT(*) FILTER (WHERE status = '{$used}') AS checked_in,
                    MAX(used_at) AS last_check_in
             FROM tickets WHERE event_id = :event",
            ['event' => $eventId],
        );
```

Rappel du Module 7 : un billet (`tickets`) est `valid` à l'émission, passe à `used` quand il est scanné à la porte, et à `cancelled` si la commande est remboursée.

- `COUNT(*) FILTER (WHERE status IN ('valid', 'used')) AS issued` : les billets émis et encore bons (on exclut les annulés : un billet remboursé ne viendra pas) ;
- `COUNT(*) FILTER (WHERE status = 'used') AS checked_in` : ceux déjà scannés ;
- `MAX(used_at) AS last_check_in` : l'heure du dernier scan (`NULL` si personne n'est encore entré). Utile pour l'organisateur : « le dernier scan date de 20 min, le contrôleur de la porte B est-il bloqué ? » ;
- `FROM tickets WHERE event_id = :event` : une seule passe sur les billets de l'événement.

Deux compteurs différents, une seule lecture de la table : c'est encore `FILTER`.

La deuxième requête découpe les entrées par **tranches de 15 minutes** :

```php
        $slots = $this->db->fetchAllAssociative(
            "SELECT date_bin('15 minutes', used_at, TIMESTAMP '2000-01-01') AS slot, COUNT(*) AS entries
             FROM tickets
             WHERE event_id = :event AND status = '{$used}'
             GROUP BY slot ORDER BY slot",
            ['event' => $eventId],
        );
```

**`date_bin(pas, valeur, origine)`** (PostgreSQL 14+) arrondit une date **vers le bas** au multiple de `pas` le plus proche, en comptant depuis `origine`. Exemples avec un pas de 15 minutes :

```text
used_at                 date_bin('15 minutes', used_at, TIMESTAMP '2000-01-01')
2026-12-12 19:58:12  ->  2026-12-12 19:45:00
2026-12-12 20:00:00  ->  2026-12-12 20:00:00
2026-12-12 20:07:45  ->  2026-12-12 20:00:00
2026-12-12 20:14:59  ->  2026-12-12 20:00:00
2026-12-12 20:15:01  ->  2026-12-12 20:15:00
```

- `TIMESTAMP '2000-01-01'` est l'**origine** : le point de départ des tranches. Une date à minuit pile garantit des tranches alignées sur `:00`, `:15`, `:30`, `:45`. Avec une origine à `00:07`, les tranches seraient `20:07–20:22`, illisibles ;
- `COUNT(*) AS entries` : le nombre de scans dans la tranche ;
- `WHERE event_id = :event AND status = 'used'` : seulement les billets scannés ;
- `GROUP BY slot ORDER BY slot` : une ligne par tranche, dans l'ordre.

Avant `date_bin`, on écrivait `date_trunc('hour', used_at) + floor(extract(minute from used_at) / 15) * interval '15 min'`. Tu comprends pourquoi `date_bin` a été ajouté.

Ici, on **ne** convertit **pas** dans le fuseau de l'événement : les tranches restent en UTC (le commentaire de `CheckInSlot` le dit). Les fuseaux du monde sont presque tous décalés d'un nombre entier d'heures ou de demi-heures, donc une tranche de 15 minutes UTC est aussi une tranche de 15 minutes locale. Le front convertit l'heure d'affichage avec le fuseau renvoyé dans `EventStats::$timezone`.

La transformation en objets :

```php
        $issued = (int) $row['issued'];
        $checkedIn = (int) $row['checked_in'];

        return new Attendance(
            ticketsIssued: $issued,
            checkedIn: $checkedIn,
            notYetArrived: $issued - $checkedIn,
            checkInRate: Ratio::of($checkedIn, $issued),
            lastCheckInAt: null === $row['last_check_in'] ? null : self::utc($row['last_check_in']),
            checkInsBySlot: array_map(
                static fn (array $slot): CheckInSlot => new CheckInSlot(self::utc((string) $slot['slot']), (int) $slot['entries']),
                $slots,
            ),
        );
    }
```

Et la petite fonction en bas du fichier :

```php
    /** Dates are stored as UTC without time zone (UtcDateTimeImmutableType). */
    private static function utc(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
```

Avec DBAL, on ne passe pas par le type Doctrine `UtcDateTimeImmutableType` : on reçoit une chaîne `2026-12-12 20:00:00`. Si on écrivait `new \DateTimeImmutable($value)`, PHP utiliserait le fuseau par défaut du serveur. Sur un serveur réglé sur `Indian/Antananarivo`, toutes les heures seraient décalées de 3 heures. On impose donc l'UTC.

> [!NOTE]
> Pourquoi ces requêtes sont-elles « bon marché » ? Parce qu'elles filtrent par `event_id`, et que la table `tickets` a un index sur `(event_id, status)` (Module 7, pour le scan). PostgreSQL ne lit que les billets de l'événement. Même un festival de 20 000 billets répond en quelques millisecondes. C'est ce qui justifie de ne pas mettre ce bloc en cache.

### 3.8 Requêtes 5 à 8 — la synthèse organisateur

La méthode `organizerOverview()` renvoie un tableau à quatre clés. Elle contient quatre requêtes.

**Événements par statut** :

```php
    public function organizerOverview(User $organizer): array
    {
        $organizerId = $organizer->getId()->toRfc4122();
        $paid = self::PAID;
        $refunded = self::REFUNDED;

        $eventsByStatus = array_fill_keys(array_map(static fn (EventStatus $s): string => $s->value, EventStatus::cases()), 0);
        foreach ($this->db->fetchAllKeyValue(
            'SELECT status, COUNT(*) FROM events WHERE organizer_id = :organizer GROUP BY status',
            ['organizer' => $organizerId],
        ) as $status => $count) {
            $eventsByStatus[(string) $status] = (int) $count;
        }
```

Même technique que pour les commandes : on pré-remplit tous les statuts (`draft`, `published`, `cancelled`, `completed`) à zéro. `fetchAllKeyValue()` renvoie directement `['draft' => '1', 'published' => '2']` : la première colonne devient la clé, la seconde la valeur.

**Billets vendus** :

```php
        $ticketsSold = (int) $this->db->fetchOne(
            "SELECT COALESCE(SUM(oi.quantity), 0)
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             JOIN events e ON e.id = o.event_id
             WHERE e.organizer_id = :organizer AND o.status = '{$paid}'",
            ['organizer' => $organizerId],
        );
```

- `SELECT COALESCE(SUM(oi.quantity), 0)` : le total des billets, `0` si aucune ligne ;
- `FROM order_items oi JOIN orders o ... JOIN events e ...` : on remonte de la ligne de commande à la commande, puis à l'événement, pour savoir à quel organisateur elle appartient. Ici des `JOIN` simples suffisent : on ne veut que les lignes qui existent ;
- `WHERE e.organizer_id = :organizer AND o.status = 'paid'` : seulement les ventes payées des événements de cet organisateur.

Ici, joindre `order_items` ne pose pas de problème de multiplication : on fait la somme des **quantités** des lignes, chaque ligne apparaît une fois.

**Chiffre d'affaires par devise** :

```php
            $this->db->fetchAllAssociative(
                "SELECT o.currency,
                        COUNT(*) FILTER (WHERE o.status = '{$paid}') AS paid_orders,
                        COALESCE(SUM(o.total_cents) FILTER (WHERE o.status = '{$paid}'), 0) AS net_cents,
                        COALESCE(SUM(o.total_cents) FILTER (WHERE o.status = '{$refunded}'), 0) AS refunded_cents
                 FROM orders o
                 JOIN events e ON e.id = o.event_id
                 WHERE e.organizer_id = :organizer AND o.status IN ('{$paid}', '{$refunded}')
                 GROUP BY o.currency
                 ORDER BY o.currency",
                ['organizer' => $organizerId],
            ),
```

- `SELECT o.currency,` : la devise de la commande (copiée de l'événement au moment de la commande, Module 5) ;
- trois agrégats `FILTER` : nombre de commandes payées, net, remboursé ;
- `WHERE ... AND o.status IN ('paid', 'refunded')` : ici, filtrer dans le `WHERE` est correct (pas de `LEFT JOIN`) et réduit le nombre de lignes lues : on ignore d'emblée les commandes en attente, annulées et expirées ;
- `GROUP BY o.currency` : **une ligne par devise**, la règle « on n'additionne jamais deux devises » est garantie par SQL ;
- `ORDER BY o.currency` : ordre stable (`EUR`, `MGA`, …), indispensable pour des tests reproductibles.

**Les 5 prochains événements** :

```php
            $this->db->fetchAllAssociative(
                "SELECT e.id, e.title, e.starts_at,
                        (SELECT COALESCE(SUM(tt.quota), 0) FROM ticket_types tt WHERE tt.event_id = e.id) AS capacity,
                        (SELECT COALESCE(SUM(oi.quantity), 0)
                           FROM order_items oi JOIN orders o ON o.id = oi.order_id
                          WHERE o.event_id = e.id AND o.status = '{$paid}') AS sold
                 FROM events e
                 WHERE e.organizer_id = :organizer AND e.status = '{$published}' AND e.ends_at > :now
                 ORDER BY e.starts_at, e.id
                 LIMIT 5",
                ['organizer' => $organizerId, 'now' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
            ),
```

- `SELECT e.id, e.title, e.starts_at,` : les infos de l'événement ;
- `(SELECT COALESCE(SUM(tt.quota), 0) FROM ticket_types tt WHERE tt.event_id = e.id) AS capacity` : une **sous-requête scalaire corrélée** (elle renvoie une seule valeur, recalculée pour chaque événement). Ici encore, faire deux `JOIN` (types de billet + lignes de commande) multiplierait les lignes entre elles : la capacité serait comptée autant de fois qu'il y a de ventes. Deux sous-requêtes indépendantes évitent le *fan-out* ;
- la deuxième sous-requête compte les billets payés de l'événement ;
- `WHERE e.organizer_id = :organizer AND e.status = 'published' AND e.ends_at > :now` : seulement les événements publiés **pas encore terminés** (un concert en cours compte encore comme « à venir » pour l'organisateur) ;
- `ORDER BY e.starts_at, e.id` : le plus proche d'abord ; `e.id` départage deux événements à la même heure (ordre **déterministe**, sinon PostgreSQL peut renvoyer les ex æquo dans un ordre différent d'une exécution à l'autre) ;
- `LIMIT 5` : seulement les cinq prochains ;
- `:now` : l'heure de l'horloge, **convertie en UTC et formatée** comme les colonnes stockées. On ne passe pas l'objet `DateTimeImmutable` directement : DBAL ne saurait pas quel format utiliser, et le fuseau serait celui du serveur.

La méthode se termine par :

```php
        return [
            'eventsByStatus' => $eventsByStatus,
            'ticketsSold' => $ticketsSold,
            'revenue' => $revenue,
            'upcomingEvents' => $upcoming,
        ];
    }
```

Le type de retour est décrit précisément dans le PHPDoc (`@return array{eventsByStatus: array<string, int>, ticketsSold: int, ...}`) : c'est une **array shape**, que PHPStan niveau 8 vérifie (Module 9).

**Point de contrôle** : tu peux tester une requête à la main dans PostgreSQL avant de l'écrire en PHP. C'est une excellente habitude :

```bash
docker compose exec database psql -U app -d fety -c "SELECT date_bin('15 minutes', TIMESTAMP '2026-12-12 20:07:45', TIMESTAMP '2000-01-01')"
```

Résultat attendu :

```text
      date_bin
---------------------
 2026-12-12 20:00:00
(1 row)
```

Et la double conversion de fuseau :

```bash
docker compose exec database psql -U app -d fety -c "SELECT (TIMESTAMP '2026-11-01 23:30:00' AT TIME ZONE 'UTC' AT TIME ZONE 'Europe/Paris')::date"
```

Résultat attendu :

```text
    date
------------
 2026-11-02
(1 row)
```

## 4. Exposer les tableaux de bord avec API Platform

### 4.1 Une ressource qui n'est pas une entité

Rappel — Module 4 et Tome 1 : `#[ApiResource]` se pose d'habitude sur une entité Doctrine, et API Platform utilise alors ses **providers** et **processors** Doctrine par défaut. Un **provider** (`ProviderInterface`) est la classe qui **fournit** l'objet à renvoyer pour une opération de lecture. Si la classe n'est pas une entité, on écrit son propre provider et on le déclare sur l'opération.

Crée `api/src/ApiResource/EventStats.php` :

```php
<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\State\Stats\EventStatsProvider;
use App\Stats\Attendance;
use App\Stats\SalesFigures;

/**
 * Read model of an event's back-office dashboard. Not an entity: computed
 * with aggregated SQL (App\Stats\StatsQueries), never written.
 */
#[ApiResource(
    shortName: 'EventStats',
    operations: [
        new Get(
            uriTemplate: '/organizer/events/{id}/stats',
            description: 'Tableau de bord d\'un événement : ventes, chiffre d\'affaires, remplissage, ventes par jour et entrées en direct.',
            // Fine-grained check (EVENT_MANAGE) in the provider, on the loaded event.
            security: "is_granted('ROLE_ORGANIZER')",
            provider: EventStatsProvider::class,
        ),
    ],
)]
final readonly class EventStats
{
    public function __construct(
        /** The event id. */
        #[ApiProperty(identifier: true)]
        public string $id,
        public string $title,
        public string $status,
        public \DateTimeImmutable $startsAt,
        public string $timezone,
        public string $currency,
        // Nested value objects: no blank-node @id in JSON-LD.
        #[ApiProperty(genId: false)]
        public SalesFigures $sales,
        #[ApiProperty(genId: false)]
        public Attendance $attendance,
    ) {
    }
}
```

Points clés :

- **Une seule opération**, `Get`. Pas de `GetCollection`, `Post`, `Patch`… Un tableau de bord ne se liste pas et ne s'écrit pas. Ne déclare jamais d'opération « au cas où » : chaque opération est une surface d'attaque et une ligne de documentation OpenAPI de plus.
- **`uriTemplate: '/organizer/events/{id}/stats'`** : l'URL est rangée sous `/organizer`, comme le back-office du Module 4. Le `{id}` devient une **variable d'URI**, que le provider reçoit dans `$uriVariables['id']`.
- **`#[ApiProperty(identifier: true)]`** sur `$id` : API Platform doit savoir quelle propriété correspond à `{id}`, pour fabriquer l'IRI (`@id`) de l'objet. Retiens bien ce mot, **IRI** : il reviendra au correctif de la section 8.
- **`security: "is_granted('ROLE_ORGANIZER')"`** : un premier contrôle grossier, **avant** le provider. Un client ou un anonyme est rejeté sans qu'aucune requête SQL ne parte. Le contrôle fin (« est-ce **ton** événement ? ») se fait dans le provider, une fois l'événement chargé : le commentaire le signale pour le relecteur.
- Pas de groupes de sérialisation : toutes les propriétés publiques sont exposées. C'est voulu : le DTO **est** le contrat de l'API, il ne contient rien de secret.

Crée ensuite `api/src/ApiResource/OrganizerDashboard.php` :

```php
<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\State\Stats\OrganizerDashboardProvider;
use App\Stats\RevenueByCurrency;
use App\Stats\UpcomingEvent;

/**
 * Home of the organizer back-office: totals over all their events.
 * Like /me, no id in the URL: always the connected organizer's figures.
 */
#[ApiResource(
    shortName: 'OrganizerDashboard',
    operations: [
        new Get(
            uriTemplate: '/organizer/stats',
            description: 'Synthèse de l\'organisateur connecté : événements par statut, billets vendus, chiffre d\'affaires par devise, prochains événements.',
            security: "is_granted('ROLE_ORGANIZER')",
            provider: OrganizerDashboardProvider::class,
        ),
    ],
)]
final readonly class OrganizerDashboard
{
    public function __construct(
        /** @var array<string, int> number of events per status (all statuses present) */
        public array $eventsByStatus,
        public int $ticketsSold,
        /** @var list<RevenueByCurrency> */
        #[ApiProperty(genId: false)]
        public array $revenue,
        /** @var list<UpcomingEvent> the next 5 published events */
        #[ApiProperty(genId: false)]
        public array $upcomingEvents,
        public \DateTimeImmutable $computedAt,
    ) {
    }
}
```

« Like /me, no id in the URL » : comme le profil `/api/me` du Module 3, l'URL ne contient pas d'identifiant. On ne **peut** donc pas demander la synthèse d'un autre organisateur en changeant l'URL : c'est une protection par construction. Le provider lit l'utilisateur connecté.

> [!NOTE]
> Les `@var list<RevenueByCurrency>` dans les PHPDoc ne servent pas qu'à PHPStan : API Platform les lit (via `phpdocumentor/reflection-docblock`, présent dans `composer.json`) pour générer un schéma OpenAPI précis. Sans eux, la documentation dirait seulement « array ».

### 4.2 Le provider de l'événement

Crée `api/src/State/Stats/EventStatsProvider.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Stats;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\EventStats;
use App\Repository\EventRepository;
use App\Security\Voter\EventVoter;
use App\Stats\SalesFigures;
use App\Stats\StatsCache;
use App\Stats\StatsQueries;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

/**
 * Sales figures come from the cache (invalidated on every order change);
 * attendance is always read live.
 *
 * @implements ProviderInterface<EventStats>
 */
final readonly class EventStatsProvider implements ProviderInterface
{
    public function __construct(
        private EventRepository $events,
        private Security $security,
        private StatsQueries $queries,
        private StatsCache $cache,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): EventStats
    {
        $id = (string) ($uriVariables['id'] ?? '');
        $event = Uuid::isValid($id) ? $this->events->find(Uuid::fromString($id)) : null;
        if (null === $event) {
            throw new NotFoundHttpException('Événement introuvable.');
        }

        if (!$this->security->isGranted(EventVoter::MANAGE, $event)) {
            throw new AccessDeniedException();
        }
        // ...
```

Décortiquons ce début, qui est un modèle de provider sûr :

1. **Valider l'identifiant.** `Uuid::isValid($id)` avant `Uuid::fromString()`. Sans ce test, `/api/organizer/events/not-a-uuid/stats` lèverait une `InvalidArgumentException` et renverrait une **500**. Avec, on renvoie une **404** propre. Un identifiant mal formé désigne une ressource qui n'existe pas : 404 est la bonne réponse.
2. **404 si absent.** `NotFoundHttpException` est convertie par API Platform en réponse 404 au format Problem Details (JSON `{"title": "...", "detail": "Événement introuvable.", "status": 404}`).
3. **Contrôle fin par le voter.** Rappel du Module 4 : `EventVoter::MANAGE` répond oui si l'utilisateur est l'organisateur de cet événement ou un administrateur. `AccessDeniedException` devient une **403**.

Pourquoi tester l'existence **avant** les droits ? On aurait pu dire : « un organisateur qui demande l'événement d'un autre reçoit 404, pour ne pas révéler son existence ». C'est un choix défendable (on l'appelle *masquer l'existence*). Fety a choisi 403 pour les organisateurs, plus simple à déboguer pour le front. Les identifiants sont des UUID v7 impossibles à deviner, donc le risque d'énumération est faible. Sache justifier l'un ou l'autre en entretien.

La suite du provider assemble la réponse :

```php
        $eventId = $event->getId()->toRfc4122();
        $tags = [StatsCache::eventTag($eventId)];
        if (null !== $organizer = $event->getOrganizer()) {
            $tags[] = StatsCache::organizerTag($organizer->getId()->toRfc4122());
        }

        /** @var SalesFigures $sales */
        $sales = $this->cache->get('event-sales-'.$eventId, $tags, fn (): SalesFigures => $this->queries->salesFigures($event));

        return new EventStats(
            id: $eventId,
            title: $event->getTitle(),
            status: $event->getStatus()->value,
            startsAt: $event->getStartsAt() ?? throw new \LogicException('Event without start date.'),
            timezone: $event->getTimezone(),
            currency: $event->getCurrency(),
            sales: $sales,
            attendance: $this->queries->attendance($event),
        );
    }
}
```

- Les **ventes** passent par `$this->cache->get(clé, tags, calcul)` : si la clé `event-sales-<id>` est en cache, on la ressert ; sinon on appelle la fonction `fn () => $this->queries->salesFigures($event)`, on stocke le résultat avec ses tags, on le renvoie. On verra `StatsCache` en section 5.
- Les **entrées** (`attendance`) sont **toujours** calculées en direct.
- Le titre, le statut, les dates viennent de l'entité, chargée de toute façon pour le contrôle d'accès : pas besoin de les mettre en cache.
- `?? throw new \LogicException(...)` : depuis PHP 8, `throw` est une expression. `getStartsAt()` est déclaré nullable (une entité en cours de création n'a pas encore de date), mais un événement en base en a toujours une. Si ce n'est pas le cas, c'est un bug : on le dit fort plutôt que de renvoyer `null` en silence. Cela satisfait aussi PHPStan niveau 8, qui refuse de passer un `?DateTimeImmutable` là où un `DateTimeImmutable` est attendu.

> [!ATTENTION]
> L'ordre compte : on contrôle les droits **avant** de lire le cache. Si on lisait le cache d'abord, un organisateur malveillant ne verrait rien de plus (la 403 tombe ensuite)… mais il pourrait déclencher le calcul et le remplissage du cache pour des événements qui ne sont pas les siens. Règle : *aucun travail coûteux avant l'autorisation*.

### 4.3 Le provider de la synthèse

Crée `api/src/State/Stats/OrganizerDashboardProvider.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Stats;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\OrganizerDashboard;
use App\Entity\User;
use App\Stats\StatsCache;
use App\Stats\StatsQueries;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @implements ProviderInterface<OrganizerDashboard>
 */
final readonly class OrganizerDashboardProvider implements ProviderInterface
{
    public function __construct(
        private Security $security,
        private StatsQueries $queries,
        private StatsCache $cache,
        private ClockInterface $clock,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): OrganizerDashboard
    {
        $organizer = $this->security->getUser();
        if (!$organizer instanceof User) {
            throw new AccessDeniedException();
        }

        $organizerId = $organizer->getId()->toRfc4122();

        return $this->cache->get(
            'organizer-overview-'.$organizerId,
            [StatsCache::organizerTag($organizerId)],
            function () use ($organizer): OrganizerDashboard {
                $overview = $this->queries->organizerOverview($organizer);

                return new OrganizerDashboard(
                    eventsByStatus: $overview['eventsByStatus'],
                    ticketsSold: $overview['ticketsSold'],
                    revenue: $overview['revenue'],
                    upcomingEvents: $overview['upcomingEvents'],
                    computedAt: $this->clock->now(),
                );
            },
        );
    }
}
```

Ici, **toute** la réponse est mise en cache (pas de partie live), avec un seul tag : celui de l'organisateur. Le test `instanceof User` est presque impossible à faire échouer (l'opération exige `ROLE_ORGANIZER`), mais il convertit le type `?UserInterface` en `User` pour PHPStan, et il rend le provider sûr même si quelqu'un retire un jour la ligne `security`.

> [!ATTENTION]
> Un piège du cache des listes « à venir » : `upcomingEvents` dépend de l'**heure**. Un événement terminé hier sortira de la liste… seulement quand le cache sera recalculé. C'est la raison d'être du `default_lifetime: 600` (section 5.3) : au pire, la liste a 10 minutes de retard. Pour un tableau de bord, c'est acceptable. Pour un affichage public « billets restants », ça ne le serait pas.

**Point de contrôle** : les routes existent.

```bash
docker compose exec php bin/console debug:router | grep stats
```

Résultat attendu (les noms de routes générés peuvent différer légèrement) :

```text
  _api_/organizer/events/{id}/stats_get       GET      ANY      ANY    /api/organizer/events/{id}/stats
  _api_/organizer/stats_get                   GET      ANY      ANY    /api/organizer/stats
```

Si tu les appelles maintenant, tu obtiendras une erreur : `StatsCache` n'existe pas encore. C'est la section suivante.

## 5. Le cache Symfony taggé, stocké dans PostgreSQL

### 5.1 Rappels sur le composant Cache

Le composant Cache de Symfony propose des **pools** : un pool est un espace de cache nommé, avec un **adaptateur** (où sont stockées les données : fichiers, APCu, Redis, base de données, mémoire…) et une durée de vie par défaut. Le framework en déclare déjà deux : `cache.app` (pour ton application) et `cache.system` (pour Symfony lui-même : annotations, routes, métadonnées).

L'interface moderne est `Symfony\Contracts\Cache\CacheInterface` et sa méthode `get()` :

```php
$value = $cache->get('ma-cle', function (ItemInterface $item) {
    $item->expiresAfter(3600);
    return calculCouteux();
});
```

Elle fait tout en une fois : si la clé existe et n'a pas expiré, elle renvoie la valeur (**hit**) ; sinon (**miss**) elle appelle la fonction, stocke le résultat et le renvoie. Bonus : elle protège contre la **ruée** (*cache stampede*) grâce à un mécanisme de verrou et d'expiration probabiliste anticipée : quand une clé très demandée expire, on évite que 50 requêtes recalculent la même chose en même temps.

### 5.2 Les tags : invalider par groupe

Le problème : quand une commande arrive sur l'événement E, quelles clés effacer ? `event-sales-E`, mais aussi `organizer-overview-O` (la synthèse de son organisateur). Demain, on ajoutera peut-être `event-sales-by-promo-E`. Garder la liste de toutes les clés à effacer dans le code d'écriture serait fragile.

Les **tags** résolvent cela. Au moment d'**écrire** une valeur en cache, on lui colle des étiquettes. Pour **invalider**, on dit « tout ce qui porte l'étiquette X est périmé ». Le code d'écriture n'a pas besoin de connaître les clés, seulement les tags.

```text
   clé                          tags
   event-sales-E1           ->  event-E1, organizer-O1
   event-sales-E2           ->  event-E2, organizer-O1
   organizer-overview-O1    ->  organizer-O1

   invalidateTags([event-E1, organizer-O1])
     -> event-sales-E1         périmé
     -> event-sales-E2         périmé   (porte organizer-O1)  <-- voir encadré
     -> organizer-overview-O1  périmé
```

> [!NOTE]
> Regarde le tag de `event-sales-E2` : il porte aussi `organizer-O1`. Comme l'invalidateur marque **toujours** les deux tags (événement + organisateur), une commande sur E1 invalide aussi les chiffres de E2. Ce n'est pas faux (jamais de chiffre périmé), juste un peu plus large que nécessaire. C'est le genre de compromis qu'on accepte consciemment : le tag organisateur sur `event-sales-*` sert quand un événement change de propriétaire ou est modifié via l'organisateur. L'exercice 8.6 te fait réfléchir à cette granularité.

Comment ça marche en interne ? Symfony (`TagAwareAdapter`, ou les adaptateurs qui implémentent les tags nativement) stocke pour chaque tag une **version**. Chaque valeur en cache retient la version de ses tags au moment de l'écriture. Invalider un tag, c'est **incrémenter sa version** : une opération minuscule, qui ne parcourt pas les clés. À la lecture, si la version d'un tag a changé, la valeur est considérée comme absente. C'est pour cela que l'invalidation par tag est rapide même avec des milliers de clés.

### 5.3 La configuration du pool

Ouvre `api/config/packages/cache.yaml` et remplace son contenu par celui-ci :

```yaml
framework:
    cache:
        # Unique name of your app: used to compute stable namespaces for cache keys.
        prefix_seed: fety/api

        # The "app" cache stores to the filesystem by default (rate limiters,
        # JWT blocklist...). Fine for one container; switch to Redis when scaling out.
        #app: cache.adapter.redis
        #default_redis_provider: redis://localhost

        pools:
            # Organizer dashboards: aggregated SQL results.
            # Stored in PostgreSQL (table cache_items) so every PHP container and
            # the worker share it without extra infrastructure. Tag-aware: an
            # order or ticket type change invalidates exactly the figures it
            # touches (App\Stats\StatsCacheInvalidator). The lifetime is only a
            # safety net.
            stats.cache:
                adapter: cache.adapter.doctrine_dbal
                tags: true
                default_lifetime: 600
```

Ligne par ligne :

- **`prefix_seed: fety/api`** : Symfony préfixe chaque clé par un **espace de noms** calculé à partir de ce « grain » et du nom du pool. Sans `prefix_seed`, le grain dépend du **chemin du projet** sur le disque. Or le conteneur web et le conteneur worker, ou deux déploiements successifs, peuvent avoir des chemins différents : ils ne verraient pas les mêmes clés ! Fixer le grain garantit que tous les processus partagent le même espace.
- **`pools: stats.cache:`** : on déclare un pool dédié plutôt que d'utiliser `cache.app`. Avantages : son propre adaptateur, sa propre durée de vie, et on peut le vider sans toucher au reste (`cache:pool:clear stats.cache`).
- **`adapter: cache.adapter.doctrine_dbal`** : les données sont stockées **dans PostgreSQL**, via la connexion DBAL de Doctrine. C'est le choix le plus original du module, détaillé ci-dessous.
- **`tags: true`** : rend le pool **tag-aware**. Symfony enveloppe l'adaptateur dans un `TagAwareAdapter` et le service implémente `TagAwareCacheInterface` (avec `invalidateTags()`).
- **`default_lifetime: 600`** : 10 minutes. Le commentaire est clair : « The lifetime is only a safety net ». Les chiffres sont normalement invalidés **par événement** dès qu'une commande change. La durée de vie est un **filet de sécurité** : si une modification passe un jour à côté de l'invalidateur (une requête SQL directe, un script de maintenance), l'erreur se corrige seule en 10 minutes.

### 5.4 Pourquoi PostgreSQL comme stockage de cache ?

Le réflexe classique est Redis. Pourquoi Fety ne l'utilise-t-il pas ?

| Option | Partagé entre conteneurs ? | Infra en plus ? | Vitesse |
|---|---|---|---|
| `cache.adapter.array` | non (mémoire du processus) | non | très rapide |
| `cache.adapter.filesystem` | non (disque du conteneur) | non | rapide |
| `cache.adapter.apcu` | non (mémoire du serveur) | non | très rapide |
| `cache.adapter.redis` | **oui** | **oui** (un serveur Redis) | très rapide |
| `cache.adapter.doctrine_dbal` | **oui** | **non** (PostgreSQL existe déjà) | rapide (1 requête indexée) |

Le critère décisif est le **partage**. Dans Fety, au moins deux processus écrivent et lisent ce cache : le conteneur web (FrankenPHP) et le **worker Messenger** (qui confirme les paiements, Module 6). En production (Module 11), il peut y avoir plusieurs instances web. Si le worker invalide un tag dans **son** cache fichier, le conteneur web, qui a son propre disque, ne le voit jamais : il sert des chiffres périmés. Il faut un stockage commun.

Redis est l'outil idéal… mais c'est un service de plus à installer, à surveiller et à payer (les offres gratuites d'hébergement du Module 11 n'en proposent pas toujours). PostgreSQL est déjà là, déjà partagé, déjà sauvegardé. Le prix : une requête SQL par lecture de cache, sur une clé primaire, soit environ une milliseconde. Comparé aux 5 à 20 ms des requêtes d'agrégat, le gain reste énorme.

> [!ASTUCE]
> Le commentaire de `cache.yaml` note aussi que le pool `app` (limiteurs de débit, liste noire JWT, détection de réutilisation des refresh tokens, Module 3) reste en fichiers : « Fine for one container; switch to Redis when scaling out. » Un bon commentaire de configuration dit non seulement ce qui est fait, mais **quand il faudra changer**.

### 5.5 La migration de la table `cache_items`

L'adaptateur `DoctrineDbalAdapter` a besoin d'une table. Il sait la créer tout seul au premier usage, mais en production on ne veut pas qu'une application crée des tables à la volée : le schéma doit être **versionné par les migrations** (rappel — Tome 1, module Doctrine ; Module 2). Bonne nouvelle : DoctrineBundle déclare automatiquement le schéma de cette table (via un *schema listener*), donc `make:migration` la détecte.

```bash
docker compose exec php bin/console make:migration
```

Le fichier généré dans le projet de référence est `api/migrations/Version20261130134655.php` :

```php
<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130134655 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stats cache pool storage (cache_items, Symfony DoctrineDbalAdapter)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE cache_items (item_id VARCHAR(255) NOT NULL, item_data BYTEA NOT NULL, item_lifetime INT DEFAULT NULL, item_time INT NOT NULL, PRIMARY KEY (item_id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cache_items');
    }
}
```

Colonne par colonne :

- `item_id VARCHAR(255)` **clé primaire** : la clé de cache, préfixée par l'espace de noms. Toute lecture est un accès par clé primaire, donc indexé ;
- `item_data BYTEA` : la valeur **sérialisée** (`BYTEA` est le type binaire de PostgreSQL). Nos objets `SalesFigures` sont sérialisés avec `serialize()` de PHP : c'est pourquoi ce sont des objets simples, sans service ni connexion à l'intérieur ;
- `item_lifetime INT` : la durée de vie en secondes ;
- `item_time INT` : l'horodatage d'écriture (timestamp Unix). Expiré si `item_time + item_lifetime < maintenant`.

Ton nom de fichier aura une autre date : c'est normal. Pense à **remplir la description** (`getDescription()`) : `doctrine:migrations:status` et `doctrine:migrations:list` l'affichent, et dans six mois tu seras content de savoir à quoi sert cette migration.

Applique-la :

```bash
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
```

Résultat attendu (extrait) :

```text
 [notice] Migrating up to DoctrineMigrations\Version20261130134655
 [notice] finished in 12.3ms, used 22M memory, 1 migrations executed, 1 sql queries
```

Et vérifie que mapping et base sont d'accord :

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

> [!ATTENTION]
> Si `doctrine:schema:validate` affiche que la table `cache_items` est « en trop » (ou si `make:migration` propose un `DROP TABLE cache_items`), c'est que le listener de schéma de DoctrineBundle ne voit pas le pool : vérifie que l'adaptateur est bien `cache.adapter.doctrine_dbal` et vide le cache (`bin/console cache:clear`). Ne supprime jamais une table proposée en `DROP` sans comprendre pourquoi.

### 5.6 `StatsCache` : nommer les clés et les tags en un seul endroit

Plutôt que d'injecter le pool brut partout, Fety l'enveloppe dans une petite classe. Crée `api/src/Stats/StatsCache.php` :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Naming of the stats cache keys and tags, in one place.
 *
 * One tag per event and one per organizer: a new order on event E clears
 * E's dashboard and its organizer's overview, nothing else.
 */
final readonly class StatsCache
{
    public function __construct(
        #[Target('stats.cache')]
        private TagAwareCacheInterface $cache,
    ) {
    }

    public static function eventTag(string $eventId): string
    {
        return 'event-'.$eventId;
    }

    public static function organizerTag(string $organizerId): string
    {
        return 'organizer-'.$organizerId;
    }

    /**
     * @template T
     *
     * @param list<string>  $tags
     * @param callable(): T $compute
     *
     * @return T
     */
    public function get(string $key, array $tags, callable $compute): mixed
    {
        return $this->cache->get($key, static function (ItemInterface $item) use ($tags, $compute): mixed {
            $item->tag($tags);

            return $compute();
        });
    }

    /**
     * @param list<string> $tags
     */
    public function invalidate(array $tags): void
    {
        $this->cache->invalidateTags($tags);
    }
}
```

Explications :

- **`#[Target('stats.cache')]`** : il existe plusieurs services `TagAwareCacheInterface` potentiels (un par pool taggé). L'attribut `Target` dit à l'**autowiring** lequel injecter : le pool nommé `stats.cache`. Sans lui, Symfony injecterait le pool par défaut (`cache.app`, enveloppé), et ton cache de statistiques finirait dans des fichiers locaux, non partagés. C'est un bug silencieux : tout marche en local, rien ne marche avec un worker.
- **Tags fabriqués par des méthodes statiques.** `eventTag()` et `organizerTag()` sont utilisés à la fois par les providers (qui posent les tags) et par l'invalidateur (qui les efface). Si l'un écrivait `'event-'.$id` et l'autre `'event_'.$id`, l'invalidation ne ferait **rien**, sans aucune erreur. Un seul endroit pour nommer = impossible de diverger.
- **`get()` générique** : `@template T` et `@return T` sont des **génériques** PHPDoc. PHPStan comprend que `get(..., fn (): SalesFigures => ...)` renvoie un `SalesFigures`. C'est pourquoi dans le provider, le `/** @var SalesFigures $sales */` est presque superflu… mais il documente l'intention.
- **Le callback est `static`** : il n'a pas besoin de `$this`. Une fonction `static` ne capture pas l'objet courant, c'est un petit gain et surtout une garantie qu'on ne sérialise rien par accident.
- `$item->tag($tags)` pose les tags **au moment de l'écriture** en cache, juste avant de calculer.

Vérifie que le bon pool est injecté :

```bash
docker compose exec php bin/console debug:container App\\Stats\\StatsCache
```

Tu dois voir, dans les arguments, une référence à `stats.cache` (souvent affichée comme `Service(stats.cache)` ou via un alias `.stats.cache.taggable`).

Et vide le pool à la main quand tu veux repartir de zéro :

```bash
docker compose exec php bin/console cache:pool:clear stats.cache
```

Résultat attendu :

```text
 // Clearing cache pool: stats.cache

 [OK] Cache was successfully cleared.
```

**Point de contrôle** : les tableaux de bord répondent. Charge les fixtures (Module 2) et connecte-toi en organisateur (Module 3), puis :

```bash
curl -s -H "Authorization: Bearer $TOKEN" https://localhost/api/organizer/stats
```

Tu dois obtenir un JSON avec `eventsByStatus`, `ticketsSold`, `revenue`, `upcomingEvents`, `computedAt`. Rappelle immédiatement la même URL : `computedAt` ne change pas. **Tu lis le cache.** Mais si tu passes une commande maintenant, le tableau de bord ne bougera pas avant 10 minutes : il manque l'invalidation.

## 6. Invalider le cache… après le COMMIT

### 6.1 Ce qui change les chiffres

Quelles écritures rendent un tableau de bord faux ?

| Entité modifiée | Exemple | Chiffres touchés |
|---|---|---|
| `Order` | nouvelle commande, paiement, expiration, annulation, remboursement | ventes, CA, commandes par statut, ventes par jour |
| `TicketType` | quota modifié, nouveau type de billet, prix | capacité, remplissage, liste des types |
| `Event` | publication, annulation, titre, date | événements par statut, prochains événements |

Les billets (`Ticket`) ne sont pas dans la liste : ils ne touchent que les **entrées**, qui ne sont jamais en cache. C'est la récompense du découpage « caché / live » : le scan à la porte, opération la plus fréquente le soir du concert, ne provoque **aucune** invalidation.

L'idée naturelle : un **listener Doctrine** qui, à chaque `postPersist` / `postUpdate` / `postRemove` d'une de ces entités, appelle `invalidateTags()`. Rappel — Module 2 : un listener Doctrine (`#[AsDoctrineListener]`) est appelé par l'EntityManager pendant le `flush()`. C'est simple, c'est centralisé… et c'est **faux**. Voyons pourquoi.

### 6.2 La course « invalidation avant commit »

Rappel du Module 5 : les commandes changent **dans des transactions explicites** (`OrderPlacer`, `OrderLifecycle` : `beginTransaction()`, verrou, `flush()`, `commit()`). Les événements `postPersist` / `postUpdate` sont émis **pendant le flush**, donc **avant le COMMIT**. À ce moment, les nouvelles lignes existent dans la transaction en cours, mais **aucune autre connexion ne les voit** : c'est l'isolation `READ COMMITTED` de PostgreSQL (une transaction ne voit que ce qui est déjà validé par les autres).

Imagine deux requêtes en parallèle : A paie une commande, B affiche le tableau de bord.

```text
 temps   Requête A (paiement, worker)            Requête B (tableau de bord)
 -----   -------------------------------------   ------------------------------------
  t1     BEGIN
  t2     UPDATE orders SET status='paid' ...
  t3     flush() -> postUpdate
         -> invalidateTags(event-E)  [cache vidé]
  t4                                             GET /stats
  t5                                             cache MISS (on vient de vider)
  t6                                             SELECT ... FROM orders
                                                 -> voit l'ANCIEN statut 'pending'
                                                    (A n'a pas encore commité)
  t7                                             cache SET event-sales-E = chiffres
                                                 PÉRIMÉS (commande encore "bloquée")
  t8     COMMIT  (la commande est payée)
  t9                                             ... 10 minutes de chiffres faux,
                                                 ou jusqu'à la prochaine commande
```

Entre `t3` et `t8`, il existe une **fenêtre** : le cache est vide, mais la base « visible » contient encore l'ancien état. Toute requête de lecture qui tombe dans cette fenêtre **recalcule les anciens chiffres et les remet en cache**. L'invalidation a eu lieu… pour rien. Et personne ne réinvalidera : la commande est déjà payée.

Cette fenêtre est courte (quelques millisecondes, parfois plus si la transaction attend un verrou ou appelle Stripe), mais sur un événement très suivi, le soir de l'ouverture de la billetterie, elle se produit forcément. Et le symptôme est terrible pour le débogage : « parfois les chiffres ne se mettent pas à jour, je ne sais pas reproduire ». C'est un **bug de concurrence** (*race condition*) : le résultat dépend de l'ordre exact dans lequel s'entrelacent deux processus.

> [!ANALOGIE]
> Tu effaces le tableau noir de la classe en annonçant « je vais écrire les nouvelles notes ». Mais avant que tu aies fini de les recopier de ton cahier, un élève voit le tableau vide, va chercher l'ancienne feuille de notes affichée dans le couloir et la recopie au tableau. Quand tu reviens, le tableau est plein : tu crois que c'est fait. Il fallait d'abord **finir** d'écrire dans le cahier (COMMIT), **puis** effacer le tableau.

La correction : invalider **après** le COMMIT. Alors, toute lecture qui suit voit forcément les nouvelles lignes.

```text
 temps   Requête A                               Requête B
 -----   -------------------------------------   ------------------------------------
  t1     BEGIN
  t2     UPDATE orders ...
  t3     flush() -> postUpdate
         -> on NOTE "event-E est sale"           GET /stats -> cache HIT
                                                 (anciens chiffres, mais A n'est
                                                  pas encore validée : c'est juste)
  t4     COMMIT
  t5     fin de requête -> invalidateTags(event-E)
  t6                                             GET /stats -> MISS -> SELECT
                                                 -> voit 'paid' -> chiffres justes
```

> [!NOTE]
> Reste-t-il une fenêtre ? Une lecture qui a commencé son `SELECT` **avant** `t4` et écrit en cache **après** `t5` pourrait encore remettre un ancien résultat. C'est beaucoup plus improbable (il faut qu'un calcul complet chevauche à la fois le commit et l'invalidation), et c'est là que `default_lifetime: 600` sert de filet. Une solution parfaite demanderait des numéros de version comparés à la lecture ; ce n'est pas justifié pour un tableau de bord. Savoir dire « voici la fenêtre restante, voici pourquoi je l'accepte » est une vraie compétence de senior.

### 6.3 Les trois moments « après commit »

Où placer l'invalidation pour qu'elle soit **après** le travail ? Dans Fety, les écritures arrivent par trois portes :

1. une **requête HTTP** (commande, annulation, modification d'événement par l'organisateur) ;
2. un **message Messenger** traité par le worker (confirmation de paiement par webhook, remboursement, expiration des commandes, Modules 5 et 6) ;
3. une **commande console** (`app:checkout:rush` du Module 5, fixtures, scripts).

À chaque porte, on choisit un moment où le travail est forcément terminé :

| Porte | Moment choisi | Pourquoi c'est après le commit |
|---|---|---|
| HTTP | `kernel.response`, priorité `-1024` | le contrôleur / processor a fini, sa transaction est commitée |
| Worker | middleware Messenger, après `$stack->next()->handle()` | le handler a fini, sa transaction est commitée |
| Console | `console.terminate` | la commande est terminée |

D'où une conception en **deux temps** : le listener Doctrine **collecte** les tags sales pendant les flushs, et **vide** sa liste à l'un de ces trois moments.

### 6.4 `StatsCacheInvalidator`

Crée `api/src/Stats/StatsCacheInvalidator.php` :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

use App\Entity\Event;
use App\Entity\Order;
use App\Entity\TicketType;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps the stats cache honest.
 *
 * 1. Collect: every persisted/updated/removed Order, TicketType or Event
 *    marks its event's and its organizer's tags as dirty.
 * 2. Invalidate LATER, once the work is committed: before the HTTP response
 *    is sent, after a worker handled a message (InvalidateStatsMiddleware), at
 *    the end of a console command.
 *
 * Why not invalidate in the Doctrine listener directly? Orders change inside
 * explicit transactions (OrderLifecycle). Invalidating before COMMIT leaves
 * a window where a concurrent dashboard request recomputes the figures from
 * the OLD rows and caches them again, until the next order. Invalidating
 * after commit closes it.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::postRemove)]
final class StatsCacheInvalidator implements ResetInterface
{
    /** @var array<string, true> */
    private array $dirtyTags = [];

    public function __construct(
        private readonly StatsCache $cache,
    ) {
    }
```

Le long commentaire de classe **raconte le bug** qu'on vient d'analyser. C'est une excellente pratique : le prochain développeur qui se dira « c'est compliqué, je vais simplifier en invalidant directement dans `postUpdate` » lira pourquoi il ne faut pas.

- Les trois `#[AsDoctrineListener]` enregistrent la classe pour trois événements Doctrine. Contrairement à un *entity listener* (attaché à une seule entité), un listener Doctrine reçoit **toutes** les entités : on filtrera nous-mêmes.
- `$dirtyTags` est un tableau `tag => true`. Pourquoi pas une simple liste ? Parce que pendant un flush, la même commande peut déclencher plusieurs événements, et dix commandes du même événement donnent dix fois le même tag. Utiliser le tag comme **clé** dédoublonne gratuitement (un « ensemble », *set*, en PHP).
- La classe n'est pas `readonly` : elle a un état qui change (`$dirtyTags`). Seul `$cache` est `readonly`.

Les trois méthodes appelées par Doctrine :

```php
    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->track($args->getObject());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->track($args->getObject());
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $this->track($args->getObject());
    }
```

Et la collecte :

```php
    private function track(object $entity): void
    {
        $event = match (true) {
            $entity instanceof Order => $entity->getEvent(),
            $entity instanceof TicketType => $entity->getEvent(),
            $entity instanceof Event => $entity,
            default => null,
        };

        if (null === $event) {
            return;
        }

        // getId() on a Doctrine proxy does not trigger a query.
        $this->dirtyTags[StatsCache::eventTag($event->getId()->toRfc4122())] = true;
        if (null !== $organizer = $event->getOrganizer()) {
            $this->dirtyTags[StatsCache::organizerTag($organizer->getId()->toRfc4122())] = true;
        }
    }
```

- `match (true)` est l'idiome PHP 8 pour une série de conditions : la première branche dont la condition vaut `true` gagne. Chaque entité est ramenée à **son événement**.
- `default => null` : toutes les autres entités (`User`, `Ticket`, `Venue`, `RefreshToken`…) sont ignorées. Le listener est appelé pour chaque entité de chaque flush : il doit être **très** rapide pour les cas ignorés. Ici, c'est trois `instanceof`.
- « getId() on a Doctrine proxy does not trigger a query » : `$order->getEvent()` peut renvoyer un **proxy** (un objet de substitution que Doctrine charge paresseusement à la première utilisation, *lazy loading*). Appeler `getId()` sur un proxy ne déclenche pas de requête : l'identifiant est déjà connu. En revanche, `getOrganizer()` peut en déclencher une (charger l'événement). C'est acceptable : cela n'arrive qu'une fois par événement et par requête, grâce à la *identity map* de Doctrine.

Puis le vidage, branché sur deux événements Symfony :

```php
    #[AsEventListener(KernelEvents::RESPONSE, priority: -1024)]
    #[AsEventListener(ConsoleEvents::TERMINATE)]
    public function flush(): void
    {
        if ([] === $this->dirtyTags) {
            return;
        }

        $tags = array_keys($this->dirtyTags);
        $this->dirtyTags = [];
        $this->cache->invalidate($tags);
    }
```

- `#[AsEventListener(KernelEvents::RESPONSE, priority: -1024)]` : appelé quand le noyau a fabriqué la réponse HTTP, **avant** de l'envoyer. La priorité `-1024` (très basse) le place **après** tous les autres listeners de `kernel.response`. À ce moment, le processor API Platform a terminé et sa transaction est commitée.
- Pourquoi `kernel.response` et pas `kernel.terminate` (qui s'exécute **après** l'envoi de la réponse, donc sans faire attendre le client) ? Parce qu'avec `kernel.terminate`, le client reçoit sa réponse « commande créée » et peut demander le tableau de bord **avant** que l'invalidation ait eu lieu : il verrait ses propres chiffres périmés. Avec `kernel.response`, quand le client reçoit la réponse, le cache est déjà invalidé. C'est la garantie **« lis tes propres écritures »** (*read-your-writes*). Le coût : quelques millisecondes de plus sur la réponse.
- `#[AsEventListener(ConsoleEvents::TERMINATE)]` : à la fin de toute commande console.
- `[] === $this->dirtyTags` : comparaison stricte, et sortie immédiate dans le cas le plus courant (une requête GET n'a rien sali). Pas d'aller-retour vers la base pour rien.
- On **vide la liste avant** d'appeler `invalidate()`. Si `invalidate()` lève une exception (base indisponible), on ne réessaiera pas en boucle les mêmes tags à la requête suivante.

Enfin, le `reset()` :

```php
    /** Between two requests of a long-running worker (FrankenPHP worker mode). */
    public function reset(): void
    {
        $this->dirtyTags = [];
    }
```

Rappel — Module 1 : FrankenPHP tourne en **worker mode** : le même processus PHP, avec les mêmes services en mémoire, traite des milliers de requêtes à la suite. Un service avec un état (ici `$dirtyTags`) risquerait de « fuir » d'une requête à l'autre. Symfony appelle `reset()` sur tous les services qui implémentent `ResetInterface` entre deux requêtes (le service `services_resetter`). Normalement, `flush()` a déjà vidé la liste ; `reset()` est la ceinture en plus des bretelles, par exemple si une exception a empêché `kernel.response`.

> [!NOTE]
> Et si une requête échoue après le flush mais avant le commit (rollback) ? Les tags ont été notés, et seront invalidés en fin de requête (`kernel.response` est aussi déclenché pour les réponses d'erreur). On invalide alors des chiffres qui n'ont pas changé : c'est **inutile mais sans danger**. En cache, on préfère toujours invalider trop que pas assez.

### 6.5 Le côté worker : un middleware Messenger

Dans le worker, il n'y a ni `kernel.response` ni `console.terminate` entre deux messages : la commande `messenger:consume` tourne des heures. Il faut un point d'accroche **après chaque message**. Messenger fournit exactement cela : les **middlewares**.

Rappel — Module 5 : un message passe par une **pile de middlewares** avant d'atteindre son handler, comme les couches d'un oignon. Chaque middleware peut agir avant et après l'appel au suivant (`$stack->next()->handle(...)`).

Crée `api/src/Stats/InvalidateStatsMiddleware.php` :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Worker side of StatsCacheInvalidator: a handled message (payment webhook,
 * expiry, refund...) may have changed orders; their dashboards are
 * invalidated once the handler is done, i.e. after its transaction.
 */
final readonly class InvalidateStatsMiddleware implements MiddlewareInterface
{
    public function __construct(
        private StatsCacheInvalidator $invalidator,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            // Messages dispatched during a web request are flushed with the response.
            if (null !== $envelope->last(ReceivedStamp::class)) {
                $this->invalidator->flush();
            }
        }
    }
}
```

- `$stack->next()->handle(...)` : on laisse passer le message jusqu'au handler. Quand cette ligne rend la main, le handler a fini, avec sa transaction.
- `try { ... } finally { ... }` : le bloc `finally` s'exécute **toujours**, que le handler réussisse ou lève une exception. Même si un paiement échoue au milieu, ce qui a pu être commité est invalidé.
- **`ReceivedStamp`** : un **tampon** (*stamp*) est une métadonnée collée à l'enveloppe d'un message. Messenger ajoute un `ReceivedStamp` quand un message est **reçu depuis un transport** par un worker. S'il est absent, c'est qu'on est en train de **dispatcher** le message (par exemple pendant une requête web qui envoie un e-mail en asynchrone, ou un message traité en synchrone). Dans ce cas, on ne vide pas : la requête web le fera au `kernel.response`. Le commentaire le dit : « Messages dispatched during a web request are flushed with the response. » Sans ce test, on invaliderait au milieu d'une requête HTTP, potentiellement **avant** le commit de cette requête : on retomberait dans la course de la section 6.2.

Ce middleware n'est pas découvert automatiquement : il faut l'enregistrer sur le bus. Dans `api/config/packages/messenger.yaml`, ajoute la clé `buses` :

```yaml
framework:
    messenger:
        # Messages still failing after the retries land here.
        # Inspect / replay: bin/console messenger:failed:show | messenger:failed:retry
        failure_transport: failed

        default_bus: messenger.bus.default
        buses:
            messenger.bus.default:
                middleware:
                    # Clears the dashboards touched by a handled message (App\Stats).
                    - App\Stats\InvalidateStatsMiddleware

        transports:
            # ...
```

- `default_bus: messenger.bus.default` : dès qu'on déclare `buses`, il faut dire lequel est le bus par défaut (celui injecté pour `MessageBusInterface`).
- `middleware:` : la liste des middlewares **ajoutés** à ceux de Symfony. Ils s'insèrent avant `send_message` et `handle_message` (les middlewares par défaut qui envoient ou exécutent le message), donc ils **enveloppent** l'exécution du handler. C'est exactement ce qu'il faut.

Vérifie l'ordre :

```bash
docker compose exec php bin/console debug:messenger
```

Et le middleware dans la pile :

```bash
docker compose exec php bin/console debug:container messenger.bus.default.middleware.App\\Stats\\InvalidateStatsMiddleware
```

> [!ASTUCE]
> Si la deuxième commande ne trouve pas ce nom exact, ce n'est pas grave : le nom interne du service varie selon les versions. L'important est que `debug:container --tag=messenger.middleware` ou le test de la section 7 prouvent qu'il est bien appelé.

### 6.6 Récapitulatif du flux

```text
  HTTP  POST /api/orders
        OrderPlacer : BEGIN ... flush() ... COMMIT
                         |
                         +-- postPersist(Order) --> dirtyTags += event-E, organizer-O
        processor fini, réponse construite
        kernel.response (prio -1024) --> invalidateTags([event-E, organizer-O])
        réponse 201 envoyée au client

  WORKER  ProcessPaymentEvent (ReceivedStamp)
        InvalidateStatsMiddleware
          -> handler : BEGIN ... flush() ... COMMIT
                         +-- postUpdate(Order) --> dirtyTags += ...
          <- finally : flush() --> invalidateTags([...])
        message suivant (dirtyTags vide)

  CONSOLE  bin/console app:checkout:rush ...
        ... flush() ... --> dirtyTags += ...
        console.terminate --> invalidateTags([...])
```

## 7. Tester ce qu'on a construit

Le fichier de test est `api/tests/Api/Stats/StatsTest.php`. Il étend `CheckoutTestCase` (Module 5), qui fournit `onSale()`, `cart()`, `runWorker()`, `dbValue()`, `eventOf()`, `organizerOf()`, et hérite lui-même d'`ApiTestCase` (Module 3 : `client()`, `clientAs()`, base remise à zéro par DAMA, cache vidé en `setUp`). Le Module 9 détaille toute cette mécanique ; ici, concentrons-nous sur ce que les tests prouvent.

### 7.1 Les aides privées

En bas du fichier, quatre aides rendent les tests lisibles :

```php
    private function statsUrl(Event $event): string
    {
        return '/api/organizer/events/'.$event->getId().'/stats';
    }

    /**
     * @param array<int, array{TicketType, int}> $lines
     *
     * @return string the order id
     */
    private function order(User $customer, array $lines): string
    {
        $order = static::clientAs($customer)->request('POST', '/api/orders', ['json' => self::cart($lines)])->toArray();
        self::assertResponseStatusCodeSame(201);
        self::runWorker(); // free orders queue their confirmation e-mail

        return $order['id'];
    }
```

```php
    /** Demo payment of a pending order, confirmed by the worker as in production. */
    private function pay(string $orderId): void
    {
        $customer = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT u.email FROM orders o JOIN users u ON u.id = o.customer_id WHERE o.id = ?', [$orderId]);
        $client = static::clientAs(UserFactory::find(['email' => $customer]));
        $client->request('POST', '/api/orders/'.$orderId.'/checkout');
        $client->request('POST', '/api/orders/'.$orderId.'/fake-payment');
        self::assertResponseStatusCodeSame(202);
        self::runWorker();
    }
```

`pay()` rejoue le **vrai** chemin de paiement : `checkout`, puis le paiement de démonstration (`fake-payment`, Module 6) qui répond `202 Accepted` et met un message dans la file, puis `runWorker()` qui traite ce message comme le ferait le worker. Ce n'est pas un raccourci `UPDATE orders SET status = 'paid'` : on veut tester que l'invalidation **côté worker** fonctionne.

### 7.2 Le test des chiffres

`testEventDashboardFigures()` construit un scénario complet : un type Standard à 25 € (quota 10), un type Invitation gratuit (quota 5), une commande de 2 Standard payée puis remboursée, une de 3 Standard payée, une de 1 Standard laissée en attente, une de 2 Invitations (gratuite, donc payée immédiatement), et un billet scanné. Puis il vérifie **tout** le résumé d'un coup :

```php
        $sales = $stats['sales'];
        self::assertSame([
            'capacity' => 15,
            'sold' => 5,
            'held' => 1,
            'available' => 9,
            'fillRate' => 0.3333,
            'orders' => ['pending' => 1, 'paid' => 2, 'cancelled' => 0, 'expired' => 0, 'refunded' => 1],
            'grossCents' => 12500,
            'refundedCents' => 5000,
            'netCents' => 7500,
            'discountCents' => 0,
            'averageOrderCents' => 3750,
        ], $sales['summary']);
```

Vérifions les chiffres de tête, c'est un excellent exercice :

- capacité : 10 + 5 = **15** ;
- vendus : 3 Standard payés + 2 Invitations = **5** (les 2 remboursés ne comptent plus) ;
- bloqués : la commande en attente = **1** ;
- disponibles : 15 − 5 − 1 = **9** ;
- remplissage : 5 / 15 = **0.3333** ;
- net : 3 × 2 500 + 0 = **7 500** ; remboursé : 2 × 2 500 = **5 000** ; brut : **12 500** ;
- panier moyen : 7 500 / 2 commandes payées = **3 750**.

`assertSame` sur le tableau complet vérifie aussi **l'ordre et la présence** de toutes les clés (dont `cancelled` et `expired` à zéro). Puis les entrées :

```php
        $attendance = $stats['attendance'];
        self::assertSame(5, $attendance['ticketsIssued'], 'refunded tickets are cancelled, not counted');
        self::assertSame(1, $attendance['checkedIn']);
        self::assertSame(4, $attendance['notYetArrived']);
        self::assertSame(0.2, $attendance['checkInRate']);
```

Le message `'refunded tickets are cancelled, not counted'` s'affichera si l'assertion échoue : il explique **la règle** testée.

### 7.3 Le test des fuseaux et des jours vides

```php
    public function testSalesByDayFillsTheGapsInTheEventTimeZone(): void
    {
        $ticketType = self::onSale(['priceCents' => 0]);
        $event = self::eventOf($ticketType);
        $first = $this->order(UserFactory::createOne(), [[$ticketType, 1]]);
        $second = $this->order(UserFactory::createOne(), [[$ticketType, 2]]);

        // 23:30 UTC on Nov 1 is already Nov 2 (00:30) in Paris; the second sale is 2 days later.
        $db = static::getContainer()->get(Connection::class);
        $db->executeStatement("UPDATE orders SET paid_at = '2026-11-01 23:30:00' WHERE id = ?", [$first]);
        $db->executeStatement("UPDATE orders SET paid_at = '2026-11-04 10:00:00' WHERE id = ?", [$second]);

        $stats = static::clientAs(self::organizerOf($ticketType))->request('GET', $this->statsUrl($event))->toArray();

        self::assertSame([
            ['date' => '2026-11-02', 'orders' => 1, 'tickets' => 1, 'revenueCents' => 0],
            ['date' => '2026-11-03', 'orders' => 0, 'tickets' => 0, 'revenueCents' => 0],
            ['date' => '2026-11-04', 'orders' => 1, 'tickets' => 2, 'revenueCents' => 0],
        ], $stats['sales']['salesByDay']);
    }
```

Les billets sont gratuits : la commande est payée tout de suite, sans passer par le paiement. On réécrit ensuite les dates de paiement **directement en SQL** pour fabriquer un cas limite précis. Pourquoi le cache ne gêne-t-il pas ici ? Parce qu'aucune lecture des statistiques n'a encore eu lieu dans ce test : le cache est vide.

> [!NOTE]
> Pourquoi 23:30 UTC ? En novembre, Paris est à UTC+1 : 23 h 30 UTC le 1er = 00 h 30 le 2 à Paris. Avec 22:30 UTC on serait encore le 1er à Paris, et le test ne prouverait plus rien sur le fuseau.

Le test vérifie trois choses en une : le **regroupement dans le fuseau de l'événement** (le 1er à 23 h 30 UTC devient le 2), le **comblement** du 3 novembre, et l'**ordre** chronologique.

### 7.4 Le test du cache et de son invalidation

C'est le test le plus important du module.

```php
    public function testSalesFiguresAreCachedUntilAnOrderChanges(): void
    {
        $ticketType = self::onSale(['priceCents' => 2500, 'quota' => 10]);
        $event = self::eventOf($ticketType);
        $organizer = self::organizerOf($ticketType);

        $before = static::clientAs($organizer)->request('GET', $this->statsUrl($event))->toArray();
        self::assertSame(10, $before['sales']['summary']['capacity']);

        // Behind Doctrine's back: no invalidation, the cached figures are served.
        static::getContainer()->get(Connection::class)
            ->executeStatement('UPDATE ticket_types SET quota = 50 WHERE id = ?', [$ticketType->getId()->toRfc4122()]);
        $cached = static::clientAs($organizer)->request('GET', $this->statsUrl($event))->toArray();
        self::assertSame(10, $cached['sales']['summary']['capacity']);
        self::assertSame($before['sales']['computedAt'], $cached['sales']['computedAt']);
```

L'astuce pédagogique (et de test) est là : on modifie le quota **dans le dos de Doctrine**, avec un `UPDATE` SQL direct. Aucun listener n'est appelé, donc aucune invalidation. Si la deuxième lecture renvoie encore `10` et le même `computedAt`, c'est la **preuve** qu'elle vient du cache. Sans cache, elle renverrait `50`.

```php
        // A new order (web request) invalidates the event's figures...
        $orderId = $this->order(UserFactory::createOne(), [[$ticketType, 2]]);
        $afterOrder = static::clientAs($organizer)->request('GET', $this->statsUrl($event))->toArray()['sales']['summary'];
        self::assertSame(50, $afterOrder['capacity']);
        self::assertSame(2, $afterOrder['held']);
        self::assertSame(0, $afterOrder['sold']);
```

Une commande passée par l'API invalide le tag de l'événement (porte HTTP, `kernel.response`). La lecture suivante recalcule : elle voit enfin le quota de `50` (modifié plus tôt) et les 2 places bloquées.

```php
        // ... and so does its payment, confirmed by the worker.
        $this->pay($orderId);
        $afterPayment = static::clientAs($organizer)->request('GET', $this->statsUrl($event))->toArray()['sales']['summary'];
        self::assertSame(0, $afterPayment['held']);
        self::assertSame(2, $afterPayment['sold']);
        self::assertSame(5000, $afterPayment['netCents']);
    }
```

Le paiement est confirmé par le **worker** (`runWorker()` dans `pay()`, qui dispatche le message avec un `ReceivedStamp`) : c'est la porte « middleware Messenger » qui est testée. Si tu retires le middleware de `messenger.yaml`, ce test échoue sur `held` qui vaut encore 2.

> [!ATTENTION]
> Ce test ne fonctionne que parce que le cache **survit** entre deux requêtes du même test. Le client de test d'API Platform **redémarre le noyau** entre deux requêtes ; un cache en mémoire (`array`) serait vidé à chaque fois et le test « cached » échouerait. Ici, le pool est dans PostgreSQL : il survit. Et entre deux **tests**, `ApiTestCase::setUp()` appelle `cache.global_clearer` pour repartir propre (piège réel du §7 du guide, détaillé au Module 9). Mais attention : DAMA annule les écritures SQL de chaque test par une transaction… y compris celles de la table `cache_items`, ce qui aide aussi à l'isolation.

### 7.5 Les tests d'accès et de synthèse

`testOnlyTheOrganizerOrAnAdminSeesTheFigures()` vérifie la matrice d'accès complète : anonyme → 401, client → 403, autre organisateur → 403, admin → 200, UUID inconnu → 404, identifiant pas UUID → 404. Six cas, six lignes de code. Ce genre de test est celui qui protège d'une régression de sécurité.

`testOrganizerOverview()` vérifie la synthèse, et en particulier que **les ventes d'un autre organisateur ne comptent jamais** (`$elsewhere`), ainsi que l'invalidation du tag organisateur :

```php
        // Cached, then refreshed by the next order on one of the organizer's events.
        $this->pay($this->order(UserFactory::createOne(), [[$soon, 1]]));
        $refreshed = static::clientAs($organizer)->request('GET', '/api/organizer/stats')->toArray();
        self::assertSame(5, $refreshed['ticketsSold']);
```

### 7.6 Lancer les tests

Recopie `api/tests/Api/Stats/StatsTest.php` depuis le dépôt de référence (ou réécris-le en t'appuyant sur ce qui précède), puis :

```bash
docker compose exec php bin/phpunit tests/Api/Stats
```

Résultat attendu :

```text
.....                                                               5 / 5 (100%)

OK (5 tests, ...assertions)
```

Puis toute la suite, pour vérifier que l'invalidateur (appelé à **chaque** flush) ne casse rien ailleurs :

```bash
docker compose exec php bin/phpunit
```

Et l'analyse statique :

```bash
docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G
```

Si PHPStan se plaint de `Method App\Stats\StatsQueries::organizerOverview() should return array{...} but returns array{...}`, c'est que ton *array shape* PHPDoc ne correspond pas exactement aux clés renvoyées : relis l'orthographe des clés.

**Point de contrôle** : `bin/phpunit` est vert, PHPStan est OK. Tu peux committer :

```bash
git add -A
git commit -m "feat(api): organizer dashboards with cached SQL aggregates and live check-ins"
```

## 8. Étude de cas : l'organisateur dont l'IRI valait `/api/me` (`cced2cd`)

Une heure après le commit des statistiques, en construisant le front (Module 10), un bug est apparu. Ce n'est pas un bug du cache : c'est un bug d'API Platform révélé par les nouveaux écrans. Il mérite une section entière, parce qu'il est subtil, réel, et qu'il t'arrivera.

### 8.1 Le symptôme

Sur la page publique d'un événement (`GET /api/events/{id}` en JSON-LD), l'organisateur apparaît ainsi (réponse simplifiée) :

```json
{
  "@id": "/api/events/0193...",
  "title": "Concert de Mahaleo",
  "organizer": {
    "@id": "/api/me",
    "displayName": "Rado Events"
  }
}
```

`"@id": "/api/me"` ! Pour **tous** les organisateurs de **tous** les événements. Or `/api/me` signifie « l'utilisateur connecté ». Un client qui suit ce lien obtient… son propre profil. Et un cache côté front qui identifie les objets par leur `@id` (c'est le principe de JSON-LD) considère que tous les organisateurs sont **le même objet**.

### 8.2 Ce qu'est une IRI pour API Platform

En JSON-LD / Hydra, chaque ressource a un identifiant global, son **IRI** (*Internationalized Resource Identifier*, une URL au sens large), dans la clé `@id`. API Platform le fabrique avec son `IriConverter` : pour un objet `User`, il cherche **une opération `Get` (item) de la ressource `User`**, et remplit son `uriTemplate` avec l'identifiant de l'objet.

Problème : `User` avait **deux** opérations `Get`. Voici l'ordre **avant** le correctif (extrait de `git show cced2cd`) :

```php
    operations: [
        new Post(uriTemplate: '/auth/register', /* ... */),
        new Get(
            uriTemplate: '/me',
            description: 'Profil de l\'utilisateur connecté.',
            security: "is_granted('ROLE_USER')",
            provider: CurrentUserProvider::class,
            name: 'me_get',
        ),
        new Patch(uriTemplate: '/me', /* ... */),
        new Post(uriTemplate: '/me/password', /* ... */),
        // Canonical IRI of a user: readable by the user themself or an admin only.
        new Get(security: "is_granted('ROLE_ADMIN') or object == user"),
    ],
```

Règle d'API Platform : **la première opération `Get` d'une ressource fabrique l'IRI de ses objets**. Ici, c'était `/me`, un URI **sans variable** `{id}`. API Platform l'a donc rempli… sans rien remplacer : `/api/me` pour tout le monde. Aucune erreur, aucun avertissement.

### 8.3 Le correctif

Le correctif tient en un déplacement de ligne. `api/src/Entity/User.php`, état actuel :

```php
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/auth/register',
            status: 201,
            description: 'Crée un compte client ou organisateur.',
            input: RegistrationRequest::class,
            processor: RegisterUserProcessor::class,
            name: 'auth_register',
        ),
        // Canonical IRI of a user: readable by the user themself or an admin only.
        // Must be the FIRST Get: API Platform builds the @id of every User
        // (e.g. an event's organizer) from the first item operation; /me first
        // made every user's IRI "/api/me".
        new Get(security: "is_granted('ROLE_ADMIN') or object == user"),
        new Get(
            uriTemplate: '/me',
            description: 'Profil de l\'utilisateur connecté.',
            security: "is_granted('ROLE_USER')",
            provider: CurrentUserProvider::class,
            name: 'me_get',
        ),
        // ...
```

Le `Get` canonique (`/api/users/{id}`, URI par défaut) est maintenant le **premier** : il fabrique les IRI. Son `security` (`object == user` : seul l'utilisateur lui-même ou un admin peut le lire) garantit qu'exposer cette URL ne fuit rien : n'importe qui voit l'IRI de l'organisateur, mais personne d'autre que lui ne peut **suivre** le lien.

Remarque le commentaire : il dit **pourquoi l'ordre compte** et **ce qui s'est passé** quand il était faux. Sans ce commentaire, un collègue qui « range » les opérations par ordre alphabétique ou par URL réintroduirait le bug.

> [!ASTUCE]
> Une autre solution aurait été de dire explicitement à API Platform quelle opération utiliser pour l'IRI : par exemple en passant `operation:` à l'`IriConverter`, ou en donnant à `/me` un `uriTemplate` qui n'est pas une opération « item » canonique. Fety a choisi la solution la plus simple et la plus visible : l'ordre, plus un commentaire, plus un test.

### 8.4 Le test de non-régression

Un bug corrigé sans test reviendra. Le commit ajoute à `api/tests/Api/Catalog/EventCatalogTest.php` :

```php
    public function testTheOrganizerIriIsTheirOwnNotMe(): void
    {
        $event = EventFactory::new()->published()->startingIn(10)->create();
        $organizer = $event->getOrganizer() ?? throw new \LogicException('Event without organizer.');

        $page = static::client()->request('GET', '/api/events/'.$event->getId(), [
            'headers' => ['Accept' => 'application/ld+json'],
        ])->toArray();

        self::assertSame('/api/users/'.$organizer->getId(), $page['organizer']['@id']);
    }
```

Note le `'Accept' => 'application/ld+json'` : `ApiTestCase::client()` envoie par défaut `Accept: application/json` (JSON simple, sans `@id`). Pour voir l'IRI, il faut demander du JSON-LD. Le nom du test (`TheOrganizerIriIsTheirOwnNotMe`) se lit comme une phrase et décrit le bug.

Pour reproduire le bug dans ton dépôt : inverse les deux `Get`, lance ce test, observe l'échec :

```text
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'/api/users/0193...'
+'/api/me'
```

Remets l'ordre, relance : vert.

### 8.5 Les leçons

1. **L'ordre des déclarations peut avoir un sens.** Avec les attributs PHP, on a l'impression de décrire des faits sans ordre. Ce n'est pas toujours vrai.
2. **Les tests de forme ne suffisent pas.** Tous les tests passaient : ils vérifiaient `displayName`, pas `@id`. Un test qui vérifie un **lien** aurait vu le bug.
3. **Le front est un excellent testeur.** Les bugs de contrat (IRI, format) se voient quand un vrai client consomme l'API.
4. **Un commit de correctif est petit et ciblé** : 2 fichiers, 17 lignes. Il se lit en une minute et se cherche facilement avec `git log --grep`.

```bash
git show cced2cd --stat
```

Résultat attendu :

```text
 api/src/Entity/User.php                    |  7 +++++--
 api/tests/Api/Catalog/EventCatalogTest.php | 12 ++++++++++++
 2 files changed, 17 insertions(+), 2 deletions(-)
```

## Ce qu'un recruteur peut te demander

**1. Pourquoi calculer les statistiques en SQL plutôt qu'en PHP avec Doctrine ?**
Parce que charger les entités pour les compter hydrate des milliers d'objets et provoque du N+1 : temps et mémoire explosent avec le volume. La base agrège des millions de lignes en millisecondes et ne renvoie que quelques lignes. J'utilise DBAL pour avoir accès aux fonctions PostgreSQL (`FILTER`, `generate_series`, `date_bin`) et éviter l'hydratation.

**2. À quoi sert `COUNT(*) FILTER (WHERE ...)` ?**
À calculer plusieurs agrégats aux conditions différentes en une seule passe sur les données, par exemple vendus / bloqués / chiffre d'affaires par type de billet. C'est l'équivalent lisible de `SUM(CASE WHEN ... END)`, et contrairement à un `WHERE`, il n'élimine pas les lignes d'un `LEFT JOIN`.

**3. Comment regroupes-tu des ventes par jour quand les dates sont stockées en UTC ?**
Je convertis dans le fuseau de l'événement : `paid_at AT TIME ZONE 'UTC' AT TIME ZONE :tz`, puis `::date`. Le premier `AT TIME ZONE` transforme le timestamp nu en instant, le second donne l'heure murale locale. Pour avoir les jours sans vente, `generate_series` entre le min et le max, en `LEFT JOIN`, avec `COALESCE(..., 0)`.

**4. Pourquoi un cache taggé ?**
Pour invalider par groupe sans connaître les clés : chaque résultat porte les tags de son événement et de son organisateur, et une commande invalide ces deux tags. En interne, invalider un tag incrémente sa version : c'est en O(1), quel que soit le nombre de clés.

**5. Pourquoi stocker ce cache dans PostgreSQL plutôt que dans des fichiers ou Redis ?**
Le cache doit être partagé entre le conteneur web et le worker Messenger, sinon l'un invalide et l'autre sert des chiffres périmés. Les fichiers et APCu sont locaux à un conteneur. Redis serait idéal mais c'est une infrastructure de plus ; PostgreSQL est déjà là. Une lecture par clé primaire coûte environ une milliseconde, bien moins que l'agrégat.

**6. Quel est le problème si on invalide le cache dans un listener Doctrine `postUpdate` ?**
L'événement est émis pendant le flush, donc avant le COMMIT. Une requête concurrente peut alors avoir un cache miss, relire les anciennes lignes (isolation READ COMMITTED) et remettre les anciens chiffres en cache : l'invalidation est perdue. Il faut noter les tags pendant le flush et invalider après le commit : en `kernel.response`, après le handler dans un middleware Messenger, en `console.terminate`.

**7. Pourquoi `kernel.response` et pas `kernel.terminate` ?**
Avec `kernel.terminate`, le client reçoit la réponse avant l'invalidation et peut relire ses propres chiffres périmés. `kernel.response` garantit le *read-your-writes*, pour quelques millisecondes de plus.

**8. Raconte un bug que tu as corrigé avec API Platform.**
L'IRI de tous les utilisateurs valait `/api/me`. API Platform construit l'IRI d'un objet avec la première opération `Get` de la ressource, et la première était `/me`, sans `{id}`. J'ai mis le `Get` canonique en premier, avec un commentaire qui explique pourquoi, et un test de non-régression qui vérifie l'`@id` de l'organisateur en JSON-LD.

## Résumé du module

- Un tableau de bord est un **read model** : des DTO `readonly` exposés avec `#[ApiResource]` et une seule opération `Get`, alimentés par un **provider**, sans entité ni table.
- Les agrégats se calculent **en SQL avec DBAL** (`StatsQueries`) : une requête par bloc, quel que soit le volume. Les statuts viennent des enums (constantes) ; toute valeur extérieure passe en **paramètre lié**.
- `FILTER` calcule plusieurs agrégats conditionnels en une passe ; `COALESCE` remplace les `NULL` des agrégats vides ; les sous-requêtes corrélées évitent la multiplication des lignes (*fan-out*) des jointures.
- `AT TIME ZONE 'UTC' AT TIME ZONE :tz` donne l'heure locale d'un timestamp UTC sans fuseau ; `generate_series` comble les jours vides ; `date_bin` découpe en tranches de 15 minutes.
- Les contrats d'API sont stables : tous les statuts présents, jours vides inclus, montants en centimes, une ligne par devise, ordres déterministes.
- Les **ventes** sont en cache (pool `stats.cache`, adaptateur `doctrine_dbal`, `tags: true`, durée de vie de 600 s comme filet) ; les **entrées** sont toujours lues en direct (requête indexée).
- `StatsCache` centralise noms de clés et de tags ; `#[Target('stats.cache')]` injecte le bon pool.
- `StatsCacheInvalidator` **collecte** les tags sales dans les listeners Doctrine et **invalide après le commit** : `kernel.response` (priorité -1024), `InvalidateStatsMiddleware` (messages reçus par le worker, `ReceivedStamp`), `console.terminate`. `reset()` protège le worker mode.
- Invalider avant le COMMIT ouvre une fenêtre où des chiffres périmés sont remis en cache.
- Le correctif `cced2cd` : la **première** opération `Get` fabrique l'IRI ; `/me` en premier donnait `/api/me` à tous les utilisateurs.

## Mémo des commandes

| Commande | Rôle |
|---|---|
| `docker compose exec php bin/console make:migration` | génère la migration de `cache_items` |
| `docker compose exec php bin/console doctrine:migrations:migrate --no-interaction` | applique les migrations |
| `docker compose exec php bin/console doctrine:schema:validate` | vérifie mapping ↔ base |
| `docker compose exec php bin/console cache:pool:clear stats.cache` | vide le cache des statistiques |
| `docker compose exec php bin/console cache:pool:list` | liste les pools de cache |
| `docker compose exec php bin/console debug:router \| grep stats` | vérifie les routes des tableaux de bord |
| `docker compose exec php bin/console debug:messenger` | affiche bus, messages et handlers |
| `docker compose exec database psql -U app -d fety -c "SELECT ..."` | teste une requête SQL à la main |
| `docker compose exec php bin/phpunit tests/Api/Stats` | lance les tests du module |
| `git show a9fb5d7 --stat` / `git show cced2cd` | compare avec le dépôt de référence |

## Exercices

Tous les exercices se font dans `D:\Projects\fety-tuto`, chacun sur sa branche (`git switch -c exo/8-1`, etc.), à partir de l'état de fin de module.

### Exercice 8.1 — Tester une requête dans psql ⭐

**Objectif** : te familiariser avec `date_bin`, `AT TIME ZONE` et `generate_series` hors de PHP.

**Consignes** :
1. Ouvre `psql` dans le conteneur `database`.
2. Écris une requête qui affiche, pour l'instant UTC `2026-03-29 00:30:00`, le jour et l'heure locaux à `Europe/Paris` et à `Indian/Antananarivo`.
3. Écris une requête qui génère tous les jours du 28 février au 2 mars 2028 (année bissextile).
4. Écris une requête qui place `2026-12-12 20:44:59` dans sa tranche de 15 minutes, puis dans sa tranche de 30 minutes.

**Indice** : `generate_series(DATE '...', DATE '...', INTERVAL '1 day')`.

**Vérification** : Paris donne `2026-03-29 01:30:00` (pas encore l'heure d'été, qui commence à 2 h locales) ; Antananarivo `03:30:00` ; 4 jours générés dont le 29 février ; tranches `20:30:00` (15 min) et `20:30:00` (30 min).

### Exercice 8.2 — Les codes promo dans le tableau de bord ⭐

**Objectif** : ajouter un agrégat simple en suivant les conventions du module.

**Consignes** :
1. Ajoute à `SalesSummary` une propriété `int $promoOrders` : le nombre de commandes **payées** ayant utilisé un code promo (rappel Module 5 : `orders.promo_code_id` non nul).
2. Calcule-la dans `StatsQueries::summary()` sans requête supplémentaire, en modifiant la requête existante.
3. Mets à jour l'assertion de `testEventDashboardFigures()`.

**Indice** : un `FILTER` de plus dans le `SELECT ... GROUP BY status`.

**Vérification** : `bin/phpunit tests/Api/Stats` est vert, et le JSON contient `promoOrders`.

### Exercice 8.3 — Reproduire le bug de l'IRI ⭐

**Objectif** : voir de tes yeux le bug `cced2cd`.

**Consignes** :
1. Dans `User.php`, déplace le `Get` canonique après les opérations `/me`.
2. Lance `testTheOrganizerIriIsTheirOwnNotMe`.
3. Appelle `GET /api/events/{id}` avec `Accept: application/ld+json` et observe `organizer.@id`.
4. Remets l'ordre correct.

**Vérification** : le test échoue avec `'/api/me'` en valeur obtenue, puis repasse au vert.

### Exercice 8.4 — Prouver la course « avant commit » ⭐⭐

**Objectif** : comprendre par l'expérience pourquoi on invalide après le commit.

**Consignes** :
1. Dans une branche jetable, modifie `StatsCacheInvalidator` pour invalider **directement** dans `track()` (appel immédiat de `$this->cache->invalidate(...)`).
2. Écris (sur papier ou en commentaire) le scénario temporel exact qui produit des chiffres périmés, avec deux terminaux : un qui exécute une transaction `psql` manuelle (`BEGIN; UPDATE orders ...;` sans `COMMIT`) pendant que l'autre appelle le tableau de bord.
3. Rejoue-le réellement : dans `psql`, `BEGIN; UPDATE ticket_types SET quota = 99 WHERE id = '...';`, puis `cache:pool:clear stats.cache` (pour simuler l'invalidation prématurée), puis appelle le tableau de bord, puis `COMMIT;`, puis rappelle le tableau de bord.
4. Explique ce que tu observes.

**Vérification** : après le `COMMIT`, le tableau de bord affiche encore l'ancien quota, avec un `computedAt` postérieur à l'invalidation.

### Exercice 8.5 — Les ventes par type de billet et par jour ⭐⭐

**Objectif** : combiner `FILTER`, `AT TIME ZONE` et `generate_series` dans une nouvelle requête.

**Consignes** :
1. Ajoute à `DailySales` une propriété `array $ticketsByType` (`array<string, int>` : nom du type de billet ⇒ billets payés ce jour-là).
2. Écris la requête (une seule) qui renvoie `day, ticket_type_name, tickets` pour les commandes payées, groupées par jour local et par type.
3. Fusionne en PHP avec la série de jours existante (les jours vides ont un tableau vide).
4. Écris un test qui vérifie deux types sur deux jours différents.

**Indice** : ici, joindre `order_items` est correct : on somme des quantités par ligne, sans compter les commandes.

**Vérification** : le nouveau test passe, l'ancien `testSalesByDayFillsTheGapsInTheEventTimeZone()` aussi (adapte-le si besoin).

### Exercice 8.6 — Réduire la portée de l'invalidation ⭐⭐

**Objectif** : réfléchir à la granularité des tags.

**Consignes** :
1. Explique pourquoi une commande sur l'événement E1 invalide aussi `event-sales-E2` du même organisateur.
2. Modifie `EventStatsProvider` pour ne poser **que** le tag de l'événement sur `event-sales-*`.
3. Cherche un cas où ce changement produirait des chiffres périmés (indice : qu'est-ce qui, dans `SalesFigures`, dépend de l'organisateur ?). Conclus : le changement est-il sûr ?
4. Écris un test qui prouve qu'une commande sur E1 ne recalcule plus E2 (compare `computedAt`).

**Vérification** : le test passe, et ta conclusion de l'étape 3 est argumentée.

### Exercice 8.7 — Un en-tête HTTP de fraîcheur ⭐⭐

**Objectif** : exposer l'âge des données au client.

**Consignes** :
1. Ajoute un listener `kernel.response` (ou utilise le contexte de l'opération) qui ajoute l'en-tête `X-Stats-Computed-At` aux réponses de `/api/organizer/stats`, avec la valeur de `computedAt`.
2. Ajoute aussi `Cache-Control: private, no-store` pour qu'aucun proxy ne garde ces données personnelles.
3. Teste les deux en-têtes.

**Indice** : `$event->getRequest()->attributes->get('data')` contient l'objet renvoyé par le provider avec API Platform.

**Vérification** : `assertResponseHasHeader('X-Stats-Computed-At')` et `Cache-Control` contient `no-store`.

### Exercice 8.8 — Mini-projet : statistiques par code promo ⭐⭐⭐

**Objectif** : refaire toute la chaîne du module sur un nouveau besoin.

**Consignes** :
1. Crée une ressource `PromoCodeStats` exposée en `GET /api/organizer/events/{id}/promo-stats` : pour chaque code promo de l'événement, le nombre de commandes payées, la remise totale accordée, le chiffre d'affaires net généré, et le taux d'utilisation (`utilisations / limite`, ou `null` si illimité).
2. Écris la requête SQL dans `StatsQueries` (les codes sans utilisation doivent apparaître).
3. Mets le résultat en cache avec les bons tags, via `StatsCache`.
4. Assure l'invalidation : la création ou la modification d'un `PromoCode` doit invalider ces chiffres. Modifie `StatsCacheInvalidator` en conséquence.
5. Sécurité : même matrice d'accès que `EventStats` (401/403/404).
6. Tests : chiffres, cache puis invalidation par une commande, invalidation par modification d'un code promo, matrice d'accès.

**Vérification** : `bin/phpunit` vert, `phpstan analyse` OK, `php-cs-fixer fix --dry-run` sans diff.

## Corrigés

### Corrigé 8.1

```bash
docker compose exec database psql -U app -d fety
```

```sql
-- 2. Un instant UTC vu de deux fuseaux
SELECT TIMESTAMP '2026-03-29 00:30:00' AT TIME ZONE 'UTC' AT TIME ZONE 'Europe/Paris'        AS paris,
       TIMESTAMP '2026-03-29 00:30:00' AT TIME ZONE 'UTC' AT TIME ZONE 'Indian/Antananarivo' AS tana;

-- 3. Les jours autour du 29 février
SELECT d::date FROM generate_series(DATE '2028-02-28', DATE '2028-03-02', INTERVAL '1 day') AS d;

-- 4. Tranches de 15 et 30 minutes
SELECT date_bin('15 minutes', TIMESTAMP '2026-12-12 20:44:59', TIMESTAMP '2000-01-01') AS t15,
       date_bin('30 minutes', TIMESTAMP '2026-12-12 20:44:59', TIMESTAMP '2000-01-01') AS t30;
```

Résultat attendu :

```text
        paris        |        tana
---------------------+---------------------
 2026-03-29 01:30:00 | 2026-03-29 03:30:00

     d
------------
 2028-02-28
 2028-02-29
 2028-03-01
 2028-03-02

         t15         |         t30
---------------------+---------------------
 2026-12-12 20:30:00 | 2026-12-12 20:30:00
```

Le 29 mars 2026 est le jour du passage à l'heure d'été en Europe (à 01 h 00 UTC). À 00 h 30 UTC, Paris est encore en UTC+1. Une heure plus tard, il serait en UTC+2 : c'est pour cela qu'on stocke un **nom** de fuseau, jamais un décalage fixe. `20:44:59` tombe dans `[20:30, 20:45[` pour 15 min et dans `[20:30, 21:00[` pour 30 min.

### Corrigé 8.2

Dans `SalesSummary`, ajoute en dernier paramètre :

```php
        public int $averageOrderCents,
        /** Paid orders that used a promo code. */
        public int $promoOrders,
```

Dans `StatsQueries::summary()`, la requête devient :

```php
        $promos = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT status, COUNT(*) AS orders, SUM(total_cents) AS total_cents, SUM(discount_cents) AS discount_cents,
                    COUNT(*) FILTER (WHERE promo_code_id IS NOT NULL) AS promo_orders
             FROM orders WHERE event_id = :event GROUP BY status',
            ['event' => $eventId],
        ) as $row) {
            $status = (string) $row['status'];
            $orders[$status] = (int) $row['orders'];
            $totals[$status] = (int) $row['total_cents'];
            $discounts[$status] = (int) $row['discount_cents'];
            $promos[$status] = (int) $row['promo_orders'];
        }
```

et dans le `new SalesSummary(...)` :

```php
            promoOrders: $promos[self::PAID] ?? 0,
```

Dans le test, ajoute `'promoOrders' => 0,` à la fin du tableau attendu (le scénario n'utilise pas de code promo). Pour un vrai test, ajoute une commande avec `self::cart($lines, 'CODE')` après avoir créé un code promo avec sa factory (Module 4), et attends `1`.

Remarque : `COUNT(*) FILTER` à l'intérieur d'un `GROUP BY status` compte par statut ; on ne garde que la ligne `paid`. Vérifie le nom exact de la colonne dans ta migration du Module 2 (`promo_code_id`).

### Corrigé 8.3

L'ordre fautif :

```php
        new Get(
            uriTemplate: '/me',
            // ...
            name: 'me_get',
        ),
        // ... Patch /me, Post /me/password ...
        new Get(security: "is_granted('ROLE_ADMIN') or object == user"),
```

```bash
docker compose exec php bin/phpunit --filter testTheOrganizerIriIsTheirOwnNotMe
```

Résultat attendu :

```text
1) App\Tests\Api\Catalog\EventCatalogTest::testTheOrganizerIriIsTheirOwnNotMe
Failed asserting that two strings are identical.
-'/api/users/0193...'
+'/api/me'
```

L'`IriConverter` prend la première opération item `Get` de `User` ; son `uriTemplate` `/me` n'a pas de variable, donc l'IRI est la même pour tous. Remets le `Get` canonique en premier ; le test repasse. Garde le commentaire : c'est lui qui empêchera la régression.

### Corrigé 8.4

Modification jetable dans `track()` :

```php
        $tags = [StatsCache::eventTag($event->getId()->toRfc4122())];
        // ... organizer tag ...
        $this->cache->invalidate($tags); // FAUX : avant le COMMIT
```

Scénario manuel (terminal 1 = psql, terminal 2 = curl) :

```text
T1  BEGIN;
T1  UPDATE ticket_types SET quota = 99 WHERE id = '<id>';
T2  bin/console cache:pool:clear stats.cache   (= l'invalidation prématurée)
T2  GET /stats   -> MISS -> SELECT -> quota encore 10 (T1 pas commitée)
                 -> remis en cache avec quota 10, computedAt = maintenant
T1  COMMIT;
T2  GET /stats   -> HIT -> quota 10   <-- PÉRIMÉ
```

Observation : après le `COMMIT`, la base contient 99, mais le cache sert 10 avec un `computedAt` **postérieur** au vidage : la preuve que la lecture concurrente a recalculé à partir de l'ancien état. Rien ne corrigera ce chiffre avant la prochaine modification de l'événement ou l'expiration (600 s). Avec l'invalidation après commit, le vidage aurait lieu **après** `COMMIT;`, et le `GET` suivant verrait 99. N'oublie pas d'annuler la modification de `track()` (`git restore`).

### Corrigé 8.5

La requête :

```php
        $paid = self::PAID;
        $rows = $this->db->fetchAllAssociative(
            "SELECT (o.paid_at AT TIME ZONE 'UTC' AT TIME ZONE :tz)::date AS day,
                    tt.name AS ticket_type,
                    SUM(oi.quantity) AS tickets
             FROM orders o
             JOIN order_items oi ON oi.order_id = o.id
             JOIN ticket_types tt ON tt.id = oi.ticket_type_id
             WHERE o.event_id = :event AND o.status = '{$paid}'
             GROUP BY day, tt.id, tt.name
             ORDER BY day, tt.position, tt.name",
            ['event' => $eventId, 'tz' => $timezone],
        );

        $byDay = [];
        foreach ($rows as $row) {
            $byDay[(string) $row['day']][(string) $row['ticket_type']] = (int) $row['tickets'];
        }
```

Puis, dans `salesByDay()`, en construisant chaque `DailySales` :

```php
            ticketsByType: $byDay[(string) $row['day']] ?? [],
```

Ajoute `/** @var array<string, int> */ public array $ticketsByType` à `DailySales`. Ici, la jointure est sûre : `SUM(oi.quantity)` additionne des lignes de commande, chacune une seule fois ; on ne compte pas de commandes. Dans le test, crée deux types, une commande de chaque à deux dates différentes (en réécrivant `paid_at` comme dans le test existant), et vérifie par exemple `['Standard' => 1]` le premier jour, `[]` le jour vide, `['VIP' => 2]` le dernier.

### Corrigé 8.6

1. `event-sales-E2` porte les tags `event-E2` **et** `organizer-O`. Une commande sur E1 marque `event-E1` et `organizer-O` : le second tag invalide aussi E2.
2. Dans `EventStatsProvider` :

```php
        $tags = [StatsCache::eventTag($eventId)];
        // plus de tag organisateur sur les chiffres d'un événement
```

3. Rien dans `SalesFigures` (résumé, types de billet, ventes par jour) ne dépend d'un autre événement ou de l'organisateur lui-même : tout est filtré par `event_id`. Toute modification qui change ces chiffres passe par une `Order`, un `TicketType` ou l'`Event` E2 lui-même, qui marquent `event-E2`. Le changement est donc **sûr**, et plus efficace pour un organisateur qui a beaucoup d'événements. Le tag organisateur reste indispensable sur `organizer-overview-*`. (Seul argument pour garder l'ancien comportement : pouvoir tout invalider pour un organisateur d'un coup, par exemple après une correction manuelle.)
4. Test :

```php
    public function testAnOrderOnOneEventKeepsTheOtherEventCached(): void
    {
        $organizer = UserFactory::new()->organizer()->create();
        $e1 = TicketTypeFactory::createOne(['event' => EventFactory::new()->published()->startingIn(5)->with(['organizer' => $organizer])]);
        $e2 = TicketTypeFactory::createOne(['event' => EventFactory::new()->published()->startingIn(6)->with(['organizer' => $organizer])]);

        $before = static::clientAs($organizer)->request('GET', $this->statsUrl(self::eventOf($e2)))->toArray();
        $this->order(UserFactory::createOne(), [[$e1, 1]]);
        $after = static::clientAs($organizer)->request('GET', $this->statsUrl(self::eventOf($e2)))->toArray();

        self::assertSame($before['sales']['computedAt'], $after['sales']['computedAt']);
    }
```

(À placer dans `StatsTest`, qui a déjà `order()` et `statsUrl()`. Si les deux appels tombent dans la même seconde, `computedAt` serait identique même sans cache : fige l'horloge avec `ClockSensitiveTrait` et avance-la entre les deux appels pour un test robuste.)

### Corrigé 8.7

`api/src/Stats/StatsFreshnessListener.php` :

```php
<?php

declare(strict_types=1);

namespace App\Stats;

use App\ApiResource\OrganizerDashboard;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

#[AsEventListener(KernelEvents::RESPONSE)]
final class StatsFreshnessListener
{
    public function __invoke(ResponseEvent $event): void
    {
        $data = $event->getRequest()->attributes->get('data');
        if (!$data instanceof OrganizerDashboard) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->set('X-Stats-Computed-At', $data->computedAt->format(\DATE_ATOM));
        $response->headers->set('Cache-Control', 'private, no-store');
    }
}
```

Test :

```php
        static::clientAs($organizer)->request('GET', '/api/organizer/stats');
        self::assertResponseHasHeader('X-Stats-Computed-At');
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
```

Symfony normalise l'ordre des directives de `Cache-Control` (ordre alphabétique) : compare avec `no-store, private`, ou utilise `assertStringContainsString('no-store', ...)` sur l'en-tête. Pourquoi `private, no-store` ? Ces chiffres sont personnels (le CA d'un organisateur) : un proxy partagé ou un CDN ne doit jamais les garder.

### Corrigé 8.8

Démarche (le code complet suit la structure du module) :

1. **DTO** `App\Stats\PromoCodeSales` (`code`, `paidOrders`, `discountCents`, `netCents`, `?float usageRate`) et ressource `App\ApiResource\PromoCodeStats` (`id` identifiant, `list<PromoCodeSales> $codes`, `computedAt`), opération `Get` sur `/organizer/events/{id}/promo-stats`, `security: "is_granted('ROLE_ORGANIZER')"`, provider dédié.
2. **Requête** :

```sql
SELECT pc.code, pc.max_uses,
       COUNT(o.id) FILTER (WHERE o.status = 'paid')                      AS paid_orders,
       COALESCE(SUM(o.discount_cents) FILTER (WHERE o.status = 'paid'), 0) AS discount_cents,
       COALESCE(SUM(o.total_cents) FILTER (WHERE o.status = 'paid'), 0)    AS net_cents
FROM promo_codes pc
LEFT JOIN orders o ON o.promo_code_id = pc.id
WHERE pc.event_id = :event
GROUP BY pc.id
ORDER BY pc.code
```

`LEFT JOIN` + `FILTER` : les codes jamais utilisés apparaissent avec des zéros. `COUNT(o.id)` (et non `COUNT(*)`) ne compte pas la ligne `NULL` produite par le `LEFT JOIN`. Adapte les noms de colonnes (`max_uses`, `promo_code_id`) à ton entité `PromoCode` du Module 4. Le taux : `null === $maxUses ? null : Ratio::of($paidOrders, $maxUses)`.

3. **Provider** : copie la structure d'`EventStatsProvider` (UUID valide → 404, voter `EventVoter::MANAGE` → 403), puis `$this->cache->get('event-promo-'.$eventId, [StatsCache::eventTag($eventId)], fn () => ...)`.
4. **Invalidation** : dans `StatsCacheInvalidator::track()`, ajoute une branche :

```php
            $entity instanceof PromoCode => $entity->getEvent(),
```

Les commandes invalident déjà `event-<id>` : pas d'autre changement. Tout passe par le même tag, c'est la force du système.
5. **Tests** (`tests/Api/Stats/PromoCodeStatsTest.php`, qui étend `CheckoutTestCase`) : un code utilisé par une commande payée et un code jamais utilisé ; lecture ; `UPDATE` SQL direct pour prouver le cache ; nouvelle commande avec le code → chiffres à jour ; `PATCH /api/promo_codes/{id}` par l'organisateur → `computedAt` change ; matrice 401/403/403/200/404.
6. Termine par :

```bash
docker compose exec php bin/phpunit
docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G
docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff
```

Les trois doivent être verts : c'est exactement ce que la CI du Module 9 vérifiera.
