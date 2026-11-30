# Module 5 — Commande & concurrence

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - expliquer, schéma temporel à l'appui, pourquoi un code « lire puis écrire » vend deux fois la même place ;
> - empêcher la survente avec un **UPDATE atomique conditionnel** ;
> - poser un **verrou de ligne** (`PESSIMISTIC_WRITE`, `SELECT … FOR UPDATE`) et un **verrou applicatif** (`LockFactory`, verrous consultatifs PostgreSQL) ;
> - piloter une **transaction DBAL manuelle** et savoir pourquoi `wrapInTransaction` pose problème ;
> - choisir entre **409** et **422** ;
> - bloquer des places pendant 15 minutes puis les libérer automatiquement avec **Scheduler** + **Messenger** ;
> - configurer Messenger avec un transport asynchrone, des **retries** et un transport **failed** ;
> - prouver l'absence de survente sous vraie charge avec la commande `app:checkout:rush`.
>
> **Prérequis** : Modules 1 à 4 (+ Tome 1 Modules Doctrine et API Platform). **Durée estimée** : 10 à 12 heures. **Commit de référence** : `ced5a2c`.

## 1. Pourquoi cette étape ?

Le catalogue est en ligne. Maintenant, on vend. Et c'est là que tout se complique, parce qu'une billetterie a une particularité : **la demande arrive en même temps**. Le jour où les places d'un concert populaire ouvrent à 10 h 00, 3 000 personnes cliquent « Acheter » dans la même seconde pour 500 places. Ce n'est pas un cas limite : c'est **le** cas normal de ce métier.

Le besoin fonctionnel, lui, semble simple :

1. le client choisit « 2 × Fosse, 1 × Balcon » et clique « Commander » ;
2. l'API crée une commande **en attente** (*pending*) et **bloque** ces places pendant 15 minutes, le temps du paiement (Module 6) ;
3. s'il paie, la commande passe à **payée** et les billets sont émis ;
4. s'il abandonne (ou annule), les places **reviennent en vente**.

Voici ce qu'il ne faut jamais voir en production :

| Incident | Conséquence |
|---|---|
| **Survente** : 502 billets vendus pour 500 places | Deux personnes au même siège, sécurité incendie violée, remboursements, réputation détruite |
| **Double commande** au double clic | Le client est débité deux fois, ou bloque deux fois plus de places |
| Places bloquées **pour toujours** par des paniers abandonnés | L'événement affiche « complet » alors que la salle est à moitié vide |
| Places libérées **deux fois** (annulation + expiration simultanées) | `sold` devient faux : on revend des places déjà vendues |
| Panier **à moitié** réservé (ligne 1 OK, ligne 2 échoue) | Places fantômes bloquées sans commande |
| Prix envoyés **par le client** | Un billet à 50 € acheté 0,01 € |

Toutes ces erreurs, sauf la dernière, viennent de la **concurrence** : plusieurs choses qui se passent en même temps. C'est le sujet central de ce module. Prends ton temps sur la section 2 : c'est la plus importante du livre pour un entretien.

> [!NOTE]
> Code de référence : commit `ced5a2c` (« feat API: checkout with seat hold, expiry scheduler and anti-oversell guarantees »). Liste des fichiers : `git show ced5a2c --stat`. Dans ton dépôt : `git switch -c etape-5-commande`.

## 2. Comprendre la concurrence avant d'écrire une ligne

### 2.1 Deux requêtes, deux processus, une seule base

Rappel d'architecture (Module 1) : FrankenPHP traite les requêtes HTTP avec **plusieurs fils d'exécution PHP** en parallèle. Chacun a **sa propre connexion** à PostgreSQL et **son propre EntityManager**, avec ses propres objets en mémoire. Ils ne partagent **rien**, sauf la base de données.

```text
   Alice ──HTTP──► [ PHP thread 1 ]──connexion 1──┐
                     EntityManager 1               │
                     TicketType(sold=499) en RAM   ├──► [ PostgreSQL ]
                                                   │      ticket_types
   Bob   ──HTTP──► [ PHP thread 2 ]──connexion 2──┘      sold = 499
                     EntityManager 2                       quota = 500
                     TicketType(sold=499) en RAM
```

Le point clé : l'objet `TicketType` en mémoire n'est qu'une **photo** de la ligne au moment où on l'a lue. Dès que tu l'as lu, il peut être périmé.

### 2.2 Le code naïf : lire, vérifier, écrire

Voici ce qu'écrirait presque tout le monde la première fois :

> [!EXEMPLE]
> ```php
> // ❌ NE PAS FAIRE : read-then-write
> $ticketType = $repository->find($id);            // 1. lire
> if ($ticketType->getRemaining() < $quantity) {    // 2. vérifier
>     throw new \RuntimeException('Complet');
> }
> $ticketType->setSold($ticketType->getSold() + $quantity);  // 3. écrire
> $entityManager->flush();
> ```

Ce code est **correct** quand une seule personne l'exécute à la fois. Testé en local, il marche parfaitement. Et pourtant, voici ce qui se passe quand Alice et Bob achètent la **dernière** place à la même milliseconde :

```text
 temps   Alice (thread 1)                    Bob (thread 2)              base: sold
 ─────   ──────────────────────────────────  ──────────────────────────  ──────────
  t0     SELECT … → sold=499                                               499
  t1                                         SELECT … → sold=499           499
  t2     499 + 1 <= 500 ? oui ✔                                            499
  t3                                         499 + 1 <= 500 ? oui ✔        499
  t4     UPDATE SET sold = 500                                             500
  t5     COMMIT → commande A créée                                         500
  t6                                         UPDATE SET sold = 500         500
  t7                                         COMMIT → commande B créée     500
 ─────
 Résultat : 2 commandes, 2 billets, sold = 500.  Une place vendue DEUX fois.
```

Regarde bien `t6` : Bob écrit `sold = 500`, une valeur **calculée en PHP** à partir de sa photo périmée (499). Il écrase la mise à jour d'Alice. On appelle ça une **mise à jour perdue** (*lost update*), et la fenêtre entre la lecture et l'écriture une **condition de course** (*race condition*).

Pire : la base affiche `sold = 500`, tout semble cohérent. Personne ne voit le problème… jusqu'au soir du concert, quand deux personnes présentent un billet pour la même place. Avec 3 000 acheteurs simultanés, ce n'est pas une collision : ce sont **des dizaines**.

> [!ATTENTION]
> La contrainte `CHECK (sold <= quota)` du Module 2 ne sauve **pas** ce scénario : `sold` vaut 500, la contrainte est respectée. C'est le nombre de **commandes** qui est faux. Une contrainte CHECK est un filet de sécurité utile (elle empêcherait `sold = 501`), pas une solution à la concurrence.

> [!ANALOGIE]
> Deux caissiers d'un même cinéma consultent chacun le tableau papier : « place 12 libre ». Chacun vend la place 12 à son client, puis va cocher la case. La case est cochée, une seule fois. Mais deux clients ont un ticket pour la place 12.

### 2.3 Solution 1 : l'UPDATE atomique conditionnel

L'idée : ne plus jamais faire « vérifier en PHP puis écrire ». On demande à la base de faire **les deux en une seule instruction** :

```sql
UPDATE ticket_types
   SET sold = sold + 1
 WHERE id = :id
   AND sold + 1 <= quota;
```

Cette instruction est **atomique** : PostgreSQL pose un verrou sur la ligne le temps de la mise à jour. Si un autre UPDATE vise la même ligne, il **attend** que le premier ait terminé (COMMIT), puis **réévalue la condition `WHERE` sur la nouvelle valeur**. Le nombre de lignes modifiées (1 ou 0) dit si la réservation a réussi.

```text
 temps   Alice (thread 1)                    Bob (thread 2)              base: sold
 ─────   ──────────────────────────────────  ──────────────────────────  ──────────
  t0     UPDATE … WHERE sold+1 <= quota                                    499
         → ligne verrouillée, sold=500                                     (500)
  t1                                         UPDATE … WHERE sold+1<=quota
                                             ⏳ attend le verrou d'Alice
  t2     INSERT commande A ; COMMIT                                        500
                                             ◄── verrou libéré
  t3                                         réévalue : 500+1 <= 500 ? NON
                                             → 0 ligne modifiée
  t4                                         ROLLBACK → 422 « complet »    500
 ─────
 Résultat : 1 commande, sold = 500. Correct, quel que soit l'ordre d'arrivée.
```

Il n'y a plus de fenêtre : la vérification et l'écriture sont indissociables, et c'est la base, seule source de vérité, qui les sérialise.

C'est exactement ce que fait `TicketTypeRepository::reserve()`, écrit au Module 2 (`api/src/Repository/TicketTypeRepository.php`) :

```php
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
```

Trois remarques :

- C'est une requête **DQL** de mise à jour : elle part directement en SQL, **sans passer par l'Unit of Work** de Doctrine. L'objet `$ticketType` en mémoire ne sait pas que `sold` a changé ; d'où le `refresh()` juste après, qui relit la ligne. Sans lui, un `flush()` ultérieur pourrait réécrire l'ancienne valeur de `sold` !
- `release()` est le symétrique (`SET sold = sold - :quantity WHERE … AND sold >= :quantity`), et `PromoCodeRepository::consume()` applique la même idée aux codes promo : `WHERE (maxUses IS NULL OR usedCount < maxUses)`.
- Le setter `setSold()` **n'existe pas** dans `TicketType` : on a rendu le mauvais code impossible à écrire.

> [!NOTE]
> **Pourquoi PostgreSQL réévalue-t-il le WHERE ?** Au niveau d'isolation par défaut, **READ COMMITTED**, quand un `UPDATE` tombe sur une ligne verrouillée par une transaction en cours, il attend sa fin ; si elle a validé, PostgreSQL relit la **nouvelle version** de la ligne et revérifie la condition avant de la modifier. C'est ce comportement documenté qui rend l'UPDATE conditionnel sûr. Un **niveau d'isolation** définit ce qu'une transaction voit des modifications des autres ; tu n'as pas besoin de le changer ici.

### 2.4 Solution 2 : le verrou de ligne pessimiste (`SELECT … FOR UPDATE`)

L'UPDATE atomique est parfait quand la règle tient dans un `WHERE`. Mais certaines décisions demandent de **lire, réfléchir en PHP, puis écrire**. Exemple réel dans Fety : expirer une commande.

> « Si la commande est **encore** en attente **et** que son délai est dépassé, alors passe-la à *expirée* et rends ses places. »

Le danger : la tâche d'expiration lit la commande (pending), et pendant ce temps le client clique « Annuler » ou le paiement arrive. Les deux libèrent les places : **double libération**, `sold` devient trop bas, et on revend des places déjà vendues.

```text
 temps   Tâche d'expiration                  Client clique « Annuler »   sold
 ─────   ──────────────────────────────────  ──────────────────────────  ────
  t0     lit commande → pending, expirée ✔                                 3
  t1                                         lit commande → pending ✔      3
  t2     release(2) → sold = 1                                             1
  t3                                         release(2) → sold = -1 ✗
         (ou 0 grâce au garde-fou sold>=qty, mais les places d'un AUTRE
          client ont quand même été rendues)
  t4     status = expired ; COMMIT
  t5                                         status = cancelled ; COMMIT
```

La solution : **verrouiller la ligne de la commande** au moment de la lire. En SQL : `SELECT … FOR UPDATE`. Toute autre transaction qui veut verrouiller la même ligne **attend** que la première ait validé, puis lit la valeur **à jour**.

```text
 temps   Tâche d'expiration                  Client « Annuler »          statut
 ─────   ──────────────────────────────────  ──────────────────────────  ───────
  t0     BEGIN ; SELECT … FOR UPDATE                                       pending
         → pending, expirée ✔ (ligne verrouillée)
  t1                                         BEGIN ; SELECT … FOR UPDATE
                                             ⏳ attend
  t2     release ; status = expired ; COMMIT                               expired
                                             ◄── verrou libéré
  t3                                         lit → expired
                                             « cancel » interdit → 422
                                             ROLLBACK
```

On appelle ça un **verrou pessimiste** : on suppose qu'il y aura conflit, donc on bloque d'avance. Avec Doctrine : `LockMode::PESSIMISTIC_WRITE`. Le prix : la seconde transaction attend. On garde donc ces transactions **très courtes** (quelques millisecondes).

> [!NOTE]
> Il existe aussi le **verrou optimiste** (`#[ORM\Version]`) : on ne bloque rien, on ajoute une colonne `version` et l'UPDATE échoue si quelqu'un a modifié la ligne entre-temps. Il convient aux conflits **rares** (deux admins éditent la même fiche). Pour une ruée sur des places, les conflits sont la norme : l'optimiste ferait échouer et recommencer la majorité des requêtes. Fety n'en utilise pas.

### 2.5 Solution 3 : le verrou applicatif (`LockFactory`)

Dernier problème : le **double clic**. Alice clique deux fois sur « Commander » (ou a deux onglets). Deux requêtes identiques partent. Les UPDATE atomiques empêchent la survente, mais Alice obtient **deux commandes** et bloque deux fois plus de places.

On a bien une règle « une seule commande en attente par client et par événement » (`OrderRepository::hasPendingOrder()`). Mais c'est… un read-then-write :

```text
 temps   Requête 1 d'Alice                   Requête 2 d'Alice
 ─────   ──────────────────────────────────  ──────────────────────────────────
  t0     hasPendingOrder ? non                
  t1                                         hasPendingOrder ? non
  t2     reserve + INSERT commande ; COMMIT
  t3                                         reserve + INSERT commande ; COMMIT
 ─────   → 2 commandes pending pour Alice
```

Il n'y a pas de ligne unique à verrouiller ici (la commande n'existe pas encore). On verrouille donc une **idée** : « le passage en caisse du client Alice ». C'est un **verrou applicatif** nommé, par exemple `checkout.<uuid d'Alice>`, fourni par le composant **Symfony Lock**.

```text
 temps   Requête 1 d'Alice                   Requête 2 d'Alice
 ─────   ──────────────────────────────────  ──────────────────────────────────
  t0     acquire("checkout.alice") ✔
  t1                                         acquire("checkout.alice") ✗ (pris)
                                             → 409 Conflict, immédiatement
  t2     hasPendingOrder ? non → commande ; COMMIT
  t3     release("checkout.alice")
```

Où vit ce verrou ? S'il était dans un fichier (`flock`) ou en mémoire, il ne serait visible que sur **une** machine. Avec deux serveurs derrière un répartiteur de charge, chaque serveur aurait son propre verrou : inutile. Fety stocke le verrou dans PostgreSQL, sous forme de **verrou consultatif** (*advisory lock*) : un verrou nommé que PostgreSQL gère pour l'application, sans lien avec une table. Tous les processus de tous les serveurs qui parlent à la même base le partagent.

### 2.6 Récapitulatif : quel outil pour quel problème

```text
  Problème                         Outil                          Où dans Fety
  ───────────────────────────────  ─────────────────────────────  ──────────────────────
  Survente (stock)                 UPDATE … WHERE sold+n<=quota   TicketTypeRepository
  Code promo sur-utilisé           UPDATE … WHERE used<max        PromoCodeRepository
  Panier à moitié réservé          Transaction (tout ou rien)     OrderPlacer
  Double libération des places     SELECT … FOR UPDATE + relire   OrderLifecycle
  Double clic / deux onglets       Verrou applicatif nommé        PlaceOrderProcessor
  Doublon de référence improbable  Index UNIQUE                   orders.reference
  Valeur absurde (sold > quota)    Contrainte CHECK               migration Module 2
```

Retiens la hiérarchie : **d'abord** faire faire le travail à la base en une instruction ; **sinon** verrouiller la ligne concernée ; **sinon** verrouiller un nom. Et toujours garder un filet (contrainte UNIQUE / CHECK) au fond.

## 3. Préparer la configuration

### 3.1 Le délai de blocage, en paramètre

Combien de temps garde-t-on les places d'un panier non payé ? 15 minutes est un standard du secteur. Mais ce chiffre doit pouvoir changer sans toucher au code (un festival très demandé voudra 8 minutes). Dans `api/.env` :

```ini
###> app ###
# Minutes a pending order holds its seats before they go back on sale.
ORDER_HOLD_MINUTES=15
###< app ###
```

et dans `api/config/services.yaml` :

```yaml
parameters:
    # How long a pending order holds its seats before they go back on sale.
    app.order_hold_minutes: '%env(int:ORDER_HOLD_MINUTES)%'
```

Le préfixe `int:` est un **processeur de variable d'environnement** : il convertit la chaîne `"15"` en entier `15`. Sans lui, l'injection dans un paramètre typé `int` échouerait.

### 3.2 Le verrou dans PostgreSQL

Le composant Lock est déjà installé (Module 1). Sa configuration, `api/config/packages/lock.yaml`, tient en une ligne :

```yaml
framework:
    lock: '%env(LOCK_DSN)%'
```

On change seulement la valeur dans `api/.env` :

```ini
###> symfony/lock ###
# Choose one of the stores below
# postgresql+advisory://db_user:db_password@localhost/db_name
# Advisory locks: shared by every PHP process and server using this database.
LOCK_DSN=postgresql+advisory://app:app@database:5432/fety
###< symfony/lock ###
```

L'ancienne valeur, `flock`, utilisait des fichiers verrouillés dans `var/` : valable sur une seule machine seulement (section 2.5). Le schéma `postgresql+advisory` demande à Symfony d'utiliser les fonctions `pg_try_advisory_lock()` / `pg_advisory_unlock()` de PostgreSQL. Pas de table à créer, pas de migration.

> [!ATTENTION]
> L'hôte `database` est le nom du service Docker Compose. Si tu lances une commande **hors** conteneur, ce nom n'existe pas et tu verras `could not translate host name "database"`. Lance toujours les commandes avec `docker compose exec php …`.

### 3.3 Messenger : asynchrone, retries et file des échecs

> [!NOTE]
> **Rappel — Tome 1.** **Messenger** est le bus de messages de Symfony. On **envoie** (*dispatch*) un petit objet message ; un **handler** (classe marquée `#[AsMessageHandler]`) le traite. Avec un **transport** asynchrone, le message est d'abord stocké (dans une file), puis traité plus tard par un **worker** (`messenger:consume`), un processus qui tourne en boucle.

Ce module a besoin de Messenger pour deux raisons : la tâche récurrente d'expiration (via Scheduler, section 8), et, dès le Module 7, l'envoi d'e-mails sans faire attendre le client. Voici `api/config/packages/messenger.yaml` à la fin du commit :

```yaml
framework:
    messenger:
        # Messages still failing after the retries land here.
        # Inspect / replay: bin/console messenger:failed:show | messenger:failed:retry
        failure_transport: failed

        transports:
            # Background jobs (e-mails, PDF tickets...), stored in PostgreSQL:
            # no extra infrastructure to run. Consumed by the "worker" service.
            async:
                dsn: '%env(MESSENGER_TRANSPORT_DSN)%'
                retry_strategy:
                    max_retries: 3
                    delay: 1000
                    multiplier: 3
            failed: 'doctrine://default?queue_name=failed'
            sync: 'sync://'

        routing:
            Symfony\Component\Mailer\Messenger\SendEmailMessage: async

when@test:
    framework:
        messenger:
            transports:
                # Messages are kept in memory; tests assert on them without a worker.
                async: 'in-memory://'
```

Ligne par ligne :

- **`async`** : la file principale. `MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0` (déjà dans `.env`) la range dans la table `messenger_messages` de PostgreSQL. Pas de RabbitMQ ni Redis à installer et à payer : pour quelques milliers de messages par jour, PostgreSQL suffit largement.
- **`retry_strategy`** : si un handler lève une exception, le message est **réessayé** 3 fois, après 1 s, puis 3 s, puis 9 s (`delay × multiplier^n`). C'est l'**attente exponentielle** (*exponential backoff*) : on laisse au serveur SMTP ou à l'API tierce le temps de se remettre, sans le marteler.
- **`failure_transport: failed`** : après le dernier échec, le message n'est **pas perdu** : il est rangé dans la file `failed` (même table, autre `queue_name`). On l'inspecte avec `messenger:failed:show` et on le rejoue avec `messenger:failed:retry` une fois le bug corrigé.
- **`routing`** : les e-mails (`SendEmailMessage`) partent en asynchrone.
- **`when@test`** : en test, `async` est un transport **en mémoire**. Les messages ne partent nulle part ; les tests peuvent vérifier ce qui a été envoyé.

> [!ATTENTION]
> **Piège réel (il servira au Module 7).** Le transport `in-memory://` vit dans le conteneur de services. Or le client de test **redémarre le noyau** entre deux requêtes : la file est vidée. Pour vérifier l'effet d'un message, il faut exécuter le worker **juste après** la requête qui l'a envoyé, dans le même noyau.

La table `messenger_messages` est créée par une migration, avec un index pour « mes commandes » qu'on utilisera plus loin. `api/migrations/Version20261125130141.php` :

```php
    public function getDescription(): string
    {
        return 'Messenger queue table (async + failed transports), index for "my orders".';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE messenger_messages (id BIGINT GENERATED BY DEFAULT AS IDENTITY NOT NULL, body TEXT NOT NULL, headers TEXT NOT NULL, queue_name VARCHAR(190) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, available_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, delivered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750 ON messenger_messages (queue_name, available_at, delivered_at, id)');
        $this->addSql('CREATE INDEX idx_order_customer_created ON orders (customer_id, created_at)');
    }
```

Pourquoi une migration plutôt que `auto_setup=1` ? Avec `auto_setup`, Messenger crée sa table à la première utilisation, en production, sans trace dans l'historique des migrations. On préfère que **tout** le schéma soit versionné.

### 3.4 Une dépendance pour le cron

```bash
docker compose exec php composer require dragonmantank/cron-expression:^3.6
docker compose exec php bin/console doctrine:migrations:diff
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
```

`dragonmantank/cron-expression` permet à Scheduler de comprendre les expressions **cron** comme `30 3 * * *` (« tous les jours à 3 h 30 »). Sans elle, `RecurringMessage::cron()` lève une exception qui te demande de l'installer.

**Point de contrôle** : `docker compose exec php bin/console debug:messenger` liste le bus et ses handlers ; `docker compose exec php bin/console doctrine:migrations:status` indique `New Migrations: 0`.

## 4. Ce que le client envoie : un panier, rien d'autre

### 4.1 Le principe

Le corps de `POST /api/orders` est un **panier** : « quels billets, combien, et éventuellement un code promo ». **Rien d'autre.** Ni prix, ni total, ni événement, ni date d'expiration. Tout cela est calculé côté serveur. On le matérialise par deux DTO.

`api/src/Dto/Order/CreateOrderRequest.php` :

```php
/**
 * Body of POST /api/orders. Only WHAT the customer wants: prices, totals,
 * event and expiry are computed server-side, never trusted from the client.
 */
final class CreateOrderRequest
{
    /** @var list<OrderLine> */
    #[Assert\Count(min: 1, max: 10, minMessage: 'Le panier est vide.')]
    #[Assert\Valid]
    public array $items = [];

    #[Assert\Length(max: 32)]
    public ?string $promoCode = null;
}
```

`api/src/Dto/Order/OrderLine.php` :

```php
/**
 * One line of the cart: "2 × VIP". The ticket type is sent as an IRI
 * ("/api/ticket_types/0193…"), API Platform resolves it to the entity.
 */
final class OrderLine
{
    #[Assert\NotNull(message: 'Type de billet inconnu.')]
    public ?TicketType $ticketType = null;

    #[Assert\Range(min: 1, max: 20)]
    public int $quantity = 1;
}
```

Points importants :

- **`#[Assert\Valid]`** : sans lui, Symfony valide `CreateOrderRequest` mais **ne descend pas** dans les `OrderLine`. Une quantité de 0 passerait. `Valid` propage la validation aux objets contenus.
- **Le docblock `@var list<OrderLine>`** n'est pas qu'un commentaire : le Serializer de Symfony (avec `phpdocumentor/reflection-docblock`, installé au Module 1) le lit pour savoir qu'il doit transformer chaque élément du tableau JSON en `OrderLine`. Sans lui, `$items` serait un tableau de tableaux.
- **`ticketType` est une IRI** dans le JSON, résolue en entité. Une IRI vers un billet inexistant produit un **400** (*Bad Request*) — la requête est mal formée — et non un 422. Le test `testInvalidCartsAreRejectedByValidation` le vérifie.
- **`max: 10` lignes, `max: 20` par ligne** : des bornes grossières contre les abus. La vraie limite métier (`maxPerOrder` de chaque billet) est vérifiée plus loin.

Exemple de requête :

```http
POST /api/orders HTTP/1.1
Authorization: Bearer eyJ0eXAiOiJKV1Qi...
Content-Type: application/json

{
  "items": [
    { "ticketType": "/api/ticket_types/0193a1b2-...", "quantity": 2 },
    { "ticketType": "/api/ticket_types/0193a1b3-...", "quantity": 1 }
  ],
  "promoCode": "noel20"
}
```

### 4.2 La ressource `Order`

Dans `api/src/Entity/Order.php`, l'attribut `#[ApiResource]` :

```php
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/orders',
            description: 'Crée une commande à partir d\'un panier : les places sont bloquées pendant le délai de paiement.',
            security: "is_granted('ROLE_USER')",
            input: CreateOrderRequest::class,
            processor: PlaceOrderProcessor::class,
            name: 'order_create',
        ),
        new GetCollection(
            uriTemplate: '/me/orders',
            description: 'Les commandes de l\'utilisateur connecté, les plus récentes d\'abord.',
            security: "is_granted('ROLE_USER')",
            // createdAt has second precision; UUID v7 ids are time-ordered too.
            order: ['createdAt' => 'DESC', 'id' => 'DESC'],
            name: OrderOwnerExtension::MY_ORDERS,
        ),
        new Get(security: "is_granted('ORDER_VIEW', object)"),
        new Post(
            uriTemplate: '/orders/{id}/cancel',
            status: 200,
            description: 'Annule une commande en attente de paiement : les places sont remises en vente.',
            security: "is_granted('ORDER_CANCEL', object)",
            read: true,
            deserialize: false,
            validate: false,
            processor: CancelOrderProcessor::class,
            name: 'order_cancel',
        ),
    ],
    normalizationContext: ['groups' => ['order:read']],
)]
```

Tu reconnais les techniques du Module 4 :

- **`input: CreateOrderRequest::class`** : le corps est désérialisé dans le DTO, validé, puis passé au processor. L'entité `Order` n'est **jamais** remplie directement par le client. Il n'y a d'ailleurs aucun `denormalizationContext` : rien n'est inscriptible.
- **`/me/orders`** et non `GET /orders` : un client liste **ses** commandes. L'extension `OrderOwnerExtension` ajoute `WHERE customer = :moi`, même pour un admin (« me veut dire moi »).
- **Le tri `createdAt DESC, id DESC`** : `createdAt` a une précision à la seconde ; deux commandes dans la même seconde seraient dans un ordre aléatoire. Les UUID **v7** (Module 2) commencent par un horodatage en millisecondes : trier par `id` en second critère départage correctement.
- **`/orders/{id}/cancel`** : action métier, comme `/publish` au Module 4.

Le groupe `order:read` est posé sur les champs utiles de `Order`, `OrderItem` (`label`, `quantity`, `unitPriceCents`, `lineTotalCents`…) et, dans `Event`, sur `id`, `title`, `slug`, `startsAt`, `endsAt`, `timezone`, `coverImageUrl` : le récapitulatif de commande affiche l'événement sans charger tout le catalogue. Le client (`customer`) n'est **pas** exposé (le test vérifie `assertArrayNotHasKey('customer', $order)`).

Deux méthodes calculées méritent un coup d'œil :

```php
    #[Groups(['order:read'])]
    public function getOrderedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** The code as typed by the customer, the PromoCode resource itself is organizer-only. */
    #[Groups(['order:read'])]
    #[SerializedName('promoCode')]
    public function getPromoCodeLabel(): ?string
    {
        return $this->promoCode?->getCode();
    }
```

Exposer la relation `promoCode` directement donnerait une IRI `/api/promo_codes/…` que le client n'a pas le droit d'ouvrir (403). On expose plutôt le **texte** du code, sous le nom JSON `promoCode` grâce à `#[SerializedName]`.

## 5. `OrderPlacer` : la transaction tout-ou-rien

### 5.1 Pourquoi un service et pas tout dans le processor ?

`PlaceOrderProcessor` (section 6) s'occupe du **HTTP** : identité, verrou anti double clic, code 409. `OrderPlacer` contient la **logique métier** pure : on peut l'appeler depuis un test d'intégration (on le fera), une commande console ou un futur import, sans requête HTTP. Ce découpage (adaptateur HTTP mince + service métier) est une habitude à prendre.

### 5.2 Le code complet

`api/src/Checkout/OrderPlacer.php` :

```php
/**
 * Turns a cart into a pending order that HOLDS the seats for a few minutes.
 *
 * 1. Checks that need no locking (event on sale, max per order, promo code).
 * 2. One SQL transaction: atomic seat reservation per line (UPDATE … WHERE
 *    sold + n <= quota), atomic promo code use, order insert. Any failure rolls
 *    everything back: a customer never ends up with half a cart reserved.
 *
 * Free orders (total 0) skip payment and are confirmed immediately.
 */
final readonly class OrderPlacer
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TicketTypeRepository $ticketTypes,
        private PromoCodeRepository $promoCodes,
        private OrderRepository $orders,
        private OrderReferenceGenerator $references,
        #[Target('order')]
        private WorkflowInterface $orderWorkflow,
        private ClockInterface $clock,
        #[Autowire('%app.order_hold_minutes%')]
        private int $holdMinutes,
    ) {
    }

    public function place(User $customer, CreateOrderRequest $request): Order
    {
        $now = $this->clock->now();
        $lines = $this->mergeLines($request->items);
        $event = $this->assertSingleEventOnSale($lines, $now);

        if ($this->orders->hasPendingOrder($customer, $event, $now)) {
            throw new ConflictHttpException('Vous avez déjà une commande en attente de paiement pour cet événement : finalisez-la ou annulez-la.');
        }

        $promoCode = $this->findUsablePromoCode($event, $request->promoCode, $now);

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($lines as $index => [$ticketType, $quantity]) {
                if (!$this->ticketTypes->reserve($ticketType, $quantity)) {
                    throw CheckoutViolation::at("items[$index].quantity", $ticketType->isSoldOut() ? \sprintf('« %s » est complet.', $ticketType->getName()) : \sprintf('Il ne reste que %d place(s) en « %s ».', $ticketType->getRemaining(), $ticketType->getName()));
                }
            }

            if (null !== $promoCode && !$this->promoCodes->consume($promoCode)) {
                throw CheckoutViolation::at('promoCode', 'Ce code promo a atteint sa limite d\'utilisation.');
            }

            $order = new Order($customer, $event, $this->references->generate(), $now->modify(\sprintf('+%d minutes', $this->holdMinutes)));
            foreach ($lines as [$ticketType, $quantity]) {
                $order->addItem($ticketType, $quantity);
            }
            if (null !== $promoCode) {
                $order->applyPromoCode($promoCode);
            }
            $this->entityManager->persist($order);

            if ($order->isFree()) {
                $order->markPaid('free', null, $now);
                $this->orderWorkflow->apply($order, 'pay');
            }

            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return $order;
    }
    // ... mergeLines(), assertSingleEventOnSale(), findUsablePromoCode()
}
```

### 5.3 Les deux phases

La méthode `place()` a deux phases bien séparées.

**Phase 1 — vérifications sans verrou.** Fusion des lignes, un seul événement, billets en vente, maximum par commande, code promo valide, pas de commande déjà en attente. Ces vérifications portent sur des données qui changent rarement (dates, configuration) ; si l'une échoue, on répond tout de suite, sans ouvrir de transaction. On ne garde pas de verrou pendant qu'on fait des choses lentes ou inutiles.

**Phase 2 — la transaction.** Tout ce qui touche au **stock partagé** : réservation de chaque ligne (UPDATE atomique), consommation du code promo (UPDATE atomique), création de la commande. Le tout entre `beginTransaction()` et `commit()`.

```text
  Panier : 2 × Standard (reste 100), 5 × VIP (reste 2)

  BEGIN
    reserve(Standard, 2)   UPDATE … → 1 ligne   ✔  sold Standard : 0 → 2
    reserve(VIP, 5)        UPDATE … → 0 ligne   ✗  → exception 422
  ROLLBACK                                          sold Standard : 2 → 0
```

Sans transaction, la première réservation serait **définitive** : 2 places Standard bloquées pour une commande qui n'existe pas. Avec, PostgreSQL annule tout. C'est le sens de « tout ou rien » (l'**atomicité**, le A de ACID). Le test `testTheWholeCartIsRolledBackWhenOneLineFails` vérifie que `sold` du premier billet reste à 0 et qu'aucune commande n'existe.

> [!NOTE]
> Les verrous de ligne posés par les UPDATE sont gardés **jusqu'au COMMIT**. Si deux clients commandent « Standard + VIP » et « VIP + Standard » en même temps, chacun pourrait verrouiller une ligne et attendre l'autre : c'est un **interblocage** (*deadlock*). PostgreSQL le détecte et annule l'une des deux transactions (`SQLSTATE[40P01]`). Ici, le risque est faible (les paniers sont petits et la transaction courte) ; une protection simple consiste à trier les lignes par identifiant de billet avant de réserver, pour que tout le monde verrouille dans le même ordre. C'est l'exercice 5.6.

### 5.4 Piège réel : pourquoi pas `wrapInTransaction()` ?

Doctrine propose `$entityManager->wrapInTransaction(function () { ... })`, qui ouvre, valide ou annule pour toi. Plus court, plus élégant. Pourquoi Fety écrit-il la transaction à la main avec la **connexion DBAL** ?

> [!ATTENTION]
> **Piège réel rencontré pendant la construction.** `wrapInTransaction()` **ferme l'EntityManager** quand une exception remonte du callback. Or ici, l'exception est un cas **normal** : « complet » (422). Une fois l'EntityManager fermé, toute utilisation ultérieure dans la même requête — un listener, la sérialisation d'une erreur, un autre service — lève `The EntityManager is closed.`. Et en mode **worker** de FrankenPHP (Module 1), le même processus PHP sert les requêtes suivantes : un EntityManager fermé peut contaminer la suite. La transaction manuelle sur `$entityManager->getConnection()` annule la base **sans** fermer l'EntityManager.

Le motif à retenir :

```php
$connection->beginTransaction();
try {
    // ... travail
    $this->entityManager->flush();
    $connection->commit();
} catch (\Throwable $e) {
    $connection->rollBack();
    throw $e;          // on relance : l'appelant décide du code HTTP
}
```

Le `flush()` est **dans** la transaction : l'INSERT de la commande fait partie du tout-ou-rien. On attrape `\Throwable` (pas seulement `\Exception`) pour annuler aussi sur une `TypeError`.

### 5.5 Les vérifications de la phase 1

**Fusionner les lignes.**

```php
    /**
     * Same ticket type twice in the cart → one line (quantities added up),
     * so maxPerOrder cannot be bypassed by splitting lines.
     *
     * @param list<OrderLine> $items
     *
     * @return array<int, array{TicketType, int}> keyed by the index of the first occurrence
     */
    private function mergeLines(array $items): array
    {
        /** @var array<string, int> $indexById */
        $indexById = [];
        /** @var array<int, TicketType> $ticketTypes */
        $ticketTypes = [];
        /** @var array<int, int> $quantities */
        $quantities = [];

        foreach ($items as $index => $item) {
            \assert($item->ticketType instanceof TicketType);
            $id = $item->ticketType->getId()->toRfc4122();
            if (isset($indexById[$id])) {
                $quantities[$indexById[$id]] += $item->quantity;
                continue;
            }
            $indexById[$id] = $index;
            $ticketTypes[$index] = $item->ticketType;
            $quantities[$index] = $item->quantity;
        }

        $lines = [];
        foreach ($ticketTypes as $index => $ticketType) {
            $lines[$index] = [$ticketType, $quantities[$index]];
        }

        return $lines;
    }
```

Un malin limité à 4 billets par commande envoie `[3 × Fosse, 3 × Fosse]`. Chaque ligne passe la règle « 4 max ». La fusion produit une ligne de 6 → refusée (`testMaxPerOrderCannotBeBypassedBySplittingLines`). Les lignes gardent **l'index de leur première apparition**, pour que l'erreur pointe vers `items[0].quantity`, la ligne que le client voit dans son panier.

**Un seul événement, en vente, dans les limites.**

```php
    private function assertSingleEventOnSale(array $lines, \DateTimeImmutable $now): Event
    {
        $event = null;
        foreach ($lines as $index => [$ticketType, $quantity]) {
            $lineEvent = $ticketType->getEvent();
            \assert($lineEvent instanceof Event);

            if (null !== $event && $lineEvent !== $event) {
                throw CheckoutViolation::at("items[$index].ticketType", 'Une commande ne concerne qu\'un seul événement.');
            }
            $event = $lineEvent;

            if (!$ticketType->isOnSale($now)) {
                throw CheckoutViolation::at("items[$index].ticketType", \sprintf('« %s » n\'est pas en vente actuellement.', $ticketType->getName()));
            }
            if ($quantity > $ticketType->getMaxPerOrder()) {
                throw CheckoutViolation::at("items[$index].quantity", \sprintf('Maximum %d billet(s) « %s » par commande.', $ticketType->getMaxPerOrder(), $ticketType->getName()));
            }
        }
        \assert($event instanceof Event);

        return $event;
    }
```

Pourquoi un seul événement par commande ? Parce que l'événement porte la **devise**, l'organisateur qui sera payé (Module 6) et les règles de remboursement. Mélanger deux événements compliquerait tout pour un bénéfice minime. `isOnSale()` (Module 2) vérifie que l'événement est publié, pas commencé, et que la période de vente du billet est ouverte : un brouillon, un événement passé ou un billet pas encore en vente sont refusés (`testOnlyTicketsOnSaleCanBeBought`).

Ici, `$lineEvent !== $event` compare des **objets** : c'est sûr, car dans une même requête, l'EntityManager garantit qu'une ligne de la base correspond à **une seule** instance PHP (l'**identity map**).

**Le code promo.**

```php
    private function findUsablePromoCode(Event $event, ?string $code, \DateTimeImmutable $now): ?PromoCode
    {
        if (null === $code || '' === trim($code)) {
            return null;
        }

        $promoCode = $this->promoCodes->findOneForEvent($event, $code);
        if (null === $promoCode || !$promoCode->isUsable($now)) {
            throw CheckoutViolation::at('promoCode', 'Code promo invalide ou expiré.');
        }

        return $promoCode;
    }
```

`findOneForEvent()` normalise (`strtoupper(trim($code))`) : « noel20 » trouve « NOEL20 ». `isUsable()` vérifie actif, non expiré, pas épuisé. Mais attention : « pas épuisé » est ici une **lecture**. Le vrai garde-fou est le `consume()` atomique **dans** la transaction. La vérification de phase 1 sert à répondre vite et proprement dans 99 % des cas ; l'UPDATE atomique garantit le 1 % restant, quand deux clients utilisent le dernier usage en même temps.

> [!ANALOGIE]
> Le videur regarde ta carte à l'entrée (phase 1) : rapide, ça écarte les cas évidents. Mais c'est le tourniquet qui compte les entrées (phase 2) : même si deux personnes passent le videur en même temps, le tourniquet ne laissera entrer que le nombre prévu.

### 5.6 `CheckoutViolation` : une erreur métier au format validation

`api/src/Checkout/CheckoutViolation.php` :

```php
/**
 * Business rule broken during checkout → 422 with a regular violation list,
 * so the front shows the message next to the right cart line.
 */
final class CheckoutViolation
{
    public static function at(string $propertyPath, string $message): ValidationException
    {
        return new ValidationException(new ConstraintViolationList([
            new ConstraintViolation($message, null, [], null, $propertyPath, null),
        ]));
    }
}
```

Une **fabrique statique** qui produit une `ValidationException` d'API Platform avec un `propertyPath` comme `items[1].quantity`. La réponse a exactement le format d'une erreur de validation :

```json
{
  "status": 422,
  "violations": [
    { "propertyPath": "items[0].quantity", "message": "Il ne reste que 3 place(s) en « Fosse »." }
  ]
}
```

Le front affiche donc le message **sous la bonne ligne du panier**, avec le même code que pour une quantité vide. Le message est calculé **après** l'échec de `reserve()`, grâce au `refresh()` : `getRemaining()` donne le stock **réel** à cet instant, pas celui de la page affichée il y a deux minutes.

### 5.7 La référence de commande et la commande gratuite

`api/src/Checkout/OrderReferenceGenerator.php` génère des références lisibles au téléphone :

```php
/**
 * "FT-7K3D9QXA": 8 chars from an alphabet without look-alikes (0/O, 1/I/L),
 * easy to read over the phone. 31^8 ≈ 850 billion combinations; the unique
 * index on orders.reference stays the final guard.
 */
final readonly class OrderReferenceGenerator
{
    private const string ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(
        private OrderRepository $orders,
    ) {
    }

    public function generate(): string
    {
        do {
            $reference = 'FT-';
            for ($i = 0; $i < 8; ++$i) {
                $reference .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
            }
        } while ($this->orders->referenceExists($reference));

        return $reference;
    }
}
```

`random_int()` (et non `rand()`) est un générateur **cryptographiquement sûr** : les références ne sont pas devinables. La boucle `do … while` est elle-même un read-then-write (deux requêtes pourraient tirer la même référence entre la vérification et l'INSERT) ; avec 850 milliards de combinaisons, la probabilité est infime, et l'**index UNIQUE** sur `orders.reference` reste le garde-fou final : au pire, une requête sur des milliards échoue avec une erreur, jamais deux commandes avec la même référence. Remarque que le commentaire le dit honnêtement : c'est ce genre de lucidité qu'on attend d'un développeur confirmé.

**Commande gratuite** : `if ($order->isFree())`, on marque payée et on applique la transition `pay` du workflow `order` immédiatement. Pas de passage par Stripe pour 0 €. Le listener `IssueTicketsListener` (section 7.4) émet les billets. Le test `testFreeOrderIsConfirmedAtOnceWithItsTickets` vérifie 2 billets en base.

## 6. `PlaceOrderProcessor` : le verrou anti double clic

### 6.1 Le code

`api/src/State/Order/PlaceOrderProcessor.php` :

```php
/**
 * POST /api/orders.
 *
 * A per-customer lock serializes checkouts of the same account: a double
 * click (or two tabs) sends two requests, the second one gets a 409 instead
 * of creating a duplicate order. The lock lives in PostgreSQL (advisory lock),
 * so it holds across all PHP processes and servers.
 *
 * @implements ProcessorInterface<CreateOrderRequest, Order>
 */
final readonly class PlaceOrderProcessor implements ProcessorInterface
{
    public function __construct(
        private OrderPlacer $orderPlacer,
        private LockFactory $lockFactory,
        private Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Order
    {
        $customer = $this->security->getUser();
        \assert($customer instanceof User);

        $lock = $this->lockFactory->createLock('checkout.'.$customer->getId()->toRfc4122(), ttl: 30);
        if (!$lock->acquire()) { // non-blocking: fail fast rather than queue duplicates
            throw new ConflictHttpException('Une commande est déjà en cours de création pour ce compte.');
        }

        try {
            return $this->orderPlacer->place($customer, $data);
        } finally {
            $lock->release();
        }
    }
}
```

### 6.2 Les choix, un par un

- **Le nom du verrou** : `checkout.<uuid>`. Un verrou **par client**, pas un verrou global : Alice et Bob ne s'attendent pas l'un l'autre (sinon, 3 000 acheteurs feraient la queue un par un et la billetterie serait lente). Seules les requêtes d'**un même compte** sont sérialisées.
- **`acquire()` sans argument = non bloquant.** Si le verrou est pris, `acquire()` renvoie `false` immédiatement. On aurait pu écrire `acquire(true)` (attendre que la première requête finisse) ; mais la seconde requête trouverait alors une commande en attente et échouerait de toute façon. Mieux vaut répondre 409 tout de suite que faire attendre une requête vouée à l'échec.
- **`ttl: 30`** : durée de vie de 30 secondes. Si le processus PHP meurt brutalement au milieu (plantage, redémarrage du conteneur), le verrou ne reste pas pris éternellement. Avec le magasin PostgreSQL, un verrou consultatif est de toute façon libéré quand la connexion se ferme ; le TTL est une ceinture en plus des bretelles.
- **`try … finally`** : le verrou est libéré **quoi qu'il arrive**, succès, 422 ou exception imprévue. Oublier le `finally` est l'erreur classique : à la première exception, le client serait bloqué 30 secondes.

> [!NOTE]
> Le verrou et la règle `hasPendingOrder()` travaillent **ensemble**. Le verrou garantit qu'à un instant donné une seule requête d'Alice est dans `place()` ; donc la lecture « a-t-elle déjà une commande en attente ? » ne peut plus être faussée par une requête jumelle. Le read-then-write de la section 2.5 devient sûr, parce que personne d'autre ne peut écrire **pour ce client** pendant ce temps.

### 6.3 409 ou 422 ?

Le module utilise deux codes d'erreur, et la distinction est une question d'entretien fréquente.

| Code | Sens | Exemples dans Fety |
|---|---|---|
| **422** *Unprocessable Content* | La requête est bien formée, mais **son contenu** viole une règle métier. La renvoyer telle quelle échouera encore. Il faut **changer la demande**. | plus assez de places, quantité > max, code promo invalide, billet pas en vente, annuler une commande déjà annulée |
| **409** *Conflict* | La requête est valable en soi, mais elle entre en conflit avec **l'état actuel** d'une ressource ou une autre opération en cours. Il faut **résoudre le conflit** (attendre, finaliser l'autre). | double clic (verrou pris), une commande déjà en attente pour cet événement |

Fety lève `ConflictHttpException` (une exception HTTP de Symfony) pour les 409 : API Platform la convertit en réponse 409 avec le message. Pour les 422, `ValidationException`, qui produit la liste `violations`.

Le front s'en sert : sur 422, il affiche le message sous la ligne fautive ; sur 409 « commande déjà en attente », il propose « Reprendre ma commande en cours ».

**Point de contrôle** : avec un JWT de client (obtenu via `/api/auth/login`, Module 3) et l'IRI d'un billet en vente des fixtures :

```bash
curl -s -X POST http://localhost/api/orders \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"items":[{"ticketType":"/api/ticket_types/<id>","quantity":2}]}'
```

Résultat attendu : un JSON avec `"status":"pending"`, une `reference` `FT-XXXXXXXX`, un `expiresAt` 15 minutes plus tard. Relance la même commande : **409** « Vous avez déjà une commande en attente ».

## 7. Le cycle de vie : annuler sans libérer deux fois

### 7.1 Le workflow `order`

Défini au Module 2 dans `api/config/packages/workflow.yaml` :

```text
                    pay                 refund
  ┌─────────┐ ─────────────► ┌──────┐ ──────────► ┌──────────┐
  │ pending │                │ paid │             │ refunded │
  └────┬────┘                └──────┘             └──────────┘
       │ cancel   ┌───────────┐
       ├─────────►│ cancelled │      Les places sont BLOQUÉES en pending et paid,
       │ expire   └───────────┘      RENDUES sur cancel, expire, refund.
       └─────────►┌───────────┐
                  │  expired  │
                  └───────────┘
```

Une commande quitte `pending` par **exactement une** des trois transitions `pay`, `cancel`, `expire`. La machine à états l'impose : une fois `expired`, `cancel` et `pay` ne sont plus possibles. C'est notre garantie de **libération unique**… à condition de lire le **vrai** statut au moment de décider. D'où le verrou pessimiste.

### 7.2 `OrderLifecycle`

`api/src/Checkout/OrderLifecycle.php` :

```php
/**
 * Applies "order" workflow transitions safely when several actors may race:
 * the customer cancels while the expiry job runs, a payment webhook arrives
 * at the very second the hold ends...
 *
 * Every transition runs in a transaction holding a row lock on the order
 * (SELECT … FOR UPDATE) and re-reads its status: the second actor waits,
 * then sees the new status and the transition is refused. Seats are thus
 * released exactly once (see ReleaseHeldSeatsListener).
 */
final readonly class OrderLifecycle
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Target('order')]
        private WorkflowInterface $orderWorkflow,
        private ClockInterface $clock,
    ) {
    }

    /** Customer gives up a pending order: seats go back on sale right away. */
    public function cancel(Order $order): Order
    {
        $this->transition($order, 'cancel', function (Order $order): bool {
            if (!$this->orderWorkflow->can($order, 'cancel')) {
                throw new ValidationException(new ConstraintViolationList([new ConstraintViolation(\sprintf('Impossible d\'annuler une commande au statut « %s ».', $order->getStatus()->value), null, [], $order, 'status', null)]));
            }

            return true;
        });

        return $order;
    }

    /**
     * Called by the scheduler for each pending order past its hold time.
     *
     * @return bool false when the order changed in the meantime (paid, cancelled...)
     */
    public function expire(Uuid $orderId): bool
    {
        $order = $this->entityManager->find(Order::class, $orderId);
        if (null === $order) {
            return false;
        }

        return $this->transition($order, 'expire', fn (Order $order): bool => $this->orderWorkflow->can($order, 'expire')
            && $order->getExpiresAt() <= $this->clock->now());
    }

    /**
     * @param callable(Order): bool $shouldApply runs after the lock, on fresh data;
     *                                           returns false to skip silently, throws to refuse
     *
     * @return bool whether the transition was applied
     */
    private function transition(Order $order, string $transition, callable $shouldApply): bool
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            // refresh() with a lock: re-reads the row AND locks it until commit.
            // (find() with a lock would not reload an already managed entity.)
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);

            $applied = $shouldApply($order);
            if ($applied) {
                $this->orderWorkflow->apply($order, $transition);
                $this->entityManager->flush();
            }

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return $applied;
    }
}
```

La méthode privée `transition()` est le cœur. Son déroulé :

```text
  BEGIN
  SELECT … FROM orders WHERE id = ? FOR UPDATE   ← refresh(PESSIMISTIC_WRITE)
       (attend ici si un autre acteur tient la ligne)
  $shouldApply($order)  ← décision prise sur des données FRAÎCHES et VERROUILLÉES
  apply($order, 'cancel')  → listeners : release() des places, du code promo
  flush()  → UPDATE orders SET status = 'cancelled'
  COMMIT   ← verrou libéré
```

Le paramètre `$shouldApply` est une **fonction de rappel** (*callable*) qui encode la règle propre à chaque transition, **évaluée après le verrou** :

- pour `cancel` : si la transition n'est pas possible, on **lève** une 422 (le client doit savoir pourquoi) ;
- pour `expire` : si la commande n'est plus éligible (payée entre-temps, ou délai pas encore dépassé), on renvoie `false` : on **saute silencieusement**. Ce n'est pas une erreur, c'est la vie normale d'une tâche de fond.

### 7.3 Piège réel : `find()` avec verrou ne recharge pas

> [!ATTENTION]
> **Piège réel rencontré pendant la construction.** La première idée était : `$this->entityManager->find(Order::class, $id, LockMode::PESSIMISTIC_WRITE)`. Problème : dans `cancel()`, l'objet `$order` a déjà été chargé par API Platform (`read: true`) ; il est **déjà géré** par l'EntityManager. Doctrine, grâce à l'identity map, renvoie alors l'instance **en mémoire**, avec son statut lu **avant** l'attente du verrou. La décision se prenait donc sur une **photo périmée** : exactement le bug qu'on voulait éviter. La solution : `refresh($order, LockMode::PESSIMISTIC_WRITE)`, qui **force** un `SELECT … FOR UPDATE` et réécrit les champs de l'objet avec les valeurs fraîches.

Rejouons le scénario de la section 2.4 avec le vrai code :

```text
 temps  Worker : expire(id)                    Alice : POST /orders/{id}/cancel
 ─────  ─────────────────────────────────────  ─────────────────────────────────────
  t0    BEGIN                                   API Platform charge order (pending)
  t1    refresh(FOR UPDATE) → pending ✔         voter ORDER_CANCEL ✔
  t2    can('expire') && délai dépassé ✔        BEGIN
  t3    apply('expire') → release(2 places)     refresh(FOR UPDATE) ⏳ attend…
  t4    flush ; COMMIT                          ◄─ relit : status = expired
  t5                                            can('cancel') ? NON → 422
  t6                                            ROLLBACK
 ─────
 Places libérées : 1 fois. Alice reçoit « Impossible d'annuler une commande
 au statut « expired » ».
```

Et dans l'ordre inverse (Alice d'abord), le worker relit `cancelled`, `can('expire')` est faux, `expire()` renvoie `false` : rien n'est libéré une seconde fois. Le Module 6 réutilisera ce même mécanisme pour le paiement qui arrive « à la dernière seconde ».

### 7.4 Les listeners de transition

Rendre les places est la **conséquence** d'une transition, pas une étape à se rappeler dans chaque service. On l'accroche donc au workflow. `api/src/EventListener/ReleaseHeldSeatsListener.php` :

```php
/**
 * An order leaving the "holding seats" states gives its seats and its promo
 * code use back. Runs inside OrderLifecycle's transaction: if the flush
 * fails, the release is rolled back too.
 */
final readonly class ReleaseHeldSeatsListener
{
    public function __construct(
        private TicketTypeRepository $ticketTypes,
        private PromoCodeRepository $promoCodes,
    ) {
    }

    /**
     * @param TransitionEvent<Order> $event
     */
    #[AsTransitionListener(workflow: 'order', transition: 'cancel')]
    #[AsTransitionListener(workflow: 'order', transition: 'expire')]
    #[AsTransitionListener(workflow: 'order', transition: 'refund')]
    public function __invoke(TransitionEvent $event): void
    {
        $order = $event->getSubject();

        foreach ($order->getItems() as $item) {
            $this->ticketTypes->release($item->getTicketType(), $item->getQuantity());
            foreach ($item->getTickets() as $ticket) {
                $ticket->cancel();
            }
        }

        if (null !== $order->getPromoCode()) {
            $this->promoCodes->release($order->getPromoCode());
        }
    }
}
```

Trois attributs sur la même méthode : un seul endroit pour la règle « on rend les places », quelle que soit la sortie. L'événement `TransitionEvent` est déclenché **pendant** `apply()`, donc **dans** la transaction de `OrderLifecycle` : si le `flush()` échoue, les `release()` sont annulés avec le reste. Les billets éventuels (cas `refund`, Module 6) sont invalidés.

Le symétrique, `api/src/EventListener/IssueTicketsListener.php` :

```php
/**
 * Paid order → one Ticket (unique QR code) per seat. Whatever the payment
 * path (free order, Stripe webhook, fake provider), tickets come from here.
 */
final class IssueTicketsListener
{
    /**
     * @param TransitionEvent<Order> $event
     */
    #[AsTransitionListener(workflow: 'order', transition: 'pay')]
    public function __invoke(TransitionEvent $event): void
    {
        foreach ($event->getSubject()->getItems() as $item) {
            $item->issueTickets();
        }
    }
}
```

Commande gratuite, webhook Stripe, paiement de démo : trois chemins, un seul endroit qui émet les billets.

### 7.5 Annuler par l'API, et qui peut voir quoi

`api/src/State/Order/CancelOrderProcessor.php` est un simple adaptateur :

```php
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Order
    {
        return $this->lifecycle->cancel($data);
    }
```

La sécurité vient de `api/src/Security/Voter/OrderVoter.php` :

```php
/**
 *  - ORDER_VIEW   the customer, the event's organizer (customer service), an admin
 *  - ORDER_CANCEL the customer only (an organizer refunds, never cancels for someone).
 *
 * Whether the order can still be cancelled (status) is the workflow's
 * business, not the voter's: a refused transition is a 422, not a 403.
 *
 * @extends Voter<string, Order>
 */
final class OrderVoter extends Voter
{
    // ...
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $isCustomer = $subject->getCustomer() === $user;

        return match ($attribute) {
            self::VIEW => $isCustomer
                || $subject->getEvent()->getOrganizer() === $user
                || $this->accessDecisionManager->decide($token, ['ROLE_ADMIN']),
            self::CANCEL => $isCustomer,
            default => false,
        };
    }
}
```

Lis bien le docblock : la frontière entre voter et workflow est tracée explicitement. Le voter répond « **qui** » (403), le workflow répond « **quand** » (422). Un client qui annule sa propre commande déjà payée reçoit 422 « impossible au statut paid », pas 403 : il a le droit d'annuler **ses** commandes, mais pas dans cet état.

> [!NOTE]
> Ici, le voter compare des objets avec `===`, alors qu'au Module 4 on comparait des identifiants. Ça fonctionne parce que, dans une même requête, l'utilisateur du jeton et le client chargé par Doctrine sont la **même instance** (identity map). Comparer les UUID reste l'option la plus robuste ; tu peux l'appliquer ici en exercice de style.

Et `api/src/Doctrine/Extension/OrderOwnerExtension.php` filtre `/me/orders` :

```php
    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (Order::class !== $resourceClass || self::MY_ORDERS !== $operation?->getName()) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $customer = $queryNameGenerator->generateParameterName('customer');

        $queryBuilder
            ->andWhere(\sprintf('%s.customer = :%s', $alias, $customer))
            ->setParameter($customer, $this->security->getUser());
    }
```

Même motif qu'au Module 4. L'index `idx_order_customer_created (customer_id, created_at)` de la migration sert exactement cette requête : filtre sur le client, tri par date.

## 8. L'expiration automatique : Scheduler + Messenger

### 8.1 Le besoin

Une commande non payée garde ses places 15 minutes. Ensuite, quelqu'un doit les rendre. Pas le client (il est parti), pas une requête HTTP (il n'y en a pas). Il faut une **tâche de fond récurrente**.

Option ancienne : un *cron* système qui lance `bin/console app:expire-orders` chaque minute. Inconvénients : une configuration hors de l'application, invisible dans le dépôt, à refaire sur chaque serveur. Option moderne : le composant **Scheduler** de Symfony, qui génère des messages Messenger selon un calendrier ; le **worker** Messenger les consomme comme n'importe quel message.

### 8.2 Le planning

`api/src/Schedule.php` :

```php
/**
 * Recurring jobs, run by the worker: messenger:consume scheduler_default.
 * Inspect with: bin/console debug:scheduler.
 */
#[AsSchedule]
final readonly class Schedule implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            ->stateful($this->cache) // a restarted worker catches up on missed runs...
            ->processOnlyLastMissedRun(true) // ...but runs each job once, not once per missed minute
            ->add(
                // Seats held by unpaid orders go back on sale.
                RecurringMessage::every('1 minute', new ExpirePendingOrders()),
                // Purge expired / revoked refresh tokens.
                RecurringMessage::cron('30 3 * * *', new RunCommandMessage('gesdinet:jwt:clear')),
            );
    }
}
```

- **`#[AsSchedule]`** : sans nom, c'est le planning `default`. Il est exposé comme un transport Messenger nommé `scheduler_default`.
- **`every('1 minute', …)`** : toutes les minutes, un message `ExpirePendingOrders` est produit. Au pire, une place reste bloquée 15 min + 1 min.
- **`cron('30 3 * * *', new RunCommandMessage(...))`** : à 3 h 30, on lance une commande console existante (nettoyage des refresh tokens du Module 3), sans écrire de handler.
- **`stateful($this->cache)`** : le planning mémorise sa dernière exécution dans le cache. Si le worker redémarre après 10 minutes d'arrêt, il sait qu'il a manqué des exécutions…
- **`processOnlyLastMissedRun(true)`** : …mais il ne rejoue **qu'une** exécution, pas dix. Une seule passe d'expiration rattrape tout le retard.

Le message, `api/src/Message/ExpirePendingOrders.php`, est une classe **vide** :

```php
/**
 * Sent every minute by the scheduler (App\Schedule): releases the seats of
 * pending orders whose hold time is over.
 */
final readonly class ExpirePendingOrders
{
}
```

Il ne transporte aucune donnée : son **type** suffit à dire « fais la passe d'expiration ». Le handler cherchera lui-même les commandes concernées, au moment où il s'exécute.

### 8.3 Le handler

`api/src/MessageHandler/ExpirePendingOrdersHandler.php` :

```php
/**
 * Each order is expired in its own short transaction (see OrderLifecycle):
 * one failing order does not block the others, and row locks are held for
 * milliseconds only.
 */
#[AsMessageHandler]
final readonly class ExpirePendingOrdersHandler
{
    private const int BATCH_SIZE = 200;

    public function __construct(
        private OrderRepository $orders,
        private OrderLifecycle $lifecycle,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** @return int number of orders expired */
    public function __invoke(ExpirePendingOrders $message): int
    {
        $expired = 0;
        foreach ($this->orders->findExpiredPendingIds($this->clock->now(), self::BATCH_SIZE) as $orderId) {
            try {
                if ($this->lifecycle->expire($orderId)) {
                    ++$expired;
                }
            } catch (\Throwable $e) {
                $this->logger->error('Order {id} could not be expired: {error}', ['id' => $orderId, 'error' => $e->getMessage(), 'exception' => $e]);
            }
        }

        // Long-running worker: do not let the identity map grow forever.
        $this->entityManager->clear();

        if ($expired > 0) {
            $this->logger->info('{count} pending order(s) expired, seats released.', ['count' => $expired]);
        }

        return $expired;
    }
}
```

Chaque détail est une décision :

- **Une transaction par commande**, pas une grosse transaction pour les 200. Si on verrouillait 200 commandes d'un coup pendant une seconde, chaque client qui tente d'annuler ou de payer l'une d'elles attendrait. Et une seule commande en erreur ferait tout annuler.
- **`try/catch` par commande avec log** : une commande corrompue n'empêche pas les 199 autres d'expirer. Le log `error` alerte l'équipe. (On ne relance pas l'exception : sinon Messenger réessaierait toute la passe.)
- **`BATCH_SIZE = 200`** : on ne charge jamais un nombre illimité de lignes. S'il y a 5 000 commandes à expirer (après une panne), la passe suivante, une minute plus tard, continue.
- **`entityManager->clear()`** : le worker est un processus **long** (une heure, `--time-limit=3600`). Chaque commande chargée reste dans l'identity map ; sans `clear()`, la mémoire grossit à chaque passe jusqu'à `--memory-limit`.
- **Le retour `int`** : Messenger l'ignore, mais il rend le handler **testable** directement : `self::assertSame(1, $this->expireJob())`.

La requête, dans `api/src/Repository/OrderRepository.php`, ne ramène que des **identifiants** :

```php
    /**
     * Ids of pending orders whose hold time is over, oldest first. Ids only:
     * each order is then locked and re-read in its own transaction.
     *
     * @return list<Uuid>
     */
    public function findExpiredPendingIds(\DateTimeImmutable $now, int $limit = 200): array
    {
        /** @var list<array{id: Uuid}> $rows */
        $rows = $this->createQueryBuilder('o')
            ->select('o.id')
            ->where('o.status = :status')
            ->andWhere('o.expiresAt <= :now')
            ->setParameter('status', OrderStatus::Pending)
            ->setParameter('now', $now)
            ->orderBy('o.expiresAt', \SortDirection::Ascending) // native in PHP 8.6, polyfilled until then
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_column($rows, 'id');
    }
```

Pourquoi des identifiants et pas des entités ? Parce que la liste est une **photo** prise au début de la passe. Entre la photo et le traitement de la 150e commande, celle-ci a peut-être été payée. Charger l'entité maintenant ne servirait à rien : `OrderLifecycle::expire()` la relira de toute façon **sous verrou**. L'index `idx_order_status_expires (status, expires_at)` du Module 2 rend cette requête instantanée même avec des millions de commandes.

> [!NOTE]
> `\SortDirection::Ascending` est une énumération native de PHP 8.6 ; le commentaire indique qu'elle est fournie par un *polyfill* (une bibliothèque qui ajoute une fonctionnalité d'une version future) en attendant. Si ton environnement ne la connaît pas, `'ASC'` fonctionne exactement pareil.

### 8.4 Lancer le worker

Le service `worker` est déclaré dans `api/compose.yaml`, derrière un **profil** (il ne démarre pas par défaut) :

```yaml
  worker:
    image: fety-api-dev
    restart: unless-stopped
    command: ["php", "bin/console", "messenger:consume", "async", "scheduler_default", "--time-limit=3600", "--memory-limit=128M", "-vv"]
```

Il consomme **deux** transports : `async` (e-mails, plus tard) et `scheduler_default` (le planning). `--time-limit=3600` : le worker s'arrête proprement au bout d'une heure, Docker le relance (`restart: unless-stopped`) ; ça libère la mémoire et prend en compte un nouveau code déployé.

```bash
docker compose --profile worker up -d
docker compose logs -f worker
```

Résultat attendu (extrait, toutes les minutes) :

```text
worker-1  | [OK] Consuming messages from transports "async, scheduler_default".
worker-1  | INFO  [messenger] Received message App\Message\ExpirePendingOrders
worker-1  | INFO  [messenger] Message App\Message\ExpirePendingOrders handled by App\MessageHandler\ExpirePendingOrdersHandler::__invoke
```

Pour voir le planning : `docker compose exec php bin/console debug:scheduler`.

> [!ASTUCE]
> Pour tester sans attendre 15 minutes, lance l'API avec `ORDER_HOLD_MINUTES=1` dans un fichier `api/.env.local` (non versionné), redémarre les conteneurs (`docker compose restart php worker` : en mode worker, FrankenPHP garde l'ancienne configuration en mémoire), passe une commande, attends deux minutes : `sold` redescend tout seul. N'oublie pas de supprimer la ligne ensuite.

## 9. Prouver l'absence de survente : `app:checkout:rush`

### 9.1 Pourquoi les tests PHPUnit ne suffisent pas

Les tests API exécutent les requêtes **l'une après l'autre**, dans un seul processus. Ils prouvent la logique (« quand il ne reste rien, on refuse ») mais **jamais** la concurrence : deux requêtes ne s'y chevauchent pas. Pour prouver que l'UPDATE atomique et le verrou tiennent, il faut de **vraies requêtes simultanées**, traitées par de vrais fils PHP parallèles, chacun avec sa connexion. C'est le rôle de `api/src/Command/CheckoutRushCommand.php`.

### 9.2 Le code

```php
/**
 * Proves the "no overselling" guarantee under REAL concurrency: N buyers fire
 * POST /api/orders at the same instant (parallel HTTP requests, handled by
 * parallel PHP threads, each with its own database connection) for a ticket
 * type that has fewer seats than buyers.
 *
 *   docker compose exec php bin/console app:checkout:rush --buyers=20 --seats=5
 *   docker compose exec php bin/console app:checkout:rush --clicks=2   # + double clicks
 *
 * Expected: exactly --seats orders created, the others refused, sold == quota.
 * Data is created in the dev database, then deleted.
 */
#[When(env: 'dev')]
#[AsCommand(name: 'app:checkout:rush', description: 'Simulates a ticket rush: concurrent buyers, few seats, checks nothing is oversold.')]
final readonly class CheckoutRushCommand
{
    public function __construct(
        private JWTTokenManagerInterface $jwtManager,
        private Connection $connection,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Concurrent buyers')] int $buyers = 20,
        #[Option(description: 'Seats on sale')] int $seats = 5,
        #[Option(description: 'Simultaneous requests per buyer (2 = double click)')] int $clicks = 1,
        #[Option(description: 'API base URL, seen from this container')] string $url = 'http://localhost',
    ): int {
        $io->title(\sprintf('Rush : %d acheteurs × %d clic(s) pour %d place(s)', $buyers, $clicks, $seats));

        $ticketType = TicketTypeFactory::createOne([
            'event' => EventFactory::new()->published()->startingIn(30)->with(['title' => 'Rush test '.date('H:i:s')]),
            'name' => 'Rush',
            'quota' => $seats,
            'maxPerOrder' => 1,
        ]);
        $event = $ticketType->getEvent();
        \assert(null !== $event);
        /** @var list<User> $users */
        $users = UserFactory::createMany($buyers);

        $body = ['items' => [['ticketType' => '/api/ticket_types/'.$ticketType->getId(), 'quantity' => 1]]];
        $tokens = array_map($this->jwtManager->create(...), $users);

        try {
            // All requests are started before any response is read: curl multi
            // sends them in parallel.
            $httpClient = HttpClient::create(); // dev-only dependency, not a service
            $start = microtime(true);
            $responses = [];
            foreach ($tokens as $token) {
                for ($i = 0; $i < $clicks; ++$i) {
                    $responses[] = $httpClient->request('POST', $url.'/api/orders', [
                        'auth_bearer' => $token,
                        'json' => $body,
                        'headers' => ['Accept' => 'application/json'],
                    ]);
                }
            }

            $statuses = [];
            foreach ($responses as $response) {
                $status = $response->getStatusCode();
                $statuses[$status] = ($statuses[$status] ?? 0) + 1;
            }
            // ... affichage du tableau, puis vérification :

            $expected = min($seats, $buyers);
            if ($sold !== $orders || $orders !== $expected || ($statuses[201] ?? 0) !== $expected) {
                $io->error(\sprintf('Incohérence : %d commandes attendues.', $expected));

                return Command::FAILURE;
            }

            $io->success('Aucune survente : chaque place vendue correspond à exactement une commande.');

            return Command::SUCCESS;
        } finally {
            $this->cleanUp($event->getId()->toRfc4122(), $event->getVenue()?->getId()->toRfc4122(), $event->getOrganizer()?->getId()->toRfc4122(), $users);
        }
    }
```

Les techniques à remarquer :

- **`#[When(env: 'dev')]`** : la commande n'existe qu'en développement. Elle crée et supprime des données, utilise les factories de test : elle n'a rien à faire en production.
- **Commande « invocable »** (Symfony 7.3+) : plus besoin d'étendre `Command` ni d'écrire `configure()`. Les options sont des paramètres de `__invoke()` décorés par `#[Option]`, avec leur type et leur valeur par défaut. `--buyers=50` arrive directement comme `int $buyers`.
- **Des JWT forgés** avec `JWTTokenManagerInterface::create()` : pas besoin de 20 appels de connexion. Chaque acheteur est un **utilisateur différent** (sinon le verrou par client les sérialiserait et on ne testerait plus la concurrence sur le stock).
- **Le parallélisme vient de HttpClient** : `request()` ne fait que **démarrer** la requête. Toutes sont lancées dans la boucle, et c'est seulement en lisant `getStatusCode()` qu'on attend les réponses. Sous le capot, *curl multi* envoie les 20 requêtes en même temps ; FrankenPHP les répartit sur ses fils PHP.
- **La vérification croisée** : on relit `sold` et le nombre de commandes **directement en SQL**, et on exige `sold == commandes == min(places, acheteurs) == nombre de 201`. Trois mesures indépendantes qui doivent coïncider.
- **`finally` → `cleanUp()`** : les données de test sont supprimées même si la vérification échoue, dans une transaction DBAL (`$this->connection->transactional(...)`).

### 9.3 Le lancer

```bash
docker compose exec php bin/console app:checkout:rush --buyers=20 --seats=5
```

Résultat attendu (les durées varient) :

```text
Rush : 20 acheteurs × 1 clic(s) pour 5 place(s)
===============================================

 ------ ---------- -------------------------------
  HTTP   Réponses   Signification
 ------ ---------- -------------------------------
  201    5          commande créée, place bloquée
  422    15         refusée : plus assez de places
 ------ ---------- -------------------------------

 Durée                    0.84 s pour 20 requêtes
 Commandes en base        5
 Places vendues / quota   5 / 5

 [OK] Aucune survente : chaque place vendue correspond à exactement une commande.
```

Puis avec des doubles clics :

```bash
docker compose exec php bin/console app:checkout:rush --buyers=20 --seats=5 --clicks=2
```

Tu verras apparaître des **409** (« refusée : requête en double du même client (lock) ») : la seconde requête d'un même acheteur trouve le verrou pris. Le nombre de 201 reste 5. Selon le timing, une seconde requête qui arrive juste **après** la fin de la première peut aussi recevoir 409 via `hasPendingOrder()`, ou 422 si les places sont épuisées : dans tous les cas, jamais deux commandes pour le même acheteur.

> [!EXEMPLE]
> **Expérience à faire une fois dans ta vie.** Dans ton dépôt `fety-tuto` (sur une branche jetable !), remplace temporairement le corps de `reserve()` par la version naïve :
>
> ```php
> if ($ticketType->getSold() + $quantity > $ticketType->getQuota()) {
>     return false;
> }
> $this->getEntityManager()->getConnection()->executeStatement(
>     'UPDATE ticket_types SET sold = ? WHERE id = ?',
>     [$ticketType->getSold() + $quantity, $ticketType->getId()->toRfc4122()],
> );
> return true;
> ```
>
> Relance `app:checkout:rush --buyers=50 --seats=5`. Avec plusieurs fils PHP, tu obtiendras typiquement **plus de 5 réponses 201** pour `sold = 5`, et la commande affichera « Incohérence ». Tu viens de **voir** la mise à jour perdue de la section 2.2. Annule ensuite la modification (`git restore`).

> [!ATTENTION]
> Si toutes les requêtes répondent **401**, vérifie que les clés JWT existent dans le conteneur (Module 3). Si tu obtiens des erreurs de connexion, l'option `--url` doit être l'adresse de l'API **vue depuis le conteneur `php`** : `http://localhost` (le serveur tourne dans ce même conteneur), pas `http://localhost:8000` de ton Windows. Et si FrankenPHP n'a qu'un seul fil PHP, les requêtes seront traitées une par une : le test passera, mais ne prouvera rien. Le Module 11 revient sur le réglage du nombre de workers.

## 10. Tester ce qu'on a construit

### 10.1 Une classe de base pour le tunnel de commande

`api/tests/Api/Checkout/CheckoutTestCase.php` ajoute des raccourcis à `ApiTestCase` :

```php
    /**
     * A ticket type on sale: published event in 10 days.
     *
     * @param array<string, mixed> $attributes
     */
    protected static function onSale(array $attributes = []): TicketType
    {
        return TicketTypeFactory::createOne($attributes + [
            'event' => EventFactory::new()->published()->startingIn(10),
            'priceCents' => 2500,
            'quota' => 10,
        ]);
    }

    // ... cart(), dbValue(), eventOf(), organizerOf()

    /** Read straight from the database: the kernel (and its entity manager) reboots between requests. */
    protected static function sold(TicketType $ticketType): int
    {
        return (int) static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT sold FROM ticket_types WHERE id = ?', [$ticketType->getId()->toRfc4122()]);
    }
```

`sold()` lit **en SQL** : l'objet `$ticketType` du test a été créé avant la requête HTTP, il ne sait rien des UPDATE faits pendant la requête. Le docblock l'explique ; c'est encore la notion de « photo périmée ».

`$attributes + [...]` : l'opérateur `+` sur des tableaux garde les clés de **gauche** ; les valeurs par défaut ne s'appliquent que si le test ne les a pas fournies.

### 10.2 Ce que prouvent les tests

`api/tests/Api/Checkout/PlaceOrderTest.php` (13 tests) :

| Test | Règle |
|---|---|
| `testCustomerPlacesAnOrderAndSeatsAreHeld` | totaux, référence, 15 min, `sold` incrémenté, `customer` non exposé |
| `testPricesComeFromTheServerNotFromTheClient` | `totalCents: 1` envoyé → ignoré, 5000 facturé |
| `testPromoCodeIsAppliedAndItsUseCounted` | arrondi inférieur de la remise, `maxUses` |
| `testUnknownPromoCodeIsRejectedAndNothingIsReserved` | 422 sur `promoCode`, `sold = 0` |
| `testCannotBuyMoreThanTheRemainingSeats` | message « Il ne reste que 3 place(s) » |
| `testTheWholeCartIsRolledBackWhenOneLineFails` | atomicité de la transaction |
| `testMaxPerOrderCannotBeBypassedBySplittingLines` | fusion des lignes |
| `testOnlyTicketsOnSaleCanBeBought` | brouillon, ventes pas ouvertes, passé |
| `testAnOrderConcernsASingleEvent` | `items[1].ticketType` |
| `testInvalidCartsAreRejectedByValidation` | panier vide, quantité 0 (422), IRI inconnue (400) |
| `testOnePendingOrderPerEventAndCustomer` | 409 |
| `testFreeOrderIsConfirmedAtOnceWithItsTickets` | `paid` + 2 billets |
| `testAnonymousVisitorsMustLogIn` | 401 |

Regarde le test de la remise, il raconte un vrai choix métier :

```php
        $ticketType = self::onSale(['priceCents' => 3333]);
        $promo = PromoCodeFactory::createOne(['event' => $ticketType->getEvent(), 'code' => 'NOEL20', 'percentOff' => 20, 'maxUses' => 1]);

        $order = static::clientAs(UserFactory::createOne())
            ->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 3]], ' noel20 ')])
            ->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame(9999, $order['subtotalCents']);
        self::assertSame(1999, $order['discountCents'], 'rounded down');
        self::assertSame(8000, $order['totalCents']);
```

20 % de 99,99 € = 19,998 €. On arrondit **vers le bas** (19,99 €) : « never give more than promised ». Et les montants sont des **entiers en centimes** : jamais de `float` pour de l'argent (0,1 + 0,2 ≠ 0,3 en virgule flottante).

`api/tests/Api/Checkout/OrderAccessAndCancelTest.php` (4 tests) vérifie l'annulation (places et code promo rendus, **seconde annulation → 422 sans double libération**), les droits (`ORDER_CANCEL` : client seulement ; `ORDER_VIEW` : client, organisateur de l'événement, admin) et `/me/orders` trié du plus récent au plus ancien.

### 10.3 Les tests d'intégration avec le temps figé

`api/tests/Integration/Checkout/OrderExpiryTest.php` appelle directement `OrderPlacer` et le handler, sans HTTP. Il utilise `ClockSensitiveTrait` pour **figer et avancer le temps** :

```php
    public function testUnpaidOrdersExpireAfterTheHoldTimeAndReleaseTheirSeats(): void
    {
        $clock = self::mockTime('2026-12-01 10:00:00');
        $ticketType = $this->ticketTypeOnSale(quota: 5);
        $late = $this->place(UserFactory::createOne(), $ticketType, 2);
        $clock->sleep(10 * 60);
        $recent = $this->place(UserFactory::createOne(), $ticketType, 1);
        self::assertSame(3, $ticketType->getSold());

        $clock->sleep(6 * 60); // 16 min after the first order, 6 after the second

        self::assertSame(1, $this->expireJob());
        $this->em()->clear();

        self::assertSame(OrderStatus::Expired, $this->reload($late)->getStatus());
        self::assertSame(OrderStatus::Pending, $this->reload($recent)->getStatus());
        self::assertSame(1, $this->em()->find(TicketType::class, $ticketType->getId())?->getSold());

        self::assertSame(0, $this->expireJob(), 'running again changes nothing');
    }
```

`mockTime()` remplace l'horloge **globale** et le service `ClockInterface` par une horloge simulée ; `$clock->sleep(600)` avance de 10 minutes **instantanément**. Sans l'horloge injectable du Module 4, ce test devrait réellement attendre 16 minutes. La dernière assertion vérifie l'**idempotence** de la tâche : la relancer ne change rien. Une opération est **idempotente** si l'exécuter deux fois a le même effet que l'exécuter une fois : propriété essentielle pour une tâche planifiée, qu'un redémarrage peut rejouer.

> [!ATTENTION]
> **Piège réel.** Remarque `$this->em()->clear()` puis `reload()`. Une première version utilisait `detach($late)` pour forcer la relecture. Mais `detach()` ne détache que l'objet donné : ses `OrderItem` et le `TicketType` restaient gérés, avec leurs anciennes valeurs, et les assertions lisaient des données périmées. `clear()` vide **toute** l'identity map : la lecture suivante va vraiment en base.

Le test `testAPaidOrderIsNeverExpired` simule le paiement qui arrive pendant que la commande est encore « à expirer » : après 20 minutes, la passe d'expiration renvoie 0 et `sold` reste 2. C'est la garantie dont le Module 6 aura besoin.

### 10.4 Lancer la suite

```bash
docker compose exec php sh -c "APP_ENV=test php bin/console doctrine:database:create --if-not-exists -q && APP_ENV=test php bin/console doctrine:migrations:migrate -n -q && php bin/phpunit"
```

Résultat attendu :

```text
OK (81 tests, ... assertions)
```

61 tests à la fin du Module 4, + 20 dans ce module (13 + 4 + 3). Erreurs fréquentes :

- `The EntityManager is closed.` → tu as utilisé `wrapInTransaction()` (section 5.4).
- `SQLSTATE[23514]: Check violation … sold` → un `release()` ou un `reserve()` contourne la condition `WHERE` ; relis les requêtes DQL.
- `Expected 422, got 201` au second `cancel` → tu décides sur une photo périmée : `refresh(..., PESSIMISTIC_WRITE)` manque (section 7.3).
- `could not translate host name "database"` dans les tests → `LOCK_DSN` pointe vers le mauvais hôte pour l'environnement de test ; vérifie `.env.test`.
- `Call to undefined method … cron` / exception sur `RecurringMessage::cron` → `dragonmantank/cron-expression` n'est pas installé.

Puis :

```bash
docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G
git add -A
git commit -m "feat api: checkout with seat hold, expiry scheduler and anti-oversell guarantees"
```

## Ce qu'un recruteur peut te demander

**1. Comment empêches-tu la survente quand 1 000 personnes achètent la dernière place en même temps ?**
Pas de « lire puis écrire » en PHP. Un seul `UPDATE ticket_types SET sold = sold + n WHERE id = ? AND sold + n <= quota` ; le nombre de lignes affectées (0 ou 1) dit si la réservation a réussi. PostgreSQL sérialise les mises à jour d'une même ligne et réévalue le `WHERE` après attente. Le tout dans une transaction pour un panier multi-lignes, avec une contrainte CHECK en filet.

**2. Différence entre verrou pessimiste et optimiste ?**
Pessimiste : on verrouille la ligne à la lecture (`SELECT … FOR UPDATE`), les autres attendent ; adapté aux conflits fréquents et aux sections courtes. Optimiste : colonne de version, l'écriture échoue si la ligne a changé ; adapté aux conflits rares. Fety utilise le pessimiste pour les transitions de commande.

**3. Pourquoi un verrou applicatif en plus des verrous SQL ?**
Pour protéger une règle qui ne porte pas sur une ligne existante : « une seule création de commande à la fois par client » (double clic). Le verrou est nommé `checkout.<id client>` et stocké en verrou consultatif PostgreSQL, donc partagé par tous les serveurs.

**4. 409 ou 422 ?**
422 : la demande elle-même viole une règle (plus de places, code invalide) ; il faut la changer. 409 : la demande entre en conflit avec l'état actuel ou une opération concurrente (commande déjà en cours) ; il faut résoudre le conflit.

**5. Comment libères-tu les places des paniers abandonnés ?**
Un `RecurringMessage` Scheduler chaque minute, consommé par le worker Messenger. Le handler récupère les identifiants des commandes expirées, puis expire chacune dans sa propre transaction courte, sous verrou, en revérifiant le statut ; la libération est un listener de transition du workflow, donc exécutée une seule fois.

**6. Pourquoi ne pas utiliser `wrapInTransaction()` ?**
Parce qu'il ferme l'EntityManager quand une exception remonte, or nos exceptions métier (« complet ») sont normales ; en mode worker, un EntityManager fermé gêne la suite. Transaction DBAL manuelle avec `rollBack()` dans le `catch`.

**7. Comment prouves-tu que ça marche sous charge ?**
Les tests PHPUnit sont séquentiels. J'ai une commande `app:checkout:rush` qui envoie N requêtes HTTP réellement parallèles (curl multi) avec N utilisateurs pour M places, puis vérifie en SQL que `sold = commandes = M`. En remplaçant temporairement l'UPDATE atomique par un read-then-write, on voit la survente apparaître.

**8. Que se passe-t-il si un message Messenger échoue ?**
Trois nouvelles tentatives avec attente exponentielle (1 s, 3 s, 9 s), puis le message va dans le transport `failed` ; on l'inspecte (`messenger:failed:show`) et on le rejoue (`messenger:failed:retry`) après correction.

## Résumé du module

- La concurrence casse le motif **lire → vérifier → écrire** : deux requêtes lisent la même valeur et la seconde écrase la première (**mise à jour perdue**).
- **UPDATE atomique conditionnel** (`WHERE sold + n <= quota`) : la vérification et l'écriture en une instruction ; le nombre de lignes affectées est la réponse. Après une requête DQL de mise à jour, `refresh()` l'entité.
- **Transaction DBAL manuelle** autour du panier : tout ou rien ; pas de `wrapInTransaction()` (ferme l'EntityManager).
- **Verrou pessimiste** `refresh($order, LockMode::PESSIMISTIC_WRITE)` pour décider sur des données fraîches ; `find()` avec verrou ne recharge pas une entité déjà gérée.
- **Verrou applicatif** `LockFactory` (verrou consultatif PostgreSQL), non bloquant, par client, libéré dans un `finally`.
- **422** pour une demande invalide, **409** pour un conflit avec l'état ou une opération concurrente.
- Le **workflow** `order` garantit une sortie unique de `pending` ; les **listeners de transition** rendent les places / émettent les billets en un seul endroit.
- **Scheduler** + **Messenger** : expiration chaque minute, une transaction par commande, lots de 200, `clear()` dans le worker ; transport `async` avec retries et transport `failed`.
- Le client n'envoie qu'un **panier** ; prix, totaux, devise, expiration sont calculés côté serveur, en centimes entiers.
- `app:checkout:rush` prouve l'absence de survente sous vraie concurrence ; 20 nouveaux tests, 75 au total.

## Mémo des commandes

| Besoin | Commande (depuis `api/`) |
|---|---|
| Installer le support cron | `docker compose exec php composer require dragonmantank/cron-expression:^3.6` |
| Lancer le worker | `docker compose --profile worker up -d` |
| Suivre ses logs | `docker compose logs -f worker` |
| Consommer à la main | `docker compose exec php bin/console messenger:consume async scheduler_default -vv` |
| Voir le planning | `docker compose exec php bin/console debug:scheduler` |
| Voir les handlers | `docker compose exec php bin/console debug:messenger` |
| Messages en échec | `docker compose exec php bin/console messenger:failed:show` |
| Rejouer les échecs | `docker compose exec php bin/console messenger:failed:retry` |
| Simuler une ruée | `docker compose exec php bin/console app:checkout:rush --buyers=20 --seats=5` |
| Avec doubles clics | `docker compose exec php bin/console app:checkout:rush --clicks=2` |
| Lancer les tests checkout | `docker compose exec php php bin/phpunit tests/Api/Checkout tests/Integration/Checkout` |

## Exercices

Sur `D:\Projects\fety-tuto`, une branche par exercice (`git switch -c exo/5-1`…).

### Exercice 5.1 — Dessiner la course ⭐

**Objectif** : savoir expliquer une condition de course sans code.

**Consignes** : un code promo `AMIS` a `maxUses = 1`, `usedCount = 0`. Imagine que `consume()` soit écrit en read-then-write (`if ($promo->getUsedCount() < $promo->getMaxUses()) { $promo->setUsedCount(+1); flush(); }`). Dessine en ASCII le schéma temporel de deux clients qui l'utilisent en même temps, avec la valeur de `used_count` en base à chaque instant. Puis dessine le même scénario avec le vrai `consume()`.

**Vérification** : compare avec le corrigé ; ton schéma doit faire apparaître la mise à jour perdue.

### Exercice 5.2 — Le délai de blocage configurable dans un test ⭐

**Objectif** : vérifier que `ORDER_HOLD_MINUTES` est réellement utilisé.

**Consignes** :
1. Dans `api/.env.test`, ajoute `ORDER_HOLD_MINUTES=5`.
2. Adapte l'assertion de `testCustomerPlacesAnOrderAndSeatsAreHeld` (qui attend 15 min) … ou mieux : écris un test d'intégration qui place une commande avec l'horloge figée et vérifie `expiresAt = now + 5 min`.
3. Retire ensuite la ligne pour revenir à 15.

**Vérification** : le test passe avec 5 ; il échoue si tu remets 15 sans changer l'assertion.

### Exercice 5.3 — Un 409 propre pour le double clic ⭐⭐

**Objectif** : tester le verrou applicatif sans requêtes parallèles.

**Consignes** :
1. Dans un test API, récupère `LockFactory` depuis le conteneur et **acquiers** toi-même le verrou `checkout.<uuid du client>` avant d'envoyer `POST /api/orders` pour ce client.
2. Vérifie la réponse 409 et que `sold` n'a pas bougé.
3. Libère le verrou, renvoie la requête : 201.

**Indice** : le magasin PostgreSQL est partagé entre ton test et le noyau qui traite la requête… à condition qu'ils utilisent des **connexions** différentes. Réfléchis : est-ce le cas dans un test API Platform ? Si le test ne se comporte pas comme prévu, explique pourquoi dans ta réponse.

**Vérification** : un test vert, ou une explication argumentée (voir corrigé).

### Exercice 5.4 — Expirer depuis la console ⭐⭐

**Objectif** : écrire une commande `app:orders:expire` qui lance une passe d'expiration à la demande (utile en support).

**Consignes** :
1. Commande invocable (comme `CheckoutRushCommand`), qui **dispatch** un `ExpirePendingOrders` sur le bus… ou appelle directement le handler ? Choisis et justifie.
2. Affiche le nombre de commandes expirées.
3. Test d'intégration avec `CommandTester`.

**Vérification** : la commande affiche `[OK] 1 commande(s) expirée(s).` dans le scénario de test.

### Exercice 5.5 — Annuler deux fois en parallèle ⭐⭐

**Objectif** : prouver avec `app:checkout:rush` (adapté) que la double annulation ne libère pas deux fois.

**Consignes** :
1. Copie l'idée de `CheckoutRushCommand` dans une commande `app:cancel:rush` (env dev) : crée un billet de 5 places, un client, une commande de 2 places, puis envoie **10** `POST /api/orders/{id}/cancel` simultanés.
2. Vérifie : exactement un 200, neuf 422, `sold = 0` (pas négatif, pas -18).
3. Expérience : remplace temporairement `refresh($order, LockMode::PESSIMISTIC_WRITE)` par rien du tout. Que se passe-t-il ? (Rappel : `release()` a un garde `sold >= :quantity`.)

**Vérification** : comparaison avec le corrigé.

### Exercice 5.6 — Éviter les interblocages ⭐⭐

**Objectif** : réserver les lignes d'un panier dans un ordre déterministe.

**Consignes** :
1. Explique en 5 lignes, avec un schéma, comment deux paniers « A+B » et « B+A » peuvent s'interbloquer.
2. Modifie `OrderPlacer::place()` pour réserver les lignes **triées par identifiant de billet**, sans changer les `propertyPath` des erreurs (`items[$index]` doit toujours désigner la ligne du client).
3. Vérifie que tous les tests du checkout passent.

**Vérification** : `tests/Api/Checkout` vert, notamment `testCannotBuyMoreThanTheRemainingSeats` (le message pointe sur la bonne ligne).

### Exercice 5.7 — Un message en échec ⭐⭐

**Objectif** : voir le cycle retry → failed → retry de Messenger.

**Consignes** :
1. Crée un message `PingMessage` et un handler qui lève une exception si le fichier `var/ping-ko` existe.
2. Route `PingMessage` vers `async`, crée `var/ping-ko`, dispatche le message (commande console), lance le worker. Observe les tentatives dans les logs.
3. `messenger:failed:show`, supprime `var/ping-ko`, `messenger:failed:retry`.
4. Note les délais observés entre les tentatives et explique-les.

**Vérification** : le message apparaît dans `failed:show`, puis est traité au `retry`.

### Exercice 5.8 — Liste d'attente simplifiée ⭐⭐⭐

**Objectif** : mini-projet. Quand un billet est complet, le client peut s'inscrire en liste d'attente ; quand des places sont **rendues** (annulation ou expiration), le premier inscrit est notifié (pour l'instant, un simple log).

**Consignes** :
1. Entité `WaitlistEntry` (client, type de billet, date d'inscription, `notifiedAt` nullable), migration, contrainte d'unicité (client, billet).
2. `POST /api/waitlist_entries` (`ROLE_USER`), corps : `ticketType` (IRI). Refuser (422) si le billet n'est **pas** complet. Le client est imposé côté serveur.
3. Dans un listener de transition `cancel` et `expire` du workflow `order`, **après** la libération, dispatcher un message `SeatsReleased(ticketTypeId)` sur `async`.
4. Handler : prendre la plus ancienne entrée non notifiée de ce billet, la marquer `notifiedAt = now` dans une transaction **avec verrou** (deux messages simultanés ne doivent pas notifier deux fois la même personne), logger « Notifier X ».
5. Tests : inscription refusée si places dispo ; inscription OK si complet ; après annulation d'une commande, exécuter le worker et vérifier qu'une seule entrée est notifiée.

**Indice** : piège du transport in-memory vidé au reboot du noyau ; pour le verrou, `SELECT … FOR UPDATE SKIP LOCKED` est une piste élégante (cherche-la dans la documentation PostgreSQL).

**Vérification** : tests verts, PHPStan vert. Le Module 12 reprendra cette idée en version complète.

## Corrigés

### Corrigé 5.1

Read-then-write :

```text
 temps   Client 1                         Client 2                    used_count
 ─────   ───────────────────────────────  ──────────────────────────  ──────────
  t0     SELECT → used=0                                                 0
  t1                                      SELECT → used=0                0
  t2     0 < 1 ✔                                                         0
  t3                                      0 < 1 ✔                        0
  t4     UPDATE used = 1 ; COMMIT                                        1
  t5                                      UPDATE used = 1 ; COMMIT       1
 ─────   2 commandes avec remise, used_count = 1 : un usage « perdu ».
```

Avec `consume()` (`UPDATE … SET used = used + 1 WHERE … used < max`) :

```text
 temps   Client 1                         Client 2                    used_count
 ─────   ───────────────────────────────  ──────────────────────────  ──────────
  t0     UPDATE … WHERE used<1 → 1 ligne                                (1)
  t1                                      UPDATE … ⏳ attend
  t2     COMMIT                                                          1
  t3                                      réévalue 1<1 ? non → 0 ligne   1
  t4                                      ROLLBACK → 422 promoCode       1
```

### Corrigé 5.2

Test d'intégration (dans `tests/Integration/Checkout/`) :

```php
    public function testHoldTimeComesFromConfiguration(): void
    {
        self::mockTime('2026-12-01 10:00:00');
        $order = $this->place(UserFactory::createOne(), $this->ticketTypeOnSale(quota: 5), 1);

        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:05:00'), $order->getExpiresAt());
    }
```

(en réutilisant les méthodes privées de `OrderExpiryTest`, ou en l'ajoutant dans cette classe). `assertEquals` et non `assertSame` : on compare deux objets date par valeur. Avec `ORDER_HOLD_MINUTES=5` dans `.env.test`, le paramètre `app.order_hold_minutes` vaut 5 en environnement de test. N'oublie pas que `testCustomerPlacesAnOrderAndSeatsAreHeld` attend 15 minutes : il échouera tant que la ligne est présente. C'est le signe que la configuration est bien lue.

### Corrigé 5.3

```php
    public function testASecondCheckoutOfTheSameCustomerIsRefusedWhileTheFirstRuns(): void
    {
        $ticketType = self::onSale();
        $customer = UserFactory::createOne();
        $client = static::clientAs($customer);

        $lock = self::getContainer()->get(LockFactory::class)
            ->createLock('checkout.'.$customer->getId()->toRfc4122(), ttl: 30);
        self::assertTrue($lock->acquire());

        $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]])]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(0, self::sold($ticketType));

        $lock->release();
        $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]])]);
        self::assertResponseStatusCodeSame(201);
    }
```

Le point subtil de l'indice : un verrou consultatif PostgreSQL appartient à une **session** (connexion). Dans un test API Platform, le test et le noyau qui traite la requête peuvent partager **la même connexion DBAL** (c'est ce que fait DAMA pour encapsuler chaque test dans une transaction annulée). Or un verrou consultatif de session est **réentrant** pour la même session : la requête pourrait alors réussir à l'acquérir, et le test obtenir 201 au lieu de 409. Si c'est ce que tu observes, ce n'est pas un bug de `PlaceOrderProcessor` : c'est la limite de l'environnement de test, et c'est précisément pourquoi Fety prouve le verrou avec `app:checkout:rush` (vraies connexions séparées) plutôt qu'avec PHPUnit. Les deux réponses — test vert ou explication — sont acceptées.

### Corrigé 5.4

Choix : appeler le **handler directement**. Dispatcher sur le bus enverrait le message au transport configuré (synchrone ou non selon le routage) ; une commande de support veut un résultat **immédiat** et le nombre de commandes expirées, que le handler renvoie.

```php
#[AsCommand(name: 'app:orders:expire', description: 'Runs one expiry pass now (pending orders past their hold time).')]
final readonly class ExpireOrdersCommand
{
    public function __construct(
        private ExpirePendingOrdersHandler $handler,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $count = ($this->handler)(new ExpirePendingOrders());
        $io->success(\sprintf('%d commande(s) expirée(s).', $count));

        return Command::SUCCESS;
    }
}
```

Test :

```php
    public function testCommandExpiresOrders(): void
    {
        $clock = self::mockTime('2026-12-01 10:00:00');
        $this->place(UserFactory::createOne(), $this->ticketTypeOnSale(quota: 5), 1);
        $clock->sleep(20 * 60);

        $tester = new CommandTester((new Application(self::$kernel))->find('app:orders:expire'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('1 commande(s) expirée(s)', $tester->getDisplay());
    }
```

(`Application` est `Symfony\Bundle\FrameworkBundle\Console\Application`.) Pas de `#[When(env: 'dev')]` ici : cette commande est utile en production.

### Corrigé 5.5

Avec le vrai code : un seul 200 ; les neuf autres attendent le verrou de ligne, relisent `cancelled`, `can('cancel')` est faux → 422. `sold = 0`.

Sans le `refresh(... PESSIMISTIC_WRITE)` : plusieurs requêtes lisent `pending` (chargé par API Platform au début de chaque requête), toutes passent `can('cancel')`, toutes appellent `release(2)`. Le garde `WHERE sold >= :quantity` empêche `sold` de devenir négatif : le premier `release` passe de 2 à 0, les suivants ne modifient rien. **Mais** cela ne protège que ce cas isolé : si un **autre client** avait 2 places sur le même billet (`sold = 4`), le deuxième `release` lui volerait ses places (`sold` : 4 → 2 → 0), qui seraient revendues. Plusieurs 200 seraient aussi renvoyés, et le code promo libéré plusieurs fois. Le garde SQL est un filet, le verrou est la solution.

### Corrigé 5.6

Interblocage :

```text
 Panier 1 : A puis B                  Panier 2 : B puis A
 UPDATE A → verrou A ✔                UPDATE B → verrou B ✔
 UPDATE B → ⏳ attend panier 2         UPDATE A → ⏳ attend panier 1
            └──────── cycle : PostgreSQL annule l'un (40P01) ────────┘
```

Si tout le monde verrouille dans le même ordre (A avant B), le second attend dès la première ligne et aucun cycle n'est possible. Dans `place()`, on trie une **copie** des lignes en gardant les index d'origine :

```php
            $ordered = $lines;
            uasort($ordered, static fn (array $a, array $b): int => $a[0]->getId()->toRfc4122() <=> $b[0]->getId()->toRfc4122());

            foreach ($ordered as $index => [$ticketType, $quantity]) {
                if (!$this->ticketTypes->reserve($ticketType, $quantity)) {
                    throw CheckoutViolation::at("items[$index].quantity", /* ... même message ... */);
                }
            }
```

`uasort` (et non `usort`) **conserve les clés** : `$index` reste l'index de la ligne dans le panier du client, donc `items[1].quantity` désigne toujours la bonne ligne. La boucle qui ajoute les `OrderItem` continue d'utiliser `$lines` (ordre du client, pour l'affichage).

### Corrigé 5.7

Message et handler :

```php
final readonly class PingMessage
{
}

#[AsMessageHandler]
final readonly class PingMessageHandler
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    public function __invoke(PingMessage $message): void
    {
        if (is_file($this->projectDir.'/var/ping-ko')) {
            throw new \RuntimeException('Ping KO (var/ping-ko présent).');
        }
    }
}
```

Routage dans `messenger.yaml` : `App\Message\PingMessage: async`. Commandes :

```bash
docker compose exec php touch var/ping-ko
docker compose exec php bin/console app:ping        # ta commande qui dispatche PingMessage
docker compose exec php bin/console messenger:consume async -vv --limit=4
docker compose exec php bin/console messenger:failed:show
docker compose exec php rm var/ping-ko
docker compose exec php bin/console messenger:failed:retry --force
```

Délais observés : ~1 s, ~3 s, ~9 s entre les tentatives (`delay: 1000`, `multiplier: 3`), puis passage dans `failed`. Le `--force` de `failed:retry` évite la question interactive pour chaque message. `--limit=4` arrête le worker après 4 messages traités (1 essai + 3 retries).

### Corrigé 5.8

Éléments clés (le Module 12 donnera une version complète) :

**Entité** (extrait) :

```php
#[ORM\Entity]
#[ORM\Table(name: 'waitlist_entries')]
#[ORM\UniqueConstraint(name: 'uniq_waitlist_customer_ticket', columns: ['customer_id', 'ticket_type_id'])]
#[UniqueEntity(fields: ['customer', 'ticketType'], message: 'Vous êtes déjà sur la liste d\'attente.')]
#[ApiResource(operations: [
    new Post(security: "is_granted('ROLE_USER')", processor: JoinWaitlistProcessor::class),
], normalizationContext: ['groups' => ['waitlist:read']], denormalizationContext: ['groups' => ['waitlist:write']])]
class WaitlistEntry
{
    #[ORM\Id, ORM\Column(type: UuidType::NAME)]
    #[Groups(['waitlist:read'])]
    private Uuid $id;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
    private ?User $customer = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['waitlist:read', 'waitlist:write'])]
    private ?TicketType $ticketType = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $notifiedAt = null;
    // constructeur (Uuid::v7(), createdAt), getters, setCustomer(), markNotified()
}
```

**Processor** : impose le client (comme `AssignOwnerProcessor`), refuse si `!$entry->getTicketType()->isSoldOut()` avec `CheckoutViolation::at('ticketType', 'Des places sont encore disponibles.')`, puis délègue au `PersistProcessor`.

**Listener** :

```php
final readonly class NotifyWaitlistListener
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    /** @param TransitionEvent<Order> $event */
    #[AsTransitionListener(workflow: 'order', transition: 'cancel')]
    #[AsTransitionListener(workflow: 'order', transition: 'expire')]
    public function __invoke(TransitionEvent $event): void
    {
        foreach ($event->getSubject()->getItems() as $item) {
            $this->bus->dispatch(new SeatsReleased($item->getTicketType()->getId()));
        }
    }
}
```

Remarque : le message est envoyé **pendant** la transaction. Avec le transport Doctrine sur la même connexion, l'insertion du message est annulée si la transaction l'est : c'est cohérent. (Le Module 8 approfondit la question « agir après le COMMIT ».)

**Handler**, avec verrou et `SKIP LOCKED` (SQL natif, plus simple que le DQL ici) :

```php
    public function __invoke(SeatsReleased $message): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $id = $connection->fetchOne(
                'SELECT id FROM waitlist_entries
                  WHERE ticket_type_id = ? AND notified_at IS NULL
                  ORDER BY created_at, id
                  LIMIT 1
                  FOR UPDATE SKIP LOCKED',
                [$message->ticketTypeId->toRfc4122()],
            );
            if (false !== $id) {
                $connection->executeStatement('UPDATE waitlist_entries SET notified_at = ? WHERE id = ?', [$this->clock->now()->format('Y-m-d H:i:s'), $id]);
                $this->logger->info('Notifier l\'entrée de liste d\'attente {id}', ['id' => $id]);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }
```

`FOR UPDATE SKIP LOCKED` : si deux messages arrivent en même temps, le second **saute** la ligne verrouillée par le premier et prend la suivante, au lieu d'attendre puis de notifier la même personne. Pour la date, on utilise le format UTC attendu par la colonne (le type UTC du Module 4 ne s'applique pas au SQL natif : l'horloge renvoie déjà de l'UTC dans le conteneur, mais `->setTimezone(new \DateTimeZone('UTC'))` serait plus rigoureux).

**Test** clé (API) : remplir un billet de 1 place par une commande, inscrire un second client (201), annuler la commande, puis dans le **même noyau** exécuter le worker et vérifier en SQL `SELECT COUNT(*) FROM waitlist_entries WHERE notified_at IS NOT NULL` = 1 :

```php
        $client->request('POST', '/api/orders/'.$order['id'].'/cancel');
        self::assertResponseIsSuccessful();

        // in-memory transport: consume right after the request, before the kernel reboots.
        $transport = self::getContainer()->get('messenger.transport.async');
        $worker = new Worker(['async' => $transport], self::getContainer()->get('messenger.default_bus'));
        $worker->run(['sleep' => 0, 'queues' => []]); // ou un helper runWorker() maison, voir Module 9

        self::assertSame(1, (int) self::dbValue('SELECT COUNT(*) FROM waitlist_entries WHERE notified_at IS NOT NULL'));
```

En pratique, `Worker::run()` tourne en boucle : il faut l'arrêter (écouteur `StopWorkerOnMessageLimitListener` ou équivalent). Le Module 9 présente l'astuce `runWorker()` utilisée dans Fety ; ici, l'essentiel est d'avoir compris **pourquoi** il faut consommer juste après la requête.
