# Module 12 — Projet final : la liste d'attente

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - concevoir **seul** une fonctionnalité complète, du besoin métier jusqu'à l'écran, en réutilisant les briques déjà écrites dans Fety au lieu de les dupliquer ;
> - ajouter une entité, sa migration et ses règles d'accès (ressource API Platform, DTO d'entrée, processor, voter, extension Doctrine) dans le style exact du dépôt ;
> - te brancher sur un mécanisme existant (le workflow `order` et `ReleaseHeldSeatsListener`) sans casser ses garanties (transaction, libération des places une seule fois) ;
> - enchaîner des traitements asynchrones avec Messenger (un message en déclenche un autre) en gardant l'atomicité « en base ET dans la file » ;
> - écrire un e-mail Twig, compléter un read model de statistiques et son invalidation de cache ;
> - prouver que tout marche : tests API, tests d'intégration avec horloge simulée, non-régression des tests existants, PHPStan, CS-Fixer, CI verte ;
> - raconter cette fonctionnalité en entretien comme un vrai cas de conception.
>
> **Prérequis** : Modules 0 à 11 (surtout 2, 4, 5, 7, 8, 9 et 10). **Durée estimée** : 12 à 16 heures, sur plusieurs jours. **Commit de référence** : aucun — ce module n'existe pas dans le dépôt de référence, **c'est toi qui écris le commit**. Point de départ : l'état de Fety après le Module 11 (dernier commit : `cced2cd`, plus les fichiers de déploiement).

## 1. Pourquoi cette étape ?

Jusqu'ici, tu as reconstruit Fety en suivant le dépôt de référence : chaque module avait son commit, et tu pouvais comparer ton travail avec `git diff`. C'est confortable, mais ce n'est pas ce qu'on te demandera en entreprise. En entreprise, on te donnera un ticket du genre :

```text
FETY-142  Liste d'attente sur les billets épuisés
En tant que client, quand un type de billet est complet, je veux m'inscrire
sur une liste d'attente et être prévenu dès qu'une place se libère, avec un
peu de temps pour payer avant que la place soit remise en vente.
```

Et personne ne te dira dans quels fichiers écrire. C'est exactement l'exercice de ce module : un **projet final** guidé, où les étapes sont des exercices, et où le corrigé est écrit dans le style du dépôt (mêmes conventions, mêmes commentaires en anglais dans le code, mêmes messages en français pour l'utilisateur).

### 1.1 Le besoin métier

Un concert de Mahaleo Tanora à Antananarivo est **complet** : les 500 places « Fosse » sont vendues ou bloquées. Pourtant, dans les heures qui suivent, des places vont revenir :

- des commandes **en attente de paiement** vont **expirer** (le client a fermé l'onglet ; au bout de 15 minutes, le job d'expiration du Module 5 rend les places) ;
- des clients vont **annuler** leur commande non payée (`POST /api/orders/{id}/cancel`) ;
- l'organisateur va **rembourser** une commande payée (`POST /api/orders/{id}/refund`, Module 6).

Aujourd'hui, ces places retournent en vente « dans le vide » : le premier qui rafraîchit la page au bon moment les prend. Les clients motivés passent leur soirée à appuyer sur F5, les robots de revente gagnent, et l'organisateur ne sait même pas combien de personnes auraient voulu venir.

La **liste d'attente** (*waitlist* en anglais) règle ça :

1. Sur un type de billet épuisé, le client clique « M'avertir » et choisit combien de places il veut.
2. Quand des places se libèrent, **le premier inscrit** est servi en premier.
3. Il reçoit un **e-mail** : « Une place s'est libérée, elle vous est réservée jusqu'à 21 h 40, payez ici ».
4. S'il ne paie pas à temps, les places passent **au suivant**.
5. L'organisateur voit dans son tableau de bord **combien de places sont demandées** en liste d'attente — un indicateur précieux pour décider d'ouvrir un second quota ou une seconde date.

### 1.2 Ce qui se passe si on fait naïvement

Avant d'écrire du code, prends l'habitude de te demander : « quelle est la version naïve, et où casse-t-elle ? ». C'est la question préférée des recruteurs, et c'est tout l'esprit de ce livre.

**Naïf n° 1 : envoyer un e-mail à tous les inscrits quand une place se libère.** Résultat : 200 personnes reçoivent l'e-mail pour 2 places. 198 cliquent, trouvent « Épuisé », et sont furieuses. Pire : on retombe dans la course au clic, en plus injuste (celui qui lit ses e-mails le plus vite gagne). Il faut **réserver** les places pour une personne précise.

**Naïf n° 2 : un booléen `notified` sur l'inscription, et on laisse le client acheter normalement.** Entre le moment où l'e-mail part et le moment où le client clique, n'importe qui peut acheter la place via le catalogue. La « réservation » n'existe que dans l'e-mail. Il faut que les places soient **réellement retirées du stock** pour la personne servie.

**Naïf n° 3 : réserver dans le stock avec un `$ticketType->setSold($ticketType->getSold() + 2)`.** Tu as vu au Module 2 pourquoi c'est interdit : un *read-modify-write* en PHP survend dès que deux processus travaillent en même temps. Le stock ne bouge **que** par `TicketTypeRepository::reserve()` / `release()`, des `UPDATE` atomiques.

**Naïf n° 4 : traiter la liste d'attente directement dans `ReleaseHeldSeatsListener`.** Ce listener tourne **dans la transaction** de `OrderLifecycle` (verrou sur la commande, Module 5). Y créer des commandes, générer des e-mails, c'est allonger une transaction qui tient des verrous, et mélanger deux responsabilités. Si l'envoi de l'e-mail échoue, on annule… l'annulation du client ? Non. Le listener doit seulement **signaler** « des places sont revenues sur ce type de billet », et un traitement **asynchrone** s'occupe de la suite.

**Naïf n° 5 : signaler avec un `dispatch()` après le `commit()`.** Si le processus meurt entre le commit et le dispatch, les places sont libérées mais personne de la liste n'est prévenu : elles retournent dans le vide. Fety a déjà la bonne réponse (Module 6) : le transport Messenger est **Doctrine**, donc un message dispatché pendant la transaction est inséré dans `messenger_messages` **par la même connexion**, et il est validé ou annulé **avec** la transaction. C'est exactement ce que fait déjà `PaymentFollowUpListener` pour l'e-mail de confirmation.

**Naïf n° 6 : servir « le premier qui rentre » dans les places libres.** Si le premier inscrit veut 3 places et qu'il n'en reste que 2, faut-il donner les 2 places au deuxième inscrit, qui n'en veut qu'une ? C'est une **décision métier**, pas technique. Fety choisira l'ordre strict (« personne ne double ») ; on en discutera, car c'est une excellente question d'entretien.

### 1.3 L'idée centrale du corrigé

La meilleure solution est souvent celle qui **réutilise** le plus. Regarde ce que Fety sait déjà faire :

- bloquer des places pendant un délai, de façon atomique, dans une transaction : c'est une **commande en attente** (`OrderPlacer::place()`, Module 5) ;
- rendre les places à la fin du délai si personne ne paie : c'est le **job d'expiration** (`ExpirePendingOrders`, toutes les minutes) ;
- encaisser un paiement et émettre les billets : c'est tout le **Module 6** et le **Module 7**.

Donc « réserver des places pour un inscrit pendant 60 minutes » = **créer pour lui une commande en attente avec un délai de 60 minutes au lieu de 15**. Et quand cette commande expire, `ReleaseHeldSeatsListener` rend les places… ce qui redéclenche la liste d'attente, et le suivant est servi. La boucle se ferme toute seule, sans nouveau job planifié, sans nouvel état de stock.

> [!ANALOGIE]
> Imagine le guichet d'un taxi-brousse à la gare routière d'Antsirabe. Le bus est plein. Les voyageurs qui attendent laissent leur nom au guichetier, dans l'ordre. Quand un passager annule, le guichetier ne crie pas « une place ! » dans la foule : il prend le premier nom de sa liste, met son nom **sur le siège** et lui laisse une heure pour venir payer. S'il ne vient pas, le siège passe au nom suivant. Le siège n'est jamais « libre » entre les deux.

## 2. Le cahier des charges

Voici les règles, telles qu'un product owner les écrirait après une discussion avec toi. Garde-les sous les yeux pendant tout le module : chaque test de la section 13 en vérifie une.

### 2.1 Règles métier

| N° | Règle | Où elle vit |
|---|---|---|
| R1 | On ne s'inscrit que sur un type de billet **en vente** (événement publié, fenêtre de vente ouverte, pas commencé) **et épuisé**. S'il reste des places, on les achète directement. | `JoinWaitlistProcessor` → 422 |
| R2 | La quantité demandée va de 1 à 20 et ne dépasse pas `maxPerOrder` du type de billet. | DTO + processor → 422 |
| R3 | Un client ne peut pas être deux fois en attente sur le même type de billet. | processor + verrou → 409 |
| R4 | Seul un client connecté s'inscrit ; il voit ses inscriptions dans `GET /api/me/waitlist`. | `security` + extension Doctrine |
| R5 | Le client peut quitter la liste **tant qu'aucune place ne lui a été proposée**. Après, il annule la commande (ce qui passe la place au suivant). | voter (403) + processor (422) |
| R6 | Quand des places reviennent (expiration, annulation, remboursement), elles sont proposées **dans l'ordre d'inscription**, et **personne ne double** : si le premier veut plus de places qu'il n'en reste, on attend. | `OfferReleasedSeatsHandler` |
| R7 | « Proposer » = créer pour le client une **commande en attente** qui bloque les places pendant `WAITLIST_OFFER_MINUTES` (60 min par défaut) et lui envoyer un e-mail avec le lien de paiement. | handler + e-mail |
| R8 | Une offre non payée expire comme toute commande ; les places passent au suivant. L'inscription reste « proposée » (l'issue se lit dans le statut de la commande). | mécanisme existant |
| R9 | L'organisateur voit le nombre de **places demandées** en liste d'attente, par type de billet et au total. | `StatsQueries` + cache |
| R10 | Rien ne doit casser : anti-survente, libération unique des places, tests existants, CI. | tout le module |

### 2.2 Ce qu'on ne fait pas (périmètre)

Un bon développeur sait aussi dire ce qui est **hors périmètre**, et l'écrire. Ici :

- on ne bloque pas les achats du grand public quand la liste n'est pas vide (voir la discussion en section 14) ;
- on ne gère pas de « position dans la file » affichée au client (facile à ajouter, exercice bonus) ;
- on n'envoie pas de rappel « plus que 10 minutes » ;
- les offres pour des billets **gratuits** sont confirmées tout de suite par `OrderPlacer` (comme une commande gratuite normale) : le client reçoit directement ses billets.

### 2.3 Le flux complet

```text
  client A paie pas / annule / est remboursé
            │
            ▼
  OrderLifecycle (transaction + verrou sur la commande)
     └─ workflow "order" : expire | cancel | refund
          └─ ReleaseHeldSeatsListener
               ├─ TicketTypeRepository::release()      (UPDATE atomique)
               └─ bus->dispatch(OfferReleasedSeats)   (même transaction)
            │ COMMIT
            ▼
  worker Messenger (transport async = table messenger_messages)
     └─ OfferReleasedSeatsHandler  (verrou par type de billet)
          pour chaque inscrit "waiting", du plus ancien au plus récent :
            ├─ plus assez de places pour lui ? → stop (personne ne double)
            ├─ OrderPlacer::place(client, panier, 60 min)
            ├─ entry->offer(order)
            └─ bus->dispatch(SendWaitlistOffer)  (même transaction)
            ▼
     └─ SendWaitlistOfferHandler → e-mail Twig "une place vous attend"
            ▼
  client B paie (Module 6) ─────────► billets (Module 7)
  client B ne paie pas → expire ────► ReleaseHeldSeatsListener → client C...
```

Remarque la symétrie : la liste d'attente n'invente **aucun** nouveau mécanisme de stock. Elle ajoute une entité, deux messages, deux handlers, et quelques lignes dans du code existant.

## 3. Organisation du travail

### 3.1 Ta branche

Dans ton dépôt `D:\Projects\fety-tuto` (créé au Module 1), pars d'un arbre propre :

```bash
cd D:/Projects/fety-tuto
git status
git switch main
git switch -c feature/waitlist
```

Résultat attendu :

```text
Switched to a new branch 'feature/waitlist'
```

Si `git status` montre des fichiers modifiés, commite-les ou range-les (`git stash`) avant : un projet final se mène sur une base saine.

Vérifie aussi que tout est vert **avant** de commencer. C'est un réflexe professionnel : si un test échoue déjà, tu dois le savoir avant de toucher au code, sinon tu croiras l'avoir cassé.

```bash
cd api
docker compose up -d --wait
docker compose exec php php bin/phpunit
```

Résultat attendu (le nombre exact dépend de tes exercices précédents ; le dépôt de référence en compte 103) :

```text
OK (103 tests, ... assertions)
```

### 3.2 Les étapes

Le projet est découpé en dix étapes, qui sont les exercices 12.1 à 12.10 de la fin du module. Chaque étape a des **consignes**, un **indice**, un **point de contrôle** ; son **corrigé complet** est dans la section `## Corrigés`.

| Étape | Exercice | Contenu | Fichiers principaux |
|---|---|---|---|
| 1 | 12.1 ⭐ | Enum, entité, repository, migration | `Enum/WaitlistStatus.php`, `Entity/WaitlistEntry.php`, `Repository/WaitlistEntryRepository.php`, `migrations/` |
| 2 | 12.2 ⭐⭐ | S'inscrire : DTO, processor, opération `Post` | `Dto/Waitlist/JoinWaitlistRequest.php`, `State/Waitlist/JoinWaitlistProcessor.php` |
| 3 | 12.3 ⭐⭐ | Lister, lire, quitter : extension, voter, `Delete` | `Doctrine/Extension/WaitlistOwnerExtension.php`, `Security/Voter/WaitlistVoter.php`, `State/Waitlist/LeaveWaitlistProcessor.php` |
| 4 | 12.4 ⭐⭐ | Se brancher sur `ReleaseHeldSeatsListener` | `Message/OfferReleasedSeats.php`, `EventListener/ReleaseHeldSeatsListener.php`, `messenger.yaml` |
| 5 | 12.5 ⭐⭐⭐ | Proposer les places : handler, verrou, `OrderPlacer` | `MessageHandler/OfferReleasedSeatsHandler.php`, `Checkout/OrderPlacer.php` |
| 6 | 12.6 ⭐⭐ | L'e-mail | `Message/SendWaitlistOffer.php`, `MessageHandler/SendWaitlistOfferHandler.php`, `templates/emails/waitlist_offer.html.twig` |
| 7 | 12.7 ⭐⭐ | Compteur dans les stats + cache | `Stats/StatsQueries.php`, `Stats/SalesSummary.php`, `Stats/TicketTypeSales.php`, `Stats/StatsCacheInvalidator.php` |
| 8 | 12.8 ⭐⭐⭐ | Tests API + intégration + non-régression | `tests/Api/Waitlist/WaitlistTest.php`, `tests/Integration/Waitlist/WaitlistOfferTest.php` |
| 9 | 12.9 ⭐⭐ | Front React | `front/src/lib/waitlist.ts`, `front/src/components/WaitlistButton.tsx`, `TicketPicker.tsx`, `MyTickets.tsx` |
| 10 | 12.10 ⭐ | CI verte et commit | — |

### 3.3 Comment utiliser ce module

Tu as deux façons de travailler, choisis selon ton niveau de confiance :

- **Mode autonome** (recommandé) : lis les sections 4 à 12 qui expliquent les décisions, fais l'exercice, **puis seulement** compare avec le corrigé. Tu apprendras beaucoup plus de tes différences que d'une copie.
- **Mode guidé** : si tu bloques plus de 30 minutes sur une étape, lis l'indice, puis le début du corrigé, ferme-le, et reprends.

Dans les deux cas, **ne passe pas à l'étape suivante tant que le point de contrôle n'est pas atteint**. Une erreur à l'étape 1 (une colonne mal nommée) devient une après-midi de débogage à l'étape 8.

> [!ASTUCE]
> Fais un petit commit local à chaque point de contrôle (`git commit -m "wip: waitlist step 1"`). Tu pourras revenir en arrière facilement (`git diff HEAD~1`) et, à la fin, tout regrouper en un commit propre avec `git reset --soft main` puis un seul `git commit`. C'est ce que font beaucoup d'équipes avant d'ouvrir une merge request.

## 4. Étape 1 — Le modèle : une inscription, ses états, sa table

### 4.1 Quelles données ?

Une inscription relie **un client** à **un type de billet**, pour **une quantité**. Elle a un **statut**, une **date d'inscription** (pour l'ordre de passage), et, une fois servie, la **commande** créée pour le client et la **date de l'offre**.

Pourquoi le type de billet et pas l'événement ? Parce que le stock vit sur `TicketType` (`quota`, `sold`), et que « Fosse » peut être complète alors que « Balcon » ne l'est pas. Le client attend un type de billet précis.

### 4.2 Combien d'états ?

Tu pourrais être tenté par un gros enum : `waiting`, `notified`, `paid`, `expired`, `cancelled`, `left`… Méfie-toi : chaque état stocké est un état **à maintenir synchronisé**. Si l'inscription dit `paid` mais que la commande a été remboursée, laquelle croire ?

La règle de conception à retenir : **ne stocke pas ce que tu peux lire ailleurs**. Une fois la place proposée, toute l'histoire (payée, expirée, annulée, remboursée) est déjà dans le **statut de la commande**, gouverné par le workflow `order` (Module 2). L'inscription n'a donc besoin que de trois états :

| Statut | Sens | Transition |
|---|---|---|
| `waiting` | dans la file | à la création |
| `offered` | des places ont été bloquées pour le client (une commande existe) | par le handler d'offre |
| `left` | le client a quitté la file | par `DELETE` |

> [!NOTE]
> Pourquoi pas un troisième workflow Symfony (`config/packages/workflow.yaml`) ? Avec trois états et deux transitions sans effet de bord, une méthode `offer()` qui refuse si l'inscription n'est plus `waiting` suffit. Un workflow apporte de la valeur quand il y a des **listeners** sur les transitions (comme `ReleaseHeldSeatsListener` sur `order`) ou un graphe à documenter. Savoir **ne pas** sortir l'artillerie lourde fait partie du niveau « pro ».

### 4.3 L'entité, dans le style de Fety

Ouvre `api/src/Entity/Order.php` et observe les conventions que tu dois reproduire :

- identifiant `Uuid` v7 généré dans le constructeur (`$this->id = Uuid::v7();`) — trié dans le temps, ce qui nous servira pour départager deux inscriptions de la même seconde ;
- `use TimestampableTrait;` + `#[ORM\HasLifecycleCallbacks]` pour `createdAt` / `updatedAt` ;
- relations obligatoires passées **au constructeur** (`new Order($customer, $event, ...)`), jamais de setter public pour elles ;
- statut en enum PHP avec `enumType:` ;
- nom de table au pluriel (`orders`, `ticket_types`) ;
- index composites déclarés en attribut (`#[ORM\Index(name: 'idx_order_status_expires', columns: ['status', 'expires_at'])]`) ;
- commentaire de classe en anglais qui explique **pourquoi**.

Pour la file d'attente, la requête qui comptera est : « les inscriptions `waiting` de ce type de billet, des plus anciennes aux plus récentes ». D'où l'index `(ticket_type_id, status, created_at)`, dans cet ordre : égalité, égalité, puis tri. Rappel (Tome 1, Module 6) : un index composite sert aux requêtes qui filtrent sur ses **premières** colonnes ; mettre la colonne de tri en dernier permet à PostgreSQL de lire les lignes déjà triées.

### 4.4 Les clés étrangères et la suppression

Que se passe-t-il si l'organisateur supprime le type de billet ? `TicketTypeVoter` ne l'autorise que si aucune commande ne l'a jamais référencé. Une inscription en attente, elle, n'a pas de valeur sans son type de billet : `onDelete: 'CASCADE'`. Même chose si l'utilisateur est supprimé.

Et la commande ? Une commande n'est jamais supprimée dans Fety (on garde l'historique), mais par prudence `onDelete: 'SET NULL'` : l'inscription survit sans lien.

### 4.5 La migration

Rappel — Module 2 : on génère la migration avec `make:migration`, on la **relit**, et on y ajoute à la main ce que Doctrine ne gère pas, comme les contraintes `CHECK`. Ouvre `api/migrations/Version20261123161122.php`, tu y trouves :

```php
// Business invariants also enforced by the database (Doctrine does not manage CHECK constraints).
$this->addSql('ALTER TABLE ticket_types ADD CONSTRAINT chk_ticket_types_stock CHECK (sold >= 0 AND sold <= quota)');
// ...
$this->addSql('ALTER TABLE order_items ADD CONSTRAINT chk_order_items_quantity CHECK (quantity > 0)');
```

Tu feras pareil pour la quantité : `CHECK (quantity BETWEEN 1 AND 20)`.

> [!ATTENTION]
> Tu pourrais vouloir garantir la règle R3 (« pas deux inscriptions `waiting` pour le même client et le même billet ») par un **index unique partiel** PostgreSQL : `CREATE UNIQUE INDEX ... ON waitlist_entries (customer_id, ticket_type_id) WHERE status = 'waiting'`. C'est une excellente idée en soi. Mais attention au piège : un index ajouté **à la main** dans une migration n'est pas connu du mapping Doctrine, et `doctrine:schema:validate` (exécuté en CI, Module 9) peut alors signaler que la base et les entités ne sont plus synchronisées. Le corrigé garantit R3 par un **verrou** et une vérification (comme `PlaceOrderProcessor` le fait pour les commandes en double) ; l'index partiel est proposé en « pour aller plus loin », à condition de vérifier que la CI reste verte.

### 4.6 Le repository

Deux requêtes suffisent :

- `isWaiting(User, TicketType): bool` — pour R3. Calque-la sur `OrderRepository::hasPendingOrder()` : `select('o.id')`, `setMaxResults(1)`, `getOneOrNullResult()`. On ne charge pas d'entité pour répondre oui/non.
- `findNextWaiting(TicketType, int $limit): list<WaitlistEntry>` — la file, triée par `createdAt` puis `id`. Le second critère est indispensable : `createdAt` est stocké à la **seconde** (`TIMESTAMP(0)`), deux inscriptions de la même seconde seraient sinon dans un ordre imprévisible. L'UUID v7 commence par un horodatage en millisecondes : il départage proprement. Le dépôt utilise déjà cette astuce : `order: ['createdAt' => 'DESC', 'id' => 'DESC']` sur `/me/orders`.

**Point de contrôle de l'étape 1** : `doctrine:schema:validate` est vert, la table existe en base de dev et en base de test. Voir l'exercice 12.1.

## 5. Étape 2 — S'inscrire : DTO d'entrée, processor, règles

### 5.1 Pourquoi un DTO ?

Rappel — Module 5 : `POST /api/orders` ne prend pas une `Order` mais un `CreateOrderRequest`, parce que le client ne doit envoyer **que ce qu'il veut** (des lignes de panier), jamais des montants. Même logique ici : le client dit « ce type de billet, cette quantité ». Le statut, le client, les dates sont décidés par le serveur. Si l'on exposait l'entité en écriture, un client malin pourrait envoyer `"status": "offered"`.

Le DTO `JoinWaitlistRequest` ressemble trait pour trait à `OrderLine` (`api/src/Dto/Order/OrderLine.php`) : un `?TicketType $ticketType` envoyé sous forme d'**IRI** (`"/api/ticket_types/0193…"`) que API Platform résout en entité, et un `int $quantity` borné.

> [!DANS-LE-CODE]
> `api/src/Dto/Order/OrderLine.php` :
> ```php
> #[Assert\NotNull(message: 'Type de billet inconnu.')]
> public ?TicketType $ticketType = null;
>
> #[Assert\Range(min: 1, max: 20)]
> public int $quantity = 1;
> ```

> [!ATTENTION]
> Piège réel du dépôt (Module 4) : un DTO d'entrée sur une ressource qui déclare des **groupes de dénormalisation par défaut** ne reçoit rien, car ses propriétés ne sont dans aucun de ces groupes ; il lui faut alors son propre groupe. Ici, `WaitlistEntry` ne déclare **pas** de `denormalizationContext` (comme `Order`), donc le DTO est dénormalisé entièrement. Si un jour tu ajoutes un `denormalizationContext` à la ressource, souviens-toi de ce piège.

### 5.2 Les règles du processor

Le processor `JoinWaitlistProcessor` applique R1 à R3. L'ordre des vérifications compte :

1. **Règles sans verrou d'abord** (comme `OrderPlacer::assertSingleEventOnSale()`) : type de billet en vente ? épuisé ? quantité ≤ `maxPerOrder` ? Ces règles lisent l'état du billet ; elles ne protègent pas contre une course, mais elles rejettent 99 % des requêtes invalides sans rien bloquer.
2. **Verrou par client** puis vérification « déjà inscrit ? » puis insertion. Sans verrou, deux requêtes simultanées (double clic) passent toutes les deux le test `isWaiting()` avant que l'une ait inséré : deux inscriptions. C'est le même raisonnement que dans `PlaceOrderProcessor` :

```php
$lock = $this->lockFactory->createLock('checkout.'.$customer->getId()->toRfc4122(), ttl: 30);
if (!$lock->acquire()) { // non-blocking: fail fast rather than queue duplicates
    throw new ConflictHttpException('Une commande est déjà en cours de création pour ce compte.');
}
```

Rappel — Module 5 : le `LockFactory` de Fety est configuré sur PostgreSQL (verrou consultatif, *advisory lock*, `LOCK_DSN=postgresql+advisory://...`), donc il fonctionne entre tous les processus PHP et tous les serveurs.

### 5.3 Quel code HTTP ?

Tu as vu au Module 5 la différence entre **409 Conflict** et **422 Unprocessable Content** :

- **422** : la requête est bien formée mais **viole une règle métier** liée à son contenu. On renvoie une liste de violations avec un `propertyPath`, pour que le front affiche le message au bon endroit. Fety a un utilitaire pour ça : `App\Checkout\CheckoutViolation::at('promoCode', 'Code promo invalide ou expiré.')`. Tu le réutilises.
- **409** : la requête entre en **conflit avec l'état actuel** d'une ressource (« tu es déjà inscrit », « une commande est déjà en cours »). Refaire la même requête plus tard pourrait réussir.

Donc : billet pas en vente, places encore disponibles, quantité trop grande → 422 ; déjà inscrit → 409.

**Point de contrôle de l'étape 2** : un `POST /api/waitlist_entries` sur un billet épuisé renvoie 201 ; sur un billet disponible, 422. Voir l'exercice 12.2.

## 6. Étape 3 — Lire et quitter : extension, voter, `Delete`

### 6.1 « Mes inscriptions »

`GET /api/me/waitlist` doit renvoyer les inscriptions **du client connecté uniquement**, même pour un admin (« me » veut dire « moi »). Fety résout ce problème avec une **extension Doctrine** API Platform (Module 4) qui ajoute un `WHERE` à la requête de collection, ciblée par le **nom** de l'opération. Relis `api/src/Doctrine/Extension/OrderOwnerExtension.php` : la tienne en est une copie à trois mots près.

> [!NOTE]
> Pourquoi pas un filtre dans le provider, ou `security: "object.getCustomer() == user"` ? Sur une **collection**, `security` est évalué une fois, sur la requête, pas ligne par ligne. Et filtrer en PHP après avoir tout chargé casserait la pagination. L'extension filtre **en SQL**, avant pagination.

### 6.2 Le voter

Rappel — Module 4 : un **voter** répond à « cet utilisateur a-t-il le droit de faire X sur cet objet ? ». Fety met **les droits** dans les voters et **l'état métier** dans le workflow ou le processor ; relis le commentaire de `OrderVoter` :

```php
 * Whether the order can still be cancelled/paid/refunded (status) is the
 * workflow's business, not the voter's: a refused transition is a 422, not a 403.
```

Pour la liste d'attente :

- `WAITLIST_VIEW` : le client, l'organisateur de l'événement, un admin (service client) ;
- `WAITLIST_LEAVE` : le client seulement.

« Peut-on encore quitter ? » (statut `waiting`) n'est **pas** une question de droits : un client qui tente de quitter une inscription déjà servie reçoit 422 avec un message utile (« annulez la commande »), pas un 403 qui laisserait croire qu'il n'est pas chez lui.

### 6.3 Quitter sans effacer

Le `DELETE` d'API Platform supprime la ligne par défaut. Ici on préfère **marquer** l'inscription `left` : on garde l'historique (combien de gens ont abandonné ? utile à l'organisateur) et la ligne ne compte plus dans la file ni dans les statistiques. On remplace donc le processor par défaut par `LeaveWaitlistProcessor`, qui renvoie `null` : API Platform répond **204 No Content**, exactement comme une vraie suppression. Pour le client HTTP, c'est un `DELETE` normal ; pour la base, c'est un *soft delete* (suppression logique).

**Point de contrôle de l'étape 3** : la route apparaît dans `debug:router`, un autre utilisateur reçoit 403 sur le `DELETE`, le propriétaire 204. Voir l'exercice 12.3.

## 7. Étape 4 — Se brancher sur la libération des places

### 7.1 Un seul endroit où les places reviennent

C'est le moment le plus délicat du projet, et la raison pour laquelle on a passé tant de temps sur l'architecture au Module 5. Où, dans Fety, des places reviennent-elles en vente ? Cherche les appels à `release(` :

```bash
docker compose exec php grep -rn "release(" src
```

Résultat attendu (extrait, lignes raccourcies) :

```text
src/EventListener/ReleaseHeldSeatsListener.php:  $this->ticketTypes->release(...);
src/EventListener/ReleaseHeldSeatsListener.php:  $this->promoCodes->release(...);
src/Repository/TicketTypeRepository.php:  public function release(TicketType $ticketType, ...
```

Un seul appelant pour le stock des billets. Ce n'est pas un hasard : c'est une décision d'architecture du Module 5. Peu importe **comment** une commande quitte les états qui bloquent des places (expiration par le job, annulation par le client, remboursement par l'organisateur, annulation de l'événement), elle passe par une transition du workflow `order`, et `ReleaseHeldSeatsListener` écoute ces trois transitions :

```php
#[AsTransitionListener(workflow: 'order', transition: 'cancel')]
#[AsTransitionListener(workflow: 'order', transition: 'expire')]
#[AsTransitionListener(workflow: 'order', transition: 'refund')]
public function __invoke(TransitionEvent $event): void
```

Grâce à ce point de passage unique, la liste d'attente n'a besoin d'être branchée qu'à **un** endroit. Si chaque processor avait appelé `release()` lui-même, tu devrais modifier quatre fichiers, et oublier le cinquième le jour où quelqu'un en ajoute un.

> [!ANALOGIE]
> C'est comme un barrage avec une seule vanne : pour compter l'eau qui sort, tu poses un compteur sur la vanne, pas sur chaque ruisseau en aval.

### 7.2 Ce que le listener doit faire (et rien de plus)

Le listener tourne **dans la transaction** d'`OrderLifecycle::locked()` — relis son commentaire de classe : « Runs inside OrderLifecycle's transaction: if the flush fails, the release is rolled back too. » On veut donc y ajouter le strict minimum : **dispatcher un message** `OfferReleasedSeats` par type de billet libéré. Pas de requête sur la liste d'attente, pas de création de commande, pas d'e-mail.

Trois détails importants :

1. **Un message par type de billet, pas par ligne.** Une commande peut-elle contenir deux lignes du même type ? Non, `OrderPlacer::mergeLines()` fusionne les doublons. Mais une commande peut contenir « Fosse » et « Balcon » : deux messages. On dédoublonne quand même avec un tableau indexé par l'identifiant, par robustesse.
2. **Le message contient un identifiant, pas une entité.** Règle Messenger (Module 5) : un message est **sérialisé** dans la table `messenger_messages`, puis relu par un autre processus, peut-être des minutes plus tard. Une entité sérialisée serait une copie figée et détachée. On transporte l'`Uuid`, le handler relit l'état frais.
3. **On dispatche pendant la transaction.** Le transport `async` est `doctrine://default` : l'insertion du message se fait par la même connexion, dans la même transaction. Si le flush échoue ensuite, le message disparaît avec le rollback. Si tout réussit, le message et la libération sont validés **ensemble**. C'est l'atomicité « en base ET dans la file » du Module 6, gratuite parce que la file **est** la base.

> [!ATTENTION]
> Cette garantie dépend du transport. Si un jour Fety passe à RabbitMQ ou Redis pour Messenger, le dispatch n'est plus transactionnel : il faudra un vrai *outbox* (table de messages à envoyer, relayée après commit). Savoir dire **pourquoi** ça marche aujourd'hui et **quand** ça cesserait de marcher est exactement ce qu'on attend d'un développeur confirmé.

### 7.3 Le routage

Un message sans routage est traité **de façon synchrone**, dans le processus qui l'a dispatché. Ici, ce serait catastrophique : le handler d'offre tournerait dans la requête d'annulation du client, dans sa transaction, avec ses verrous. Il faut donc ajouter les deux nouveaux messages au routage `async` de `api/config/packages/messenger.yaml`, à côté de `App\Message\SendOrderConfirmation: async`.

En test, le transport `async` est `in-memory://` (voir le bloc `when@test` du même fichier) : les messages restent en mémoire et les tests les traitent avec `runWorker()` (Module 9).

### 7.4 Non-régression : un test existant va casser

Lance la suite de tests après cette étape. Un test du Module 6 échoue :

```text
1) App\Tests\Api\Payment\PaymentTest::testPaymentArrivingAfterCancellationIsRefunded
the payment page is closed
Failed asserting that two arrays are identical.
```

Ce test vérifie la **liste exacte** des messages traités après une annulation :

```php
self::assertSame([CancelCheckoutSession::class], self::runWorker(), 'the payment page is closed');
```

Désormais, l'annulation dispatche aussi `OfferReleasedSeats`. Le test n'est pas « faux » : il décrivait le comportement d'avant, et ton changement **modifie volontairement** ce comportement. C'est une **régression attendue**, et c'est précisément pour ça qu'on écrit des assertions strictes : elles te forcent à constater chaque effet de bord. Corrige l'assertion en ajoutant `OfferReleasedSeats::class` à la position que montre le diff de PHPUnit (l'ordre dépend de l'ordre dans lequel Symfony a enregistré les deux listeners de la transition `cancel`).

> [!ASTUCE]
> Quand un test casse après ton changement, pose-toi toujours les questions dans cet ordre : (1) mon code a-t-il un bug ? (2) le test décrivait-il un comportement que je change **exprès** ? Ne modifie jamais un test pour « le faire passer » sans avoir répondu clairement à (1).

**Point de contrôle de l'étape 4** : `debug:messenger` connaît `OfferReleasedSeats`, la suite de tests est verte après correction de `PaymentTest`. Voir l'exercice 12.4.

## 8. Étape 5 — Proposer les places au premier de la file

C'est le cœur du projet, et l'exercice ⭐⭐⭐. Prends ton temps.

### 8.1 Réutiliser `OrderPlacer`

Créer une commande en attente, c'est : vérifier que le billet est en vente, refuser si le client a déjà une commande en attente pour l'événement, réserver les places atomiquement, créer la commande, gérer le cas gratuit. Tout ça existe dans `OrderPlacer::place()`, testé, éprouvé. On ne le recopie pas.

Il manque une seule chose : le **délai**. `OrderPlacer` lit le paramètre `%app.order_hold_minutes%` (15 minutes, variable `ORDER_HOLD_MINUTES`) :

```php
$order = new Order($customer, $event, $this->references->generate(), $now->modify(\sprintf('+%d minutes', $this->holdMinutes)));
```

Une personne prévenue par e-mail a besoin de plus de temps qu'un client déjà sur la page : il doit voir l'e-mail, sortir sa carte… On ajoute donc un **paramètre optionnel** à `place()` : `?int $holdMinutes = null`. `null` = comportement inchangé ; le handler passe 60. C'est une modification **rétrocompatible** : aucun appelant existant ne change.

> [!NOTE]
> Une alternative serait un service `WaitlistOrderPlacer` qui dupliquerait la transaction. Mauvaise idée : le jour où l'on corrige un bug d'anti-survente dans `OrderPlacer`, la copie garderait le bug. **Un seul chemin d'écriture** pour le stock, c'est la règle d'or héritée du Module 2.

Le délai vient d'un nouveau paramètre, déclaré comme le premier dans `api/config/services.yaml` :

```yaml
parameters:
    # How long a pending order holds its seats before they go back on sale.
    app.order_hold_minutes: '%env(int:ORDER_HOLD_MINUTES)%'
```

Tu ajoutes `app.waitlist_offer_minutes: '%env(int:WAITLIST_OFFER_MINUTES)%'` et la variable `WAITLIST_OFFER_MINUTES=60` dans `api/.env`, à côté de `ORDER_HOLD_MINUTES=15`. La valeur de `.env` s'applique aussi en production tant que tu ne la surcharges pas dans `render.yaml` (Module 11).

> [!ATTENTION]
> Paiement Stripe : une session Checkout doit expirer au moins 30 minutes après sa création (piège réel du Module 6, `expires_at` ≥ 30 min). Une offre de 60 minutes laisse de la marge ; si tu descends sous 30 minutes, relis comment `StartCheckoutProcessor` calcule l'expiration de la session.

### 8.2 L'algorithme

```text
handler(OfferReleasedSeats ticketTypeId)
  verrou "waitlist-offer.<ticketTypeId>" (bloquant)
  ticketType = find(ticketTypeId)
  si absent ou plus en vente -> rien (événement annulé, commencé, billet supprimé)
  pour chaque inscription "waiting" du type, plus ancienne d'abord (50 max) :
      si places restantes < quantité demandée -> STOP   (R6 : personne ne double)
      BEGIN
        commande = OrderPlacer::place(client, panier, 60 min)
        inscription.offer(commande)
        flush
        dispatch(SendWaitlistOffer)
      COMMIT
      le client a déjà une commande en attente (409) -> ROLLBACK, inscrit suivant
      plus de places (422, un acheteur est passé avant) -> ROLLBACK, STOP
  clear() de l'EntityManager
```

Détaillons les choix.

**Pourquoi un verrou par type de billet ?** En production, il n'y a qu'un worker (Module 11), mais rien n'empêche d'en lancer deux. Deux expirations du même type de billet à la même minute produisent deux messages, traités en parallèle par deux workers : tous deux liraient la même file et tenteraient de servir le même premier inscrit. La réservation atomique empêcherait la survente (le second `reserve()` échouerait), mais le premier inscrit pourrait recevoir deux commandes si les deux workers passent `hasPendingOrder()` avant que l'un ait commité. Le verrou **sérialise** le traitement d'un même type de billet. Il est **bloquant** (`acquire(true)`) : contrairement à `PlaceOrderProcessor`, où l'on préfère répondre 409 vite à un humain, ici l'autre worker aura fini dans quelques millisecondes, et son travail ne rend pas le nôtre inutile (il reste peut-être des places pour la personne suivante).

**Pourquoi une transaction autour de `place()` ?** `place()` ouvre déjà sa propre transaction. Mais on veut que trois choses soient **atomiques ensemble** : la commande créée, l'inscription passée à `offered`, et le message d'e-mail mis en file. Sans transaction englobante, un crash juste après `place()` laisserait une commande bloquant des places pour un client que personne ne prévient. Avec DBAL 4, une transaction **imbriquée** dans une autre utilise un **savepoint** (point de sauvegarde) : le `rollBack()` de `place()` en cas d'échec n'annule que son propre travail, puis l'exception remonte, et notre `catch` annule la transaction englobante. Tu utilises d'ailleurs déjà ce mécanisme sans le savoir : en test, DAMA (Module 9) ouvre une transaction autour de chaque test, et toutes les transactions de Fety y sont imbriquées.

> [!NOTE]
> Rappel du piège réel du Module 5 : `EntityManager::wrapInTransaction()` **ferme** l'EntityManager quand une exception le traverse. Dans un handler qui boucle sur plusieurs inscriptions, un EntityManager fermé ferait échouer **toutes** les suivantes. C'est pourquoi Fety (et ce handler) gère les transactions **à la main** avec la connexion DBAL : `beginTransaction()` / `commit()` / `rollBack()`.

**Pourquoi distinguer 409 et 422 ?** `place()` signale ses refus par des exceptions HTTP, puisqu'il est d'abord appelé par l'API :

- `ConflictHttpException` : « vous avez déjà une commande en attente de paiement pour cet événement ». Cet inscrit est en train d'acheter autre chose pour le même événement ; on ne lui bloque pas en plus des places, on **passe au suivant**, et il garde sa place dans la file pour la prochaine libération.
- `ValidationException` (une `CheckoutViolation`) : plus assez de places (un acheteur du catalogue a été plus rapide entre la libération et notre traitement), ou billet plus en vente. Inutile d'essayer les suivants : **stop**.

Toute autre exception (base indisponible…) est relancée après rollback : Messenger **réessaie** le message (3 fois, délai croissant, `retry_strategy` de `messenger.yaml`), puis le range dans le transport `failed` (Module 5).

**Pourquoi « personne ne double » ?** Imagine : il reste 2 places, Hery (premier) en veut 3, Lova (deuxième) en veut 1. Servir Lova est tentant (une place vendue de plus), mais injuste : Hery attend depuis plus longtemps et ne sera peut-être jamais servi si les petites demandes passent toujours devant. C'est le problème classique de la **famine** (*starvation*) dans les files d'attente. La règle stricte est simple à expliquer au client (« vous êtes servi dans l'ordre ») ; d'autres politiques existent (proposer à Hery une offre partielle, limiter la quantité à l'inscription), c'est une discussion produit. L'important est que le code rende la règle **explicite** dans un commentaire.

**Pourquoi `clear()` à la fin ?** Le worker est un processus long (Modules 5 et 11). Chaque entité chargée reste dans la **carte d'identité** (*identity map*) de l'EntityManager, et la mémoire grossit. `ExpirePendingOrdersHandler` fait déjà `$this->entityManager->clear();` pour cette raison. Rappel du piège réel : `detach()` ne suffit pas (les entités liées restent gérées), c'est `clear()` qu'il faut.

### 8.3 La chaîne qui se referme

Suis le scénario « Hery ne paie pas » :

1. 20 h 00 : la commande de Rado expire → `ReleaseHeldSeatsListener` → `OfferReleasedSeats`.
2. 20 h 00 : le worker sert Hery → commande en attente jusqu'à 21 h 00.
3. 21 h 01 : le job d'expiration (toutes les minutes, `App\Schedule`) expire la commande de Hery → `ReleaseHeldSeatsListener` → `OfferReleasedSeats`.
4. 21 h 01 : le worker sert Lova.

Aucune ligne de code spécifique à « l'offre a expiré » : c'est le mécanisme d'expiration existant qui fait tourner la file. L'inscription de Hery reste `offered`, et sa commande dit `expired` : l'histoire est complète et cohérente.

**Point de contrôle de l'étape 5** : en annulant une commande d'un billet épuisé avec un inscrit en attente, puis en lançant le worker, une nouvelle commande `pending` apparaît pour l'inscrit, avec `expires_at` à +60 minutes. Voir l'exercice 12.5.

## 9. Étape 6 — L'e-mail « une place vous attend »

### 9.1 Un deuxième message, pas un appel direct

Pourquoi ne pas envoyer l'e-mail directement dans `OfferReleasedSeatsHandler` ? Pour les mêmes raisons qu'au Module 7 avec `SendOrderConfirmation` :

- l'e-mail ne doit partir **que si** la transaction de l'offre est validée (le message `SendWaitlistOffer` est dispatché dans la transaction, donc il n'existe que si elle commite) ;
- l'envoi peut échouer (serveur SMTP en panne) : il est réessayé **indépendamment**, sans refaire l'offre ;
- le handler d'offre reste court, et il tient un verrou.

Le handler `SendWaitlistOfferHandler` ressemble à `SendOrderConfirmationHandler` (`api/src/MessageHandler/SendOrderConfirmationHandler.php`). Note la garde au début de ce dernier :

```php
$order = $this->entityManager->find(Order::class, $message->orderId);
if (null === $order || null === $order->getPaidAt()) {
    return; // refunded meanwhile, or never paid: nothing to send
}
```

Un message asynchrone est traité **plus tard** : l'état a pu changer entre-temps. Ton handler fait pareil : si la commande n'est plus `pending` (payée entre-temps — c'est le cas des billets gratuits, payés immédiatement par `OrderPlacer` —, annulée, expirée), on n'envoie rien.

### 9.2 Le lien de paiement

L'e-mail contient un lien vers la page de la commande du front, où le client trouve le bouton de paiement (Module 10). L'URL du front est déjà une variable d'environnement : `FRONT_URL` (`http://localhost:5173` en dev, l'URL Vercel en prod, Module 11), injectée dans `StartCheckoutProcessor` et `FakeGateway` avec `#[Autowire('%env(FRONT_URL)%')]`. Tu fais de même. Le lien : `FRONT_URL/orders/{id}`, la route React `orders/:id` existante.

### 9.3 Le gabarit Twig

Copie la structure de `api/templates/emails/order_confirmation.html.twig` : même `{% apply inline_css %}` (les clients mail ignorent les balises `<style>`, le filtre `inline_css` recopie les styles dans des attributs `style=""`, Module 7), même charte (FETY en orange, carte blanche). Le contenu : prénom, titre de l'événement, date dans le **fuseau de l'événement** (`|date('d/m/Y \\à H\\hi', event.timezone)`), le détail des places, l'heure limite, et un bouton.

> [!ATTENTION]
> L'heure limite doit être affichée dans le fuseau de l'**événement**, pas en UTC. Un client à Antananarivo (UTC+3) qui lit « payez avant 18 h 00 » alors que la limite est 21 h 00 heure locale croit avoir perdu sa place. Toutes les dates sont stockées en UTC (`UtcDateTimeImmutableType`, Module 2) : c'est à l'affichage qu'on convertit.

**Point de contrôle de l'étape 6** : après une annulation et un passage du worker, l'e-mail est visible dans Mailpit (`http://localhost:8025`). Voir l'exercice 12.6.

## 10. Étape 7 — Le compteur dans les statistiques organisateur

### 10.1 Où ajouter le chiffre ?

Le tableau de bord d'un événement (`GET /api/organizer/events/{id}/stats`, Module 8) est un **read model** : `EventStats`, rempli par `EventStatsProvider` à partir de `StatsQueries::salesFigures()`, mis en cache. Le résumé (`SalesSummary`) et chaque ligne de type de billet (`TicketTypeSales`) sont des objets en lecture seule (`final readonly class`).

On ajoute un champ `waitlisted` — le nombre de **places demandées** par les inscriptions `waiting` (pas le nombre d'inscriptions : 3 personnes qui veulent 2 places chacune, c'est une demande de 6 places, et c'est ce qui intéresse l'organisateur) :

- dans `TicketTypeSales` : par type de billet, calculé en SQL ;
- dans `SalesSummary` : la somme, calculée en PHP à partir des lignes, exactement comme `capacity`, `sold` et `held`.

### 10.2 La requête

`StatsQueries::ticketTypeSales()` fait une seule requête agrégée avec `LEFT JOIN` sur les lignes de commande et `GROUP BY tt.id`. Tu pourrais être tenté d'ajouter un `LEFT JOIN waitlist_entries` : **piège**. Joindre deux tables « plusieurs » (lignes de commande ET inscriptions) sur le même type de billet produit un **produit cartésien** : chaque ligne de commande est répétée autant de fois qu'il y a d'inscriptions, et toutes les sommes deviennent fausses.

La bonne solution est une **sous-requête corrélée** dans le `SELECT` :

```sql
(SELECT COALESCE(SUM(w.quantity), 0) FROM waitlist_entries w
  WHERE w.ticket_type_id = tt.id AND w.status = 'waiting') AS waitlisted
```

PostgreSQL l'accepte dans une requête groupée par `tt.id` parce que `tt.id` est la clé primaire (dépendance fonctionnelle : toutes les colonnes de `tt` sont déterminées par `tt.id`). Le statut `'waiting'` est **inliné** depuis l'enum, comme les autres statuts de `StatsQueries` ; relis son commentaire : « Status values are inlined from the enums (constants of the code, never user input); every user value goes through a bound parameter. »

> [!EXEMPLE]
> Pour voir le produit cartésien de tes propres yeux, sur un type de billet avec 2 lignes de commande de 3 places et 2 inscriptions en attente :
> ```sql
> SELECT SUM(oi.quantity) FROM ticket_types tt
> LEFT JOIN order_items oi ON oi.ticket_type_id = tt.id
> LEFT JOIN waitlist_entries w ON w.ticket_type_id = tt.id
> WHERE tt.id = '...';
> -- 12 au lieu de 6 : chaque ligne de commande est comptée deux fois
> ```

### 10.3 Le cache

Rappel — Module 8 : les chiffres de vente sont en cache, avec un **tag** par événement et par organisateur. `StatsCacheInvalidator` écoute les événements Doctrine `postPersist`/`postUpdate`/`postRemove` et note les tags « sales » ; l'invalidation a lieu **après le commit** (avant l'envoi de la réponse HTTP, à la fin d'un message Messenger, à la fin d'une commande console). Il ne reconnaît aujourd'hui que `Order`, `TicketType` et `Event` :

```php
$event = match (true) {
    $entity instanceof Order => $entity->getEvent(),
    $entity instanceof TicketType => $entity->getEvent(),
    $entity instanceof Event => $entity,
    default => null,
};
```

Si tu oublies d'y ajouter `WaitlistEntry`, le symptôme sera subtil : un client s'inscrit, l'organisateur rafraîchit son tableau de bord… et le compteur ne bouge pas, jusqu'à la prochaine commande. C'est le genre de bug qu'aucun test unitaire ne voit, d'où le test API de la section 13 qui consulte les stats **après** des inscriptions.

> [!NOTE]
> Quand le handler d'offre crée une commande, `StatsCacheInvalidator` voit déjà passer l'`Order`, et l'invalidation se fait à la fin du message grâce à `InvalidateStatsMiddleware`. Tu n'as rien à faire de plus côté worker.

### 10.4 Un test existant va (encore) casser

`StatsTest::testEventDashboardFigures` compare le résumé **entier** avec `assertSame([...], $sales['summary'])`. Ton nouveau champ change ce tableau : ajoute `'waitlisted' => 0` à la fin de l'attendu. `assertSame` sur des tableaux associatifs vérifie aussi **l'ordre des clés** : comme le champ est ajouté en dernier dans le constructeur de `SalesSummary`, il doit être en dernier dans l'attendu. Encore une régression attendue, encore une raison d'aimer les assertions strictes.

**Point de contrôle de l'étape 7** : `GET /api/organizer/events/{id}/stats` renvoie `sales.summary.waitlisted` et `sales.ticketTypes[*].waitlisted`. Voir l'exercice 12.7.

## 11. Étape 8 — Les tests

### 11.1 Quels tests, à quel niveau ?

Rappel — Module 9 : Fety a trois niveaux de tests. **Unitaires** (une classe, sans base), **intégration** (le noyau Symfony et la vraie base, mais on appelle les services directement), **API** (une vraie requête HTTP traverse toute la pile : sécurité, sérialisation, validation, processor).

Pour la liste d'attente :

- les **règles d'accès et de validation** (R1 à R5, R9) se testent au niveau **API** : on veut voir les vrais codes HTTP, la vraie sérialisation ;
- la **chaîne complète** « annulation → offre → e-mail » se teste aussi en API, avec `runWorker()` qui joue le rôle du worker ;
- les **scénarios dans le temps** (une offre expire après 60 minutes, puis le suivant est servi ; personne ne double) se testent en **intégration** avec une **horloge simulée** (`ClockSensitiveTrait::mockTime()`), comme `api/tests/Integration/Checkout/OrderExpiryTest.php`. Attendre 60 vraies minutes dans un test n'est pas une option.

### 11.2 Les pièges de test que tu connais déjà

Tous les pièges réels du Module 9 te guettent ici :

- **Client partagé** : `clientAs()` change l'identité de **toutes** les variables `Client`. Si tu écris `$a = clientAs($alice); $b = clientAs($bob); $a->request(...)`, la requête part au nom de Bob. Appelle `clientAs()` juste avant chaque requête, ou garde un seul client à la fois.
- **Transport in-memory vidé au reboot du kernel** : appelle `runWorker()` **juste après** la requête qui a mis les messages en file, avant toute autre requête.
- **Cache vidé** : `ApiTestCase::setUp()` vide les pools de cache ; tu n'as rien à faire de plus.
- **EntityManager vidé par les handlers** : `OfferReleasedSeatsHandler` et `ExpirePendingOrdersHandler` font `clear()`. Dans un test d'intégration, après les avoir appelés, tes objets sont **détachés** : relis-les avec `find()`, ou lis la base en SQL.
- **Dates à la seconde** : deux inscriptions créées dans la même seconde sont départagées par l'UUID v7 ; un petit `usleep(1000)` entre les deux rend l'ordre indiscutable.

> [!ATTENTION]
> `mockTime()` simule `Clock::get()` et tous les services qui reçoivent `ClockInterface`. Il ne simule **pas** `new \DateTimeImmutable()`. Or `TimestampableTrait` utilise `new \DateTimeImmutable()` pour `createdAt`. Ce n'est pas grave ici (l'ordre de la file reste celui des insertions), mais ne fais jamais d'assertion sur `createdAt` dans un test à horloge simulée.

### 11.3 Le nombre de tests attendu

Le dépôt de référence compte 103 tests. Le corrigé en ajoute 10 (8 API, 2 intégration). Tu dois obtenir **OK (113 tests)**, plus éventuellement les tests de tes exercices des modules précédents.

## 12. Étape 9 — Le front

### 12.1 Trois points d'entrée

- Sur la **page d'un événement**, `TicketPicker` affiche « Épuisé » pour un type sans place. On remplace ce texte par un petit composant `WaitlistButton` : un sélecteur de quantité et un bouton « M'avertir ».
- Dans **Mon espace** (`MyTickets.tsx`), un troisième onglet « Liste d'attente » liste les inscriptions, avec un bouton « Quitter » tant qu'on attend, et un lien « Payer ma place » quand une offre existe.
- Dans le **tableau de bord organisateur** (`EventDashboard.tsx`), le nombre de places demandées s'ajoute à l'indice de la carte « Remplissage ».

### 12.2 Les conventions du front

Relis `front/src/components/TicketPicker.tsx` : `useMutation` de TanStack Query, `api<T>()` qui envoie en JSON-LD, `ApiError` qui transporte les `violations` du 422. En JSON-LD, une relation non embarquée est une **IRI** (`"/api/orders/0193…"`) : il faut en extraire l'identifiant pour construire l'URL React `/orders/:id`.

Après une inscription ou un départ, on **invalide** la requête `['me', 'waitlist']` (`queryClient.invalidateQueries`) : TanStack Query la recharge, l'écran reste juste sans gestion d'état à la main (Module 10).

> [!NOTE]
> Côté front, on ne recalcule **aucune** règle : si le billet n'est plus épuisé quand le client clique, le serveur répond 422 « Il reste des places… réservez-les directement », et on affiche ce message. Le front aide, le serveur décide.

## 13. Tester ce qu'on a construit

Récapitulatif des vérifications de bout en bout, à faire dans cet ordre (le détail des commandes est dans le mémo plus bas).

1. **Base** : migration appliquée en dev et en test, `doctrine:schema:validate` vert.
2. **Tests** : `bin/phpunit` → `OK (113 tests, …)`.
3. **Qualité** : `phpstan analyse` sans erreur (niveau 8), `php-cs-fixer fix --dry-run` sans diff, `lint:container`, `lint:twig`.
4. **Manuel** : stack démarrée avec le worker (`docker compose --profile worker up -d`), front lancé (`npm run dev`).
   - connecte-toi en `orga@fety.test`, crée un type de billet de quota 1 sur un événement publié ;
   - en `client@fety.test`, réserve cette place (ne paie pas) ;
   - dans une fenêtre privée, crée un second compte et clique « M'avertir » sur ce billet ;
   - en `client@fety.test`, annule la commande ;
   - quelques secondes plus tard, Mailpit (`http://localhost:8025`) montre l'e-mail « Une place s'est libérée » ; le lien ouvre la page de la commande, prête à payer ;
   - le tableau de bord de l'organisateur affiche 0 place en liste d'attente (l'inscrit a été servi).
5. **Front** : `npm run build` (vérifie aussi TypeScript).

Si l'e-mail n'arrive pas : `docker compose logs worker` (le worker tourne-t-il ?), puis `docker compose exec php php bin/console messenger:failed:show` (le message a-t-il échoué ?).

## Ce qu'un recruteur peut te demander

**« Pourquoi créer une commande pour réserver la place, plutôt qu'un état "réservé" sur l'inscription ? »**
Parce que la commande en attente sait déjà bloquer des places atomiquement, les rendre à l'expiration et être payée. Un second mécanisme de réservation dupliquerait l'anti-survente et doublerait les bugs possibles. La liste d'attente se contente de **créer** une commande au bon moment.

**« Que se passe-t-il si le serveur crashe entre la libération des places et l'envoi de l'e-mail ? »**
La libération et le message `OfferReleasedSeats` sont dans la même transaction (transport Doctrine) : soit les deux existent, soit aucun. Le message reste en file jusqu'au retour du worker. Idem pour l'offre et le message d'e-mail. On perd au pire du temps, jamais une place.

**« Deux workers traitent la même libération : risque ? »**
Le stock ne peut pas être survendu (`UPDATE … WHERE sold + n <= quota`). Pour éviter de servir deux fois le même inscrit, un verrou PostgreSQL par type de billet sérialise le traitement.

**« Un acheteur du catalogue peut-il prendre la place avant l'inscrit ? »**
Oui, dans la fenêtre entre la libération et le passage du worker (quelques secondes). Pour l'empêcher, `OrderPlacer` devrait refuser les achats publics tant que la file n'est pas vide pour ce type de billet ; c'est un choix produit (équité contre simplicité) assumé hors périmètre.

**« Pourquoi seulement trois statuts ? »**
Parce que tout ce qui se passe après l'offre est déjà dans le statut de la commande, gouverné par le workflow. Stocker deux fois la même information, c'est risquer qu'elles divergent.

**« Comment as-tu testé un délai de 60 minutes ? »**
Avec une horloge simulée (`ClockSensitiveTrait::mockTime()` et `$clock->sleep()`), en appelant directement les handlers d'expiration et d'offre dans un test d'intégration.

**« Qu'as-tu dû changer dans les tests existants, et pourquoi est-ce normal ? »**
Deux assertions strictes : la liste des messages après une annulation, et le résumé des stats. Mon changement modifiait volontairement ces comportements ; les assertions strictes m'ont forcé à le constater.

## Résumé du module

- Une fonctionnalité pro commence par les **règles métier** et la **version naïve** à éviter, pas par le code.
- **Réutiliser** les mécanismes existants (commande en attente, expiration, workflow) donne moins de code et plus de garanties.
- Un **point de passage unique** (`ReleaseHeldSeatsListener`) rend l'extension simple : un seul branchement.
- Un listener dans une transaction **signale** (message), il ne **traite** pas.
- Transport Messenger Doctrine = dispatch **transactionnel** ; ce n'est plus vrai avec un autre transport.
- Transactions DBAL manuelles, imbriquées par savepoints ; verrou par ressource dans les workers.
- Ne stocke pas un état que tu peux lire ailleurs.
- Statistiques : sous-requête corrélée plutôt que double `LEFT JOIN` ; penser à l'**invalidation** du cache.
- Les tests existants qui cassent sont des **informations** : régressions attendues ou bugs.
- Fini = tests, PHPStan, CS-Fixer, schéma, build front, CI verte, commit propre.

## Mémo des commandes

| Besoin | Commande (depuis `api/`) |
|---|---|
| Générer la migration | `docker compose exec php php bin/console make:migration` |
| Appliquer (dev) | `docker compose exec php php bin/console doctrine:migrations:migrate -n` |
| Appliquer (test) | `docker compose exec -e APP_ENV=test php php bin/console doctrine:migrations:migrate -n` |
| Vérifier le schéma | `docker compose exec php php bin/console doctrine:schema:validate` |
| Routes ajoutées | `docker compose exec php php bin/console debug:router \| grep waitlist` |
| Messages et handlers | `docker compose exec php php bin/console debug:messenger` |
| Lancer le worker à la main | `docker compose exec php php bin/console messenger:consume async -vv` |
| Messages en échec | `docker compose exec php php bin/console messenger:failed:show` |
| Tests | `docker compose exec php php bin/phpunit` |
| Un seul fichier de test | `docker compose exec php php bin/phpunit tests/Api/Waitlist/WaitlistTest.php` |
| PHPStan | `docker compose exec php vendor/bin/phpstan analyse` |
| CS-Fixer | `docker compose exec php vendor/bin/php-cs-fixer fix` |
| Front (depuis `front/`) | `npm run dev` / `npm run build` |

## Exercices

Tous les exercices se font sur `fety-tuto`, branche `feature/waitlist` (un projet suivi), sauf le 12.10 bonus.

### Exercice 12.1 — Le modèle et la migration ⭐

**Objectif** : créer l'enum `WaitlistStatus`, l'entité `WaitlistEntry`, son repository et la migration.

**Consignes**
1. Crée `api/src/Enum/WaitlistStatus.php` avec trois cas : `waiting`, `offered`, `left`.
2. Crée `api/src/Entity/WaitlistEntry.php` (table `waitlist_entries`) : `id` UUID v7, `customer` (User), `ticketType` (TicketType), `quantity`, `status`, `order` (Order, facultatif), `offeredAt`, `TimestampableTrait`. Relations obligatoires au constructeur. Méthodes `offer(Order, \DateTimeImmutable)`, `leave()`, `isWaiting()`. Getters virtuels sérialisés : `joinedAt`, `ticketTypeName`, `eventTitle`, `eventSlug`. Laisse l'attribut `#[ApiResource]` pour les exercices 12.2 et 12.3 (ou écris-le tout de suite d'après le corrigé).
3. Crée `api/src/Repository/WaitlistEntryRepository.php` avec `isWaiting()` et `findNextWaiting()`.
4. Génère la migration, relis-la, ajoute la contrainte `CHECK` sur la quantité et une description.
5. Applique-la en dev et en test.

**Indice** : copie la structure de `Order.php` (identifiant, trait, relations au constructeur) et de `OrderRepository::hasPendingOrder()`.

**Vérification** : `doctrine:schema:validate` affiche `[OK] The mapping files are correct.` et `[OK] The database schema is in sync with the mapping files.` ; `bin/phpunit` est toujours vert (103 tests).

### Exercice 12.2 — S'inscrire ⭐⭐

**Objectif** : `POST /api/waitlist_entries`.

**Consignes**
1. Crée le DTO `api/src/Dto/Waitlist/JoinWaitlistRequest.php` (`ticketType` en IRI, `quantity` de 1 à 20).
2. Crée `api/src/State/Waitlist/JoinWaitlistProcessor.php` : règles R1 et R2 en 422 (avec `CheckoutViolation`), puis verrou par client et R3 en 409.
3. Déclare l'opération `Post` dans `#[ApiResource]` de l'entité (`input`, `processor`, `security: "is_granted('ROLE_USER')"`), avec `normalizationContext` au groupe `waitlist:read`.

**Indice** : `PlaceOrderProcessor` montre le verrou ; `OrderPlacer::assertSingleEventOnSale()` montre les messages d'erreur.

**Vérification** : dans Swagger (`http://localhost:8000/api`), connecté en client, un `POST` sur un billet épuisé renvoie 201 avec `"status": "waiting"` ; un second `POST` identique renvoie 409 ; sur un billet disponible, 422 avec `propertyPath: "ticketType"`.

### Exercice 12.3 — Lister, lire, quitter ⭐⭐

**Objectif** : `GET /api/me/waitlist`, `GET /api/waitlist_entries/{id}`, `DELETE /api/waitlist_entries/{id}`.

**Consignes**
1. Crée `WaitlistOwnerExtension` (calquée sur `OrderOwnerExtension`).
2. Crée `WaitlistVoter` avec `WAITLIST_VIEW` et `WAITLIST_LEAVE`.
3. Crée `LeaveWaitlistProcessor` : 422 si l'inscription n'est plus `waiting`, sinon `leave()` et `flush()`, retourne `null`.
4. Déclare `GetCollection`, `Get` et `Delete`.

**Vérification** : `debug:router | grep waitlist` montre 4 routes ; un autre client reçoit 403 sur le `DELETE`, le propriétaire 204, et la ligne reste en base avec `status = 'left'`.

### Exercice 12.4 — Signaler la libération des places ⭐⭐

**Objectif** : chaque libération de places met en file un `OfferReleasedSeats`.

**Consignes**
1. Crée `api/src/Message/OfferReleasedSeats.php` (un `Uuid $ticketTypeId`).
2. Modifie `ReleaseHeldSeatsListener` : injecte `MessageBusInterface`, dispatche un message par type de billet libéré, après le traitement du code promo.
3. Route `OfferReleasedSeats` (et `SendWaitlistOffer`, pour l'étape 6) vers `async`.
4. Lance les tests ; corrige l'assertion de `PaymentTest` qui casse.

**Indice** : pour dédoublonner, indexe un tableau par `$ticketType->getId()->toRfc4122()`.

**Vérification** : `bin/phpunit` vert (103 tests) après correction de `PaymentTest`.

### Exercice 12.5 — Proposer les places ⭐⭐⭐

**Objectif** : `OfferReleasedSeatsHandler` sert la file dans l'ordre, avec un délai de 60 minutes.

**Consignes**
1. Ajoute le paramètre `?int $holdMinutes = null` à `OrderPlacer::place()`.
2. Ajoute `app.waitlist_offer_minutes` dans `services.yaml` et `WAITLIST_OFFER_MINUTES=60` dans `.env`.
3. Écris le handler en suivant l'algorithme de la section 8.2 : verrou bloquant par type de billet, transaction englobante, `ConflictHttpException` → suivant, `ValidationException` → stop, autre exception → rollback et relance, `clear()` à la fin.
4. Le handler retourne le nombre d'offres faites (pratique pour les tests).

**Indice** : construis le panier comme le fait `OrderExpiryTest::place()` (un `OrderLine`, un `CreateOrderRequest`).

**Vérification** : manuellement (worker lancé), annule une commande d'un billet épuisé avec un inscrit : `SELECT status, order_id FROM waitlist_entries;` montre `offered` et un `order_id` ; la commande correspondante est `pending` avec `expires_at` une heure plus tard.

### Exercice 12.6 — L'e-mail ⭐⭐

**Objectif** : prévenir l'inscrit servi.

**Consignes**
1. Crée `SendWaitlistOffer` (un `Uuid $entryId`) et dispatche-le dans la transaction de l'offre.
2. Crée `SendWaitlistOfferHandler` : rien si la commande n'est plus `pending` ; sinon `TemplatedEmail` avec le lien `FRONT_URL/orders/{id}`.
3. Crée `templates/emails/waitlist_offer.html.twig` dans le style de la confirmation.

**Vérification** : `docker compose exec php php bin/console lint:twig templates` est OK ; l'e-mail apparaît dans Mailpit avec l'heure limite dans le fuseau de l'événement.

### Exercice 12.7 — Les statistiques ⭐⭐

**Objectif** : le champ `waitlisted` dans le tableau de bord, toujours à jour.

**Consignes**
1. Ajoute `waitlisted` (en dernier) à `TicketTypeSales` et `SalesSummary`.
2. Ajoute la sous-requête corrélée dans `StatsQueries::ticketTypeSales()` et la somme dans `summary()`.
3. Fais reconnaître `WaitlistEntry` à `StatsCacheInvalidator`.
4. Corrige l'attendu de `StatsTest`.

**Vérification** : `bin/phpunit tests/Api/Stats` vert ; le `GET` des stats renvoie `waitlisted`.

### Exercice 12.8 — Les tests ⭐⭐⭐

**Objectif** : prouver R1 à R9.

**Consignes**
1. Crée `tests/Api/Waitlist/WaitlistTest.php` (étend `CheckoutTestCase`) : inscription OK, refus si places disponibles, double inscription 409, anonyme 401, règles de départ (403/204/422), « mes inscriptions », chaîne complète annulation → offre → e-mail, compteur des stats.
2. Crée `tests/Integration/Waitlist/WaitlistOfferTest.php` (horloge simulée) : une offre non payée passe au suivant ; personne ne double.

**Vérification** : `OK (113 tests, …)`.

### Exercice 12.9 — Le front ⭐⭐

**Objectif** : rendre la fonctionnalité utilisable.

**Consignes**
1. Crée `front/src/lib/waitlist.ts` (types, libellés, `idFromIri`).
2. Crée `front/src/components/WaitlistButton.tsx` et utilise-le dans `TicketPicker` à la place de « Épuisé ».
3. Ajoute l'onglet « Liste d'attente » dans `MyTickets.tsx`.
4. Ajoute `waitlisted` aux types de `front/src/lib/stats.ts` et affiche-le dans `EventDashboard.tsx`.

**Vérification** : `npm run build` sans erreur ; le parcours manuel de la section 13 fonctionne.

### Exercice 12.10 — CI verte et commit ⭐

**Objectif** : livrer comme en entreprise.

**Consignes**
1. Lance, dans le conteneur, exactement ce que lance la CI (`.github/workflows/ci.yml`) : `composer validate`, CS-Fixer en `--dry-run`, `lint:yaml`, `lint:twig`, `lint:container`, PHPStan, `doctrine:schema:validate`, PHPUnit ; puis `npm run build` dans `front/`.
2. Regroupe tes commits de travail en un commit propre et pousse la branche sur tes deux remotes (Module 9) ; ouvre une merge request.
3. Bonus : ajoute l'index unique partiel de la section 4.5 et vérifie que `doctrine:schema:validate` reste vert (sinon, retire-le et note pourquoi dans la description de la MR).

**Vérification** : les pipelines GitLab et GitHub sont verts.

## Corrigés

### Corrigé 12.1

`api/src/Enum/WaitlistStatus.php` :

```php
<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Life of a waitlist entry. What happens AFTER the offer (paid, expired...)
 * is the status of the order created for the customer, not stored twice here.
 */
enum WaitlistStatus: string
{
    /** In the queue, waiting for seats to be released. */
    case Waiting = 'waiting';
    /** Seats were held for the customer: a pending order was created for them. */
    case Offered = 'offered';
    /** The customer left the queue before being served. */
    case Left = 'left';
}
```

`api/src/Entity/WaitlistEntry.php` (fichier final, avec l'`#[ApiResource]` des exercices 12.2 et 12.3) :

```php
<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Doctrine\Extension\WaitlistOwnerExtension;
use App\Dto\Waitlist\JoinWaitlistRequest;
use App\Entity\Trait\TimestampableTrait;
use App\Enum\WaitlistStatus;
use App\Repository\WaitlistEntryRepository;
use App\State\Waitlist\JoinWaitlistProcessor;
use App\State\Waitlist\LeaveWaitlistProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;

/**
 * A customer queuing for a sold-out ticket type.
 *
 * When seats are released (expiry, cancellation, refund), the oldest waiting
 * entries are served first: a pending order is created FOR them, holding the
 * seats for a longer delay (OfferReleasedSeatsHandler). What happens next
 * (paid, expired...) is the order's status, not the entry's.
 */
#[ORM\Entity(repositoryClass: WaitlistEntryRepository::class)]
#[ORM\Table(name: 'waitlist_entries')]
#[ORM\Index(name: 'idx_waitlist_queue', columns: ['ticket_type_id', 'status', 'created_at'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/waitlist_entries',
            description: 'Inscrit le client connecté sur la liste d\'attente d\'un type de billet épuisé.',
            security: "is_granted('ROLE_USER')",
            input: JoinWaitlistRequest::class,
            processor: JoinWaitlistProcessor::class,
            name: 'waitlist_join',
        ),
        new GetCollection(
            uriTemplate: '/me/waitlist',
            description: 'Les inscriptions en liste d\'attente de l\'utilisateur connecté.',
            security: "is_granted('ROLE_USER')",
            // createdAt has second precision; UUID v7 ids are time-ordered too.
            order: ['createdAt' => 'DESC', 'id' => 'DESC'],
            name: WaitlistOwnerExtension::MY_ENTRIES,
        ),
        new Get(security: "is_granted('WAITLIST_VIEW', object)"),
        new Delete(
            description: 'Quitte la liste d\'attente, tant qu\'aucune place n\'a été proposée.',
            security: "is_granted('WAITLIST_LEAVE', object)",
            processor: LeaveWaitlistProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => ['waitlist:read']],
)]
class WaitlistEntry
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['waitlist:read'])]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $customer;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Groups(['waitlist:read'])]
    private TicketType $ticketType;

    /** Seats wanted, all or nothing (never more than the ticket type's maxPerOrder). */
    #[ORM\Column]
    #[Groups(['waitlist:read'])]
    private int $quantity;

    #[ORM\Column(length: 20, enumType: WaitlistStatus::class)]
    #[Groups(['waitlist:read'])]
    private WaitlistStatus $status = WaitlistStatus::Waiting;

    /** The order created for the customer when seats were offered. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[Groups(['waitlist:read'])]
    private ?Order $order = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups(['waitlist:read'])]
    private ?\DateTimeImmutable $offeredAt = null;

    public function __construct(User $customer, TicketType $ticketType, int $quantity)
    {
        $this->id = Uuid::v7();
        $this->customer = $customer;
        $this->ticketType = $ticketType;
        $this->quantity = $quantity;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCustomer(): User
    {
        return $this->customer;
    }

    public function getTicketType(): TicketType
    {
        return $this->ticketType;
    }

    public function getEvent(): Event
    {
        return $this->ticketType->getEvent() ?? throw new \LogicException('Ticket type without event.');
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function getStatus(): WaitlistStatus
    {
        return $this->status;
    }

    public function isWaiting(): bool
    {
        return WaitlistStatus::Waiting === $this->status;
    }

    public function getOrder(): ?Order
    {
        return $this->order;
    }

    public function getOfferedAt(): ?\DateTimeImmutable
    {
        return $this->offeredAt;
    }

    #[Groups(['waitlist:read'])]
    public function getJoinedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    #[Groups(['waitlist:read'])]
    public function getTicketTypeName(): string
    {
        return $this->ticketType->getName();
    }

    #[Groups(['waitlist:read'])]
    public function getEventTitle(): string
    {
        return $this->getEvent()->getTitle();
    }

    #[Groups(['waitlist:read'])]
    public function getEventSlug(): string
    {
        return $this->getEvent()->getSlug();
    }

    /** Seats are now held for the customer by $order. */
    public function offer(Order $order, \DateTimeImmutable $now): void
    {
        if (!$this->isWaiting()) {
            throw new \LogicException(\sprintf('Waitlist entry %s is not waiting any more.', $this->id));
        }

        $this->status = WaitlistStatus::Offered;
        $this->order = $order;
        $this->offeredAt = $now;
    }

    public function leave(): void
    {
        $this->status = WaitlistStatus::Left;
    }
}
```

`api/src/Repository/WaitlistEntryRepository.php` :

```php
<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\WaitlistEntry;
use App\Enum\WaitlistStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<WaitlistEntry>
 */
class WaitlistEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WaitlistEntry::class);
    }

    /** Is the customer already queuing for this ticket type? (one entry at a time) */
    public function isWaiting(User $customer, TicketType $ticketType): bool
    {
        return null !== $this->createQueryBuilder('w')
            ->select('w.id')
            ->where('w.customer = :customer AND w.ticketType = :ticketType')
            ->andWhere('w.status = :status')
            ->setParameter('customer', $customer)
            ->setParameter('ticketType', $ticketType)
            ->setParameter('status', WaitlistStatus::Waiting)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The queue, first come first served. createdAt has second precision:
     * UUID v7 ids (time-ordered) break the ties.
     *
     * @return list<WaitlistEntry>
     */
    public function findNextWaiting(TicketType $ticketType, int $limit): array
    {
        /** @var list<WaitlistEntry> $entries */
        $entries = $this->createQueryBuilder('w')
            ->addSelect('c')
            ->join('w.customer', 'c')
            ->where('w.ticketType = :ticketType AND w.status = :status')
            ->setParameter('ticketType', $ticketType)
            ->setParameter('status', WaitlistStatus::Waiting)
            ->orderBy('w.createdAt', 'ASC')
            ->addOrderBy('w.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $entries;
    }
}
```

Génération et relecture de la migration :

```bash
docker compose exec php php bin/console make:migration
```

Ouvre le fichier créé dans `api/migrations/`. Les noms `IDX_…` / `FK_…` générés par Doctrine sont des hachages : **garde ceux de ton fichier**, ceux ci-dessous sont indicatifs. Tu ajoutes la description et la contrainte `CHECK` :

```php
public function getDescription(): string
{
    return 'Waitlist on sold-out ticket types (waitlist_entries).';
}

public function up(Schema $schema): void
{
    $this->addSql('CREATE TABLE waitlist_entries (id UUID NOT NULL, quantity INT NOT NULL, status VARCHAR(20) NOT NULL, offered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, customer_id UUID NOT NULL, ticket_type_id UUID NOT NULL, order_id UUID DEFAULT NULL, PRIMARY KEY (id))');
    $this->addSql('CREATE INDEX IDX_xxx_customer ON waitlist_entries (customer_id)');
    $this->addSql('CREATE INDEX IDX_xxx_ticket_type ON waitlist_entries (ticket_type_id)');
    $this->addSql('CREATE INDEX IDX_xxx_order ON waitlist_entries (order_id)');
    $this->addSql('CREATE INDEX idx_waitlist_queue ON waitlist_entries (ticket_type_id, status, created_at)');
    $this->addSql('ALTER TABLE waitlist_entries ADD CONSTRAINT FK_xxx_customer FOREIGN KEY (customer_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE');
    $this->addSql('ALTER TABLE waitlist_entries ADD CONSTRAINT FK_xxx_ticket_type FOREIGN KEY (ticket_type_id) REFERENCES ticket_types (id) ON DELETE CASCADE NOT DEFERRABLE');
    $this->addSql('ALTER TABLE waitlist_entries ADD CONSTRAINT FK_xxx_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE SET NULL NOT DEFERRABLE');

    // Business invariant also enforced by the database (Doctrine does not manage CHECK constraints).
    $this->addSql('ALTER TABLE waitlist_entries ADD CONSTRAINT chk_waitlist_entries_quantity CHECK (quantity BETWEEN 1 AND 20)');
}

public function down(Schema $schema): void
{
    $this->addSql('DROP TABLE waitlist_entries');
}
```

Application et vérification :

```bash
docker compose exec php php bin/console doctrine:migrations:migrate -n
docker compose exec -e APP_ENV=test php php bin/console doctrine:migrations:migrate -n
docker compose exec php php bin/console doctrine:schema:validate
```

Résultat attendu :

```text
 [OK] The mapping files are correct.
 [OK] The database schema is in sync with the mapping files.
```

Si tu vois `SQLSTATE[42P07]: Duplicate table`, tu as appliqué deux migrations qui créent la table (une générée deux fois) : supprime le doublon avant de migrer.

### Corrigé 12.2

`api/src/Dto/Waitlist/JoinWaitlistRequest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Dto\Waitlist;

use App\Entity\TicketType;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/waitlist_entries: which ticket type, how many seats.
 * Customer, status and dates are decided server-side.
 */
final class JoinWaitlistRequest
{
    /** Sent as an IRI ("/api/ticket_types/0193…"). */
    #[Assert\NotNull(message: 'Type de billet inconnu.')]
    public ?TicketType $ticketType = null;

    #[Assert\Range(min: 1, max: 20)]
    public int $quantity = 1;
}
```

`api/src/State/Waitlist/JoinWaitlistProcessor.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Waitlist;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Checkout\CheckoutViolation;
use App\Dto\Waitlist\JoinWaitlistRequest;
use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\WaitlistEntry;
use App\Repository\WaitlistEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Lock\LockFactory;

/**
 * POST /api/waitlist_entries.
 *
 * Only for a ticket type on sale AND sold out: if seats remain, the customer
 * simply buys them. A per-customer lock (same as checkout) makes the
 * "already queuing?" check and the insert atomic: a double click cannot
 * create two entries.
 *
 * @implements ProcessorInterface<JoinWaitlistRequest, WaitlistEntry>
 */
final readonly class JoinWaitlistProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private WaitlistEntryRepository $entries,
        private LockFactory $lockFactory,
        private Security $security,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): WaitlistEntry
    {
        $customer = $this->security->getUser();
        \assert($customer instanceof User);
        $ticketType = $data->ticketType;
        \assert($ticketType instanceof TicketType);

        if (!$ticketType->isOnSale($this->clock->now())) {
            throw CheckoutViolation::at('ticketType', \sprintf('« %s » n\'est pas en vente actuellement.', $ticketType->getName()));
        }
        if (!$ticketType->isSoldOut()) {
            throw CheckoutViolation::at('ticketType', \sprintf('Il reste des places en « %s » : réservez-les directement.', $ticketType->getName()));
        }
        if ($data->quantity > $ticketType->getMaxPerOrder()) {
            throw CheckoutViolation::at('quantity', \sprintf('Maximum %d billet(s) « %s » par commande.', $ticketType->getMaxPerOrder(), $ticketType->getName()));
        }

        $lock = $this->lockFactory->createLock('waitlist.'.$customer->getId()->toRfc4122(), ttl: 30);
        if (!$lock->acquire()) { // non-blocking: a double click gets a 409 at once
            throw new ConflictHttpException('Une inscription est déjà en cours pour ce compte.');
        }

        try {
            if ($this->entries->isWaiting($customer, $ticketType)) {
                throw new ConflictHttpException('Vous êtes déjà sur la liste d\'attente de ce billet.');
            }

            $entry = new WaitlistEntry($customer, $ticketType, $data->quantity);
            $this->entityManager->persist($entry);
            $this->entityManager->flush();

            return $entry;
        } finally {
            $lock->release();
        }
    }
}
```

Vérification rapide en ligne de commande (remplace le jeton et l'identifiant) :

```bash
curl -s -X POST http://localhost:8000/api/waitlist_entries \
  -H "Authorization: Bearer <jwt>" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"ticketType": "/api/ticket_types/<id>", "quantity": 2}'
```

Résultat attendu (extrait) :

```json
{"id": "0193…", "ticketType": "/api/ticket_types/…", "quantity": 2, "status": "waiting", "joinedAt": "…", "ticketTypeName": "Fosse", "eventTitle": "…", "eventSlug": "…"}
```

### Corrigé 12.3

`api/src/Doctrine/Extension/WaitlistOwnerExtension.php` :

```php
<?php

declare(strict_types=1);

namespace App\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\WaitlistEntry;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * GET /api/me/waitlist: the connected user's entries only — even for an
 * admin, "me" means me.
 */
final readonly class WaitlistOwnerExtension implements QueryCollectionExtensionInterface
{
    public const string MY_ENTRIES = 'me_waitlist';

    public function __construct(
        private Security $security,
    ) {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (WaitlistEntry::class !== $resourceClass || self::MY_ENTRIES !== $operation?->getName()) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $customer = $queryNameGenerator->generateParameterName('customer');

        $queryBuilder
            ->andWhere(\sprintf('%s.customer = :%s', $alias, $customer))
            ->setParameter($customer, $this->security->getUser());
    }
}
```

`api/src/Security/Voter/WaitlistVoter.php` :

```php
<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\User;
use App\Entity\WaitlistEntry;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 *  - WAITLIST_VIEW   the customer, the event's organizer (customer service), an admin
 *  - WAITLIST_LEAVE  the customer only.
 *
 * Whether the entry can still be left (status) is the processor's business:
 * a refused leave is a 422, not a 403.
 *
 * @extends Voter<string, WaitlistEntry>
 */
final class WaitlistVoter extends Voter
{
    public const string VIEW = 'WAITLIST_VIEW';
    public const string LEAVE = 'WAITLIST_LEAVE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::LEAVE], true) && $subject instanceof WaitlistEntry;
    }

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
            self::LEAVE => $isCustomer,
            default => false,
        };
    }
}
```

`api/src/State/Waitlist/LeaveWaitlistProcessor.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Waitlist;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Checkout\CheckoutViolation;
use App\Entity\WaitlistEntry;
use Doctrine\ORM\EntityManagerInterface;

/**
 * DELETE /api/waitlist_entries/{id}: the entry is kept (history) but marked
 * "left". Once seats were offered, the customer cancels the ORDER instead,
 * which hands the seats to the next one in line.
 *
 * @implements ProcessorInterface<WaitlistEntry, null>
 */
final readonly class LeaveWaitlistProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        \assert($data instanceof WaitlistEntry);

        if (!$data->isWaiting()) {
            throw CheckoutViolation::at('status', 'Une place vous a déjà été proposée : annulez la commande pour la libérer.');
        }

        $data->leave();
        $this->entityManager->flush();

        return null;
    }
}
```

Vérification :

```bash
docker compose exec php php bin/console debug:router | grep -i waitlist
```

Résultat attendu (4 routes, noms abrégés) :

```text
  _api_/waitlist_entries_post          POST     /api/waitlist_entries
  _api_/me/waitlist_get_collection     GET      /api/me/waitlist
  _api_/waitlist_entries/{id}{._format}_get     GET     /api/waitlist_entries/{id}.{_format}
  _api_/waitlist_entries/{id}{._format}_delete  DELETE  /api/waitlist_entries/{id}.{_format}
```

Les noms exacts dépendent d'API Platform (et de l'attribut `name:`) ; ce qui compte, ce sont les quatre chemins.

### Corrigé 12.4

`api/src/Message/OfferReleasedSeats.php` :

```php
<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/**
 * Seats of this ticket type went back on sale: offer them to the waitlist
 * (OfferReleasedSeatsHandler). Queued by ReleaseHeldSeatsListener.
 */
final readonly class OfferReleasedSeats
{
    public function __construct(
        public Uuid $ticketTypeId,
    ) {
    }
}
```

`api/src/EventListener/ReleaseHeldSeatsListener.php` (fichier complet après modification) :

```php
<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Order;
use App\Message\OfferReleasedSeats;
use App\Repository\PromoCodeRepository;
use App\Repository\TicketTypeRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Workflow\Attribute\AsTransitionListener;
use Symfony\Component\Workflow\Event\TransitionEvent;

/**
 * An order leaving the "holding seats" states gives its seats and its promo
 * code use back. Runs inside OrderLifecycle's transaction: if the flush
 * fails, the release is rolled back too.
 *
 * The waitlist gets the released seats first: one OfferReleasedSeats per
 * ticket type, queued in this same transaction (Doctrine transport), so no
 * offer is ever made for a release that was rolled back.
 */
final readonly class ReleaseHeldSeatsListener
{
    public function __construct(
        private TicketTypeRepository $ticketTypes,
        private PromoCodeRepository $promoCodes,
        private MessageBusInterface $bus,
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

        /** @var array<string, Uuid> $released */
        $released = [];
        foreach ($order->getItems() as $item) {
            $ticketType = $item->getTicketType();
            $this->ticketTypes->release($ticketType, $item->getQuantity());
            foreach ($item->getTickets() as $ticket) {
                $ticket->cancel();
            }
            $released[$ticketType->getId()->toRfc4122()] = $ticketType->getId();
        }

        if (null !== $order->getPromoCode()) {
            $this->promoCodes->release($order->getPromoCode());
        }

        foreach ($released as $ticketTypeId) {
            $this->bus->dispatch(new OfferReleasedSeats($ticketTypeId));
        }
    }
}
```

`api/config/packages/messenger.yaml`, section `routing` :

```yaml
        routing:
            Symfony\Component\Mailer\Messenger\SendEmailMessage: async
            App\Message\ProcessPaymentEvent: async
            App\Message\RefundPayment: async
            App\Message\CancelCheckoutSession: async
            App\Message\SettleCancelledEvent: async
            App\Message\SendOrderConfirmation: async
            # Waitlist: offer released seats, then e-mail the customer served.
            App\Message\OfferReleasedSeats: async
            App\Message\SendWaitlistOffer: async
```

Le message `SendWaitlistOffer` n'existe qu'à l'étape 6 : Messenger accepte une classe de routage inexistante au démarrage, mais `lint:container` ou PHPStan peuvent s'en plaindre ; si c'est le cas, ajoute cette ligne à l'étape 6.

`api/tests/Api/Payment/PaymentTest.php`, test `testPaymentArrivingAfterCancellationIsRefunded` (ajoute `use App\Message\OfferReleasedSeats;`) :

```php
self::assertSame([CancelCheckoutSession::class, OfferReleasedSeats::class], self::runWorker(), 'the payment page is closed, the seat offered to the waitlist');
```

Si PHPUnit montre l'ordre inverse, inverse les deux classes : l'ordre suit celui de l'enregistrement des listeners de la transition `cancel` (`PaymentFollowUpListener::closeCheckout` et `ReleaseHeldSeatsListener`).

### Corrigé 12.5

`api/src/Checkout/OrderPlacer.php` — seules la signature de `place()` et la ligne de création de la commande changent :

```php
    /**
     * @param int|null $holdMinutes how long the seats are held; null = app.order_hold_minutes
     *                              (the waitlist gives its customers longer, see OfferReleasedSeatsHandler)
     */
    public function place(User $customer, CreateOrderRequest $request, ?int $holdMinutes = null): Order
    {
        // ... inchangé ...

            $order = new Order($customer, $event, $this->references->generate(), $now->modify(\sprintf('+%d minutes', $holdMinutes ?? $this->holdMinutes)));

        // ... inchangé ...
    }
```

`api/config/services.yaml` :

```yaml
parameters:
    # How long a pending order holds its seats before they go back on sale.
    app.order_hold_minutes: '%env(int:ORDER_HOLD_MINUTES)%'
    # How long seats offered to a waitlist customer stay reserved for them.
    app.waitlist_offer_minutes: '%env(int:WAITLIST_OFFER_MINUTES)%'
```

`api/.env`, sous `ORDER_HOLD_MINUTES=15` :

```ini
WAITLIST_OFFER_MINUTES=60
```

`api/src/MessageHandler/OfferReleasedSeatsHandler.php` :

```php
<?php

declare(strict_types=1);

namespace App\MessageHandler;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Checkout\OrderPlacer;
use App\Dto\Order\CreateOrderRequest;
use App\Dto\Order\OrderLine;
use App\Entity\TicketType;
use App\Entity\WaitlistEntry;
use App\Message\OfferReleasedSeats;
use App\Message\SendWaitlistOffer;
use App\Repository\WaitlistEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Seats of a ticket type came back (order expired, cancelled, refunded):
 * they are offered to the waitlist, oldest entry first.
 *
 * "Offered" = a pending order is created FOR the customer (same OrderPlacer
 * as a regular checkout: atomic seat reservation, no oversell), holding the
 * seats for app.waitlist_offer_minutes. If they do not pay, the order
 * expires like any other, ReleaseHeldSeatsListener queues a new
 * OfferReleasedSeats and the next customer in line is served.
 *
 * Strict first come, first served: if the first entry wants 3 seats and 2
 * are free, nobody behind it jumps the queue (no starvation of big requests).
 * A lock per ticket type serializes two workers handling the same releases.
 */
#[AsMessageHandler]
final readonly class OfferReleasedSeatsHandler
{
    private const int BATCH_SIZE = 50;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private WaitlistEntryRepository $entries,
        private OrderPlacer $orderPlacer,
        private LockFactory $lockFactory,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire('%app.waitlist_offer_minutes%')]
        private int $offerMinutes,
    ) {
    }

    /** @return int number of offers made */
    public function __invoke(OfferReleasedSeats $message): int
    {
        $lock = $this->lockFactory->createLock('waitlist-offer.'.$message->ticketTypeId->toRfc4122(), ttl: 60);
        $lock->acquire(true); // blocking: the other worker is about to finish

        try {
            return $this->offer($message->ticketTypeId);
        } finally {
            $lock->release();
            // Long-running worker: do not let the identity map grow forever.
            $this->entityManager->clear();
        }
    }

    private function offer(Uuid $ticketTypeId): int
    {
        $ticketType = $this->entityManager->find(TicketType::class, $ticketTypeId);
        if (null === $ticketType || !$ticketType->isOnSale($this->clock->now())) {
            return 0; // deleted, event cancelled or started: nothing to offer
        }

        $offered = 0;
        foreach ($this->entries->findNextWaiting($ticketType, self::BATCH_SIZE) as $entry) {
            if ($ticketType->getRemaining() < $entry->getQuantity()) {
                break; // first come, first served: nobody jumps the queue
            }

            // Order + entry update + e-mail message: all or nothing.
            // place() opens its own transaction, nested here (savepoint).
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();
            try {
                $order = $this->orderPlacer->place($entry->getCustomer(), self::cartFor($entry), $this->offerMinutes);
                $entry->offer($order, $this->clock->now());
                $this->entityManager->flush();
                $this->bus->dispatch(new SendWaitlistOffer($entry->getId()));
                $connection->commit();
                ++$offered;
            } catch (ConflictHttpException) {
                // Already has a pending order for this event: keeps their place, next one.
                $connection->rollBack();
            } catch (ValidationException) {
                // Seats taken meanwhile by a regular buyer, or no longer on sale.
                $connection->rollBack();
                break;
            } catch (\Throwable $e) {
                $connection->rollBack();

                throw $e; // Messenger retries the whole message
            }
        }

        if ($offered > 0) {
            $this->logger->info('{count} waitlist offer(s) made for ticket type {id}.', ['count' => $offered, 'id' => $ticketTypeId]);
        }

        return $offered;
    }

    private static function cartFor(WaitlistEntry $entry): CreateOrderRequest
    {
        $line = new OrderLine();
        $line->ticketType = $entry->getTicketType();
        $line->quantity = $entry->getQuantity();

        $cart = new CreateOrderRequest();
        $cart->items = [$line];

        return $cart;
    }
}
```

> [!NOTE]
> Après un `rollBack()`, l'EntityManager peut contenir des objets dont l'état ne correspond plus à la base (par exemple un `TicketType` rafraîchi par `reserve()`). Ici le cas ne pose pas problème : `reserve()` rafraîchit toujours le billet avant de répondre, et l'on s'arrête (`break`) sur l'échec de réservation. Si tu complexifies la boucle, pense à `refresh()` le billet après un rollback.

### Corrigé 12.6

`api/src/Message/SendWaitlistOffer.php` :

```php
<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/** E-mail a waitlist customer: seats are held for them, pay before the deadline. */
final readonly class SendWaitlistOffer
{
    public function __construct(
        public Uuid $entryId,
    ) {
    }
}
```

`api/src/MessageHandler/SendWaitlistOfferHandler.php` :

```php
<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\WaitlistEntry;
use App\Message\SendWaitlistOffer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

/**
 * Runs in the worker, after the offer was committed. The order may have
 * changed since: free tickets are already paid (the tickets e-mail is
 * enough), a cancelled or expired offer needs no e-mail.
 */
#[AsMessageHandler]
final readonly class SendWaitlistOfferHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MailerInterface $mailer,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
        #[Autowire('%env(FRONT_URL)%')]
        private string $frontUrl,
    ) {
    }

    public function __invoke(SendWaitlistOffer $message): void
    {
        $order = $this->entityManager->find(WaitlistEntry::class, $message->entryId)?->getOrder();
        if (null === $order || !$order->isPending()) {
            return;
        }

        $customer = $order->getCustomer();
        $email = (new TemplatedEmail())
            ->from(Address::create($this->from))
            ->to(new Address($customer->getEmail(), $customer->getFullName()))
            ->subject(\sprintf('Une place s\'est libérée — %s', $order->getEvent()->getTitle()))
            ->htmlTemplate('emails/waitlist_offer.html.twig')
            ->context([
                'order' => $order,
                'event' => $order->getEvent(),
                'payUrl' => rtrim($this->frontUrl, '/').'/orders/'.$order->getId()->toRfc4122(),
            ]);

        $this->mailer->send($email);
    }
}
```

`api/templates/emails/waitlist_offer.html.twig` :

```twig
{# Sent by App\MessageHandler\SendWaitlistOfferHandler. CSS is inlined: mail clients drop <style>. #}
{% apply inline_css %}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <style>
        body { margin: 0; background: #f5f5f4; font-family: Arial, sans-serif; color: #1c1917; }
        .wrap { max-width: 560px; margin: 0 auto; padding: 24px 16px; }
        .brand { color: #ea580c; font-weight: bold; letter-spacing: 2px; }
        .card { background: #ffffff; border-radius: 10px; padding: 24px; margin-top: 12px; }
        h1 { font-size: 22px; margin: 0 0 8px; }
        .muted { color: #78716c; font-size: 13px; }
        .deadline { background: #fff7ed; border-radius: 8px; padding: 12px; margin: 16px 0; }
        .button { display: inline-block; background: #ea580c; color: #ffffff; padding: 12px 20px; border-radius: 8px; text-decoration: none; font-weight: bold; }
    </style>
</head>
<body>
<div class="wrap">
    <div class="brand">FETY</div>
    <div class="card">
        <h1>Une place s'est libérée, {{ order.customer.firstName }} !</h1>
        <p>
            <strong>{{ event.title }}</strong><br>
            {{ event.startsAt|date('d/m/Y \\à H\\hi', event.timezone) }}{% if event.venue %} · {{ event.venue.name }}, {{ event.venue.city }}{% endif %}
        </p>
        <p>
            {% for item in order.items %}{{ item.quantity }} × {{ item.label }}{% if not loop.last %}, {% endif %}{% endfor %}
            — {{ (order.totalCents / 100)|number_format(2, ',', ' ') }} {{ order.currency }}
        </p>
        <div class="deadline">
            Ces places vous sont réservées jusqu'au
            <strong>{{ order.expiresAt|date('d/m/Y \\à H\\hi', event.timezone) }}</strong>.
            Passé ce délai, elles seront proposées à la personne suivante.
        </div>
        <p><a class="button" href="{{ payUrl }}">Payer mes billets</a></p>
        <p class="muted">Commande {{ order.reference }}. Vous n'en voulez plus ? Annulez-la depuis la même page : la place ira à quelqu'un d'autre.</p>
    </div>
</div>
</body>
</html>
{% endapply %}
```

Pour vérifier à la main : lance le worker (`docker compose exec php php bin/console messenger:consume async -vv`), annule une commande d'un billet épuisé ayant un inscrit, puis ouvre Mailpit.

Résultat attendu dans la sortie du worker (extrait) :

```text
[OK] Consuming messages from transport "async".
 INFO  [messenger] Received message App\Message\OfferReleasedSeats
 INFO  [messenger] Message App\Message\OfferReleasedSeats handled by App\MessageHandler\OfferReleasedSeatsHandler::__invoke
 INFO  [messenger] Received message App\Message\SendWaitlistOffer
```

### Corrigé 12.7

`api/src/Stats/TicketTypeSales.php` :

```php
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
        /** Seats requested by customers still on the waitlist. */
        public int $waitlisted,
    ) {
    }
}
```

`api/src/Stats/SalesSummary.php` — ajoute en dernier paramètre :

```php
        public int $averageOrderCents,
        /** Seats requested by customers still on the waitlist (all ticket types). */
        public int $waitlisted,
    ) {
```

`api/src/Stats/StatsQueries.php` — `ticketTypeSales()` :

```php
    private function ticketTypeSales(string $eventId): array
    {
        $paid = self::PAID;
        $pending = self::PENDING;
        $waiting = WaitlistStatus::Waiting->value;

        // The waitlist is a correlated subquery, NOT a second LEFT JOIN:
        // joining order_items AND waitlist_entries would multiply the rows
        // (cartesian product) and every SUM would be wrong.
        $rows = $this->db->fetchAllAssociative(
            "SELECT tt.id, tt.name, tt.price_cents, tt.quota,
                    COALESCE(SUM(oi.quantity) FILTER (WHERE o.status = '{$paid}'), 0) AS sold,
                    COALESCE(SUM(oi.quantity) FILTER (WHERE o.status = '{$pending}'), 0) AS held,
                    COALESCE(SUM(oi.quantity * oi.unit_price_cents) FILTER (WHERE o.status = '{$paid}'), 0) AS revenue_cents,
                    (SELECT COALESCE(SUM(w.quantity), 0) FROM waitlist_entries w
                      WHERE w.ticket_type_id = tt.id AND w.status = '{$waiting}') AS waitlisted
             FROM ticket_types tt
             LEFT JOIN order_items oi ON oi.ticket_type_id = tt.id
             LEFT JOIN orders o ON o.id = oi.order_id
             WHERE tt.event_id = :event
             GROUP BY tt.id
             ORDER BY tt.position, tt.name",
            ['event' => $eventId],
        );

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
                waitlisted: (int) $row['waitlisted'],
            );
        }, $rows);
    }
```

(Ajoute `use App\Enum\WaitlistStatus;` en tête du fichier.)

Dans `summary()` :

```php
        $capacity = $sold = $held = $waitlisted = 0;
        foreach ($ticketTypes as $ticketType) {
            $capacity += $ticketType->quota;
            $sold += $ticketType->sold;
            $held += $ticketType->held;
            $waitlisted += $ticketType->waitlisted;
        }

        // ... inchangé ...

        return new SalesSummary(
            // ... arguments inchangés ...
            averageOrderCents: $orders[self::PAID] > 0 ? intdiv($net, $orders[self::PAID]) : 0,
            waitlisted: $waitlisted,
        );
```

`api/src/Stats/StatsCacheInvalidator.php` — méthode `track()` (et `use App\Entity\WaitlistEntry;`) :

```php
        $event = match (true) {
            $entity instanceof Order => $entity->getEvent(),
            $entity instanceof TicketType => $entity->getEvent(),
            $entity instanceof WaitlistEntry => $entity->getEvent(),
            $entity instanceof Event => $entity,
            default => null,
        };
```

Complète aussi le point 1 du commentaire de classe : « every persisted/updated/removed Order, TicketType, WaitlistEntry or Event… ».

`api/tests/Api/Stats/StatsTest.php`, attendu du résumé :

```php
            'discountCents' => 0,
            'averageOrderCents' => 3750,
            'waitlisted' => 0,
        ], $sales['summary']);
```

### Corrigé 12.8

`api/tests/Api/Waitlist/WaitlistTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Api\Waitlist;

use App\Entity\TicketType;
use App\Factory\UserFactory;
use App\Message\OfferReleasedSeats;
use App\Message\SendWaitlistOffer;
use App\Tests\Api\Checkout\CheckoutTestCase;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mime\Email;

final class WaitlistTest extends CheckoutTestCase
{
    public function testCustomerJoinsTheWaitlistOfASoldOutTicketType(): void
    {
        $ticketType = $this->soldOut(quota: 2);

        $entry = static::clientAs(UserFactory::createOne())
            ->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 2)])
            ->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame('waiting', $entry['status']);
        self::assertSame(2, $entry['quantity']);
        self::assertSame($ticketType->getName(), $entry['ticketTypeName']);
        self::assertSame(self::eventOf($ticketType)->getTitle(), $entry['eventTitle']);
        self::assertNull($entry['order'] ?? null);
    }

    public function testJoiningIsRefusedWhileSeatsRemain(): void
    {
        $ticketType = self::onSale(['quota' => 10]);

        static::clientAs(UserFactory::createOne())->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 1)]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'ticketType']]]);
        self::assertSame(0, (int) self::dbValue('SELECT COUNT(*) FROM waitlist_entries'));
    }

    public function testJoiningTwiceIsAConflict(): void
    {
        $ticketType = $this->soldOut(quota: 1);
        $client = static::clientAs(UserFactory::createOne());

        $client->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 1)]);
        self::assertResponseStatusCodeSame(201);
        $client->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 1)]);
        self::assertResponseStatusCodeSame(409);

        // Too many seats for one order is a 422 on "quantity".
        static::clientAs(UserFactory::createOne())->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 11)]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAnonymousCannotJoin(): void
    {
        $ticketType = $this->soldOut(quota: 1);

        static::client()->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 1)]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testOnlyTheCustomerLeavesAndOnlyWhileWaiting(): void
    {
        $ticketType = $this->soldOut(quota: 1);
        $customer = UserFactory::createOne();
        $entry = static::clientAs($customer)->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 1)])->toArray();
        $url = '/api/waitlist_entries/'.$entry['id'];

        static::clientAs(UserFactory::createOne())->request('DELETE', $url);
        self::assertResponseStatusCodeSame(403);

        static::clientAs(self::organizerOf($ticketType))->request('GET', $url);
        self::assertResponseIsSuccessful();

        $client = static::clientAs($customer);
        $client->request('DELETE', $url);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('left', self::dbValue('SELECT status FROM waitlist_entries'), 'kept for history');

        $client->request('DELETE', $url);
        self::assertResponseStatusCodeSame(422);
    }

    public function testMyWaitlistListsOnlyMine(): void
    {
        $ticketType = $this->soldOut(quota: 1);
        static::clientAs(UserFactory::createOne())->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 1)]);
        $client = static::clientAs(UserFactory::createOne());
        $mine = $client->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 2)])->toArray();

        $list = $client->request('GET', '/api/me/waitlist')->toArray();

        self::assertResponseIsSuccessful();
        self::assertSame([$mine['id']], array_column($list, 'id'));
    }

    public function testReleasedSeatsAreOfferedToTheFirstInLineByEmail(): void
    {
        $ticketType = self::onSale(['quota' => 2]);
        $buyer = UserFactory::createOne();
        $first = UserFactory::createOne(['firstName' => 'Hery', 'email' => 'hery@example.com']);
        $second = UserFactory::createOne();

        $order = static::clientAs($buyer)->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 2]])])->toArray();
        static::clientAs($first)->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 2)]);
        self::assertResponseStatusCodeSame(201);
        usleep(1000);
        static::clientAs($second)->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 1)]);
        self::assertResponseStatusCodeSame(201);

        static::clientAs($buyer)->request('POST', '/api/orders/'.$order['id'].'/cancel');
        self::assertResponseIsSuccessful();
        self::assertSame([OfferReleasedSeats::class, SendWaitlistOffer::class, SendEmailMessage::class], self::runWorker());

        self::assertSame(2, self::sold($ticketType), 'the seats are held again, for the first in line');
        self::assertSame('offered,waiting', self::dbValue("SELECT string_agg(status, ',' ORDER BY created_at, id) FROM waitlist_entries"));

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        \assert($email instanceof Email);
        self::assertEmailAddressContains($email, 'To', 'hery@example.com');
        self::assertEmailHtmlBodyContains($email, 'Une place s\'est libérée, Hery');

        $offers = static::clientAs($first)->request('GET', '/api/me/orders')->toArray();
        self::assertCount(1, $offers);
        self::assertSame('pending', $offers[0]['status']);
        $holdSeconds = (new \DateTimeImmutable($offers[0]['expiresAt']))->getTimestamp() - time();
        self::assertEqualsWithDelta(60 * 60, $holdSeconds, 10, 'held 60 minutes for a waitlist customer');
    }

    public function testDashboardCountsTheSeatsRequested(): void
    {
        $ticketType = $this->soldOut(quota: 1);
        static::clientAs(UserFactory::createOne())->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 2)]);
        static::clientAs(UserFactory::createOne())->request('POST', '/api/waitlist_entries', ['json' => self::join($ticketType, 1)]);

        $stats = static::clientAs(self::organizerOf($ticketType))
            ->request('GET', '/api/organizer/events/'.self::eventOf($ticketType)->getId().'/stats')
            ->toArray();

        self::assertResponseIsSuccessful();
        self::assertSame(3, $stats['sales']['summary']['waitlisted']);
        self::assertSame(3, $stats['sales']['ticketTypes'][0]['waitlisted']);
    }

    /** A ticket type on sale whose every seat is held by another customer's pending order. */
    private function soldOut(int $quota): TicketType
    {
        $ticketType = self::onSale(['quota' => $quota]);
        static::clientAs(UserFactory::createOne())->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, $quota]])]);
        self::assertResponseStatusCodeSame(201);

        return $ticketType;
    }

    /**
     * @return array{ticketType: string, quantity: int}
     */
    private static function join(TicketType $ticketType, int $quantity): array
    {
        return ['ticketType' => '/api/ticket_types/'.$ticketType->getId(), 'quantity' => $quantity];
    }
}
```

`api/tests/Integration/Waitlist/WaitlistOfferTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration\Waitlist;

use App\Checkout\OrderPlacer;
use App\Dto\Order\CreateOrderRequest;
use App\Dto\Order\OrderLine;
use App\Entity\Order;
use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\WaitlistEntry;
use App\Enum\OrderStatus;
use App\Enum\WaitlistStatus;
use App\Factory\EventFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;
use App\Message\ExpirePendingOrders;
use App\Message\OfferReleasedSeats;
use App\MessageHandler\ExpirePendingOrdersHandler;
use App\MessageHandler\OfferReleasedSeatsHandler;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class WaitlistOfferTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use ResetDatabase;

    public function testAnUnpaidOfferExpiresAndGoesToTheNextInLine(): void
    {
        $clock = self::mockTime('2026-12-01 10:00:00');
        $ticketType = $this->ticketTypeOnSale(quota: 1);
        $this->place(UserFactory::createOne(), $ticketType, 1);
        $first = $this->join(UserFactory::createOne(), $ticketType, 1);
        $second = $this->join(UserFactory::createOne(), $ticketType, 1);

        // The buyer does not pay: 16 minutes later the expiry job releases the seat...
        $clock->sleep(16 * 60);
        self::assertSame(1, $this->expireJob());
        self::assertSame([OfferReleasedSeats::class], $this->queued());

        // ...and the worker holds it for the first in line, 60 minutes.
        self::assertSame(1, $this->offerJob($ticketType));
        $offer = $this->reload($first)->getOrder();
        self::assertInstanceOf(Order::class, $offer);
        self::assertSame(OrderStatus::Pending, $offer->getStatus());
        self::assertEquals($clock->now()->modify('+60 minutes'), $offer->getExpiresAt());
        self::assertSame(WaitlistStatus::Waiting, $this->reload($second)->getStatus());
        self::assertSame(1, $this->sold($ticketType));

        // The first customer does not pay either: the seat goes to the next one.
        $clock->sleep(61 * 60);
        self::assertSame(1, $this->expireJob());
        self::assertSame(1, $this->offerJob($ticketType));
        self::assertSame(WaitlistStatus::Offered, $this->reload($second)->getStatus());
        self::assertSame(OrderStatus::Expired, $this->reload($first)->getOrder()?->getStatus());
        self::assertSame(1, $this->sold($ticketType), 'never oversold');
    }

    public function testNobodyJumpsTheQueue(): void
    {
        $clock = self::mockTime('2026-12-01 10:00:00');
        $ticketType = $this->ticketTypeOnSale(quota: 3);
        $this->place(UserFactory::createOne(), $ticketType, 1); // will expire
        $clock->sleep(10 * 60);
        $this->place(UserFactory::createOne(), $ticketType, 2); // still pending
        $big = $this->join(UserFactory::createOne(), $ticketType, 2);
        $small = $this->join(UserFactory::createOne(), $ticketType, 1);

        $clock->sleep(6 * 60);
        self::assertSame(1, $this->expireJob()); // 1 seat free, the first in line wants 2

        self::assertSame(0, $this->offerJob($ticketType));
        self::assertSame(WaitlistStatus::Waiting, $this->reload($big)->getStatus());
        self::assertSame(WaitlistStatus::Waiting, $this->reload($small)->getStatus(), 'waits behind the first one');
    }

    private function ticketTypeOnSale(int $quota): TicketType
    {
        return TicketTypeFactory::createOne([
            'event' => EventFactory::new()->published()->with([
                'startsAt' => new \DateTimeImmutable('2026-12-20 20:00'),
                'endsAt' => new \DateTimeImmutable('2026-12-20 23:00'),
            ]),
            'quota' => $quota,
        ]);
    }

    private function place(User $customer, TicketType $ticketType, int $quantity): Order
    {
        $line = new OrderLine();
        $line->ticketType = $ticketType;
        $line->quantity = $quantity;
        $request = new CreateOrderRequest();
        $request->items = [$line];

        return self::getContainer()->get(OrderPlacer::class)->place($customer, $request);
    }

    private function join(User $customer, TicketType $ticketType, int $quantity): WaitlistEntry
    {
        $entry = new WaitlistEntry($customer, $ticketType, $quantity);
        $this->em()->persist($entry);
        $this->em()->flush();
        usleep(1000); // distinct, ordered UUID v7

        return $entry;
    }

    private function expireJob(): int
    {
        return self::getContainer()->get(ExpirePendingOrdersHandler::class)(new ExpirePendingOrders());
    }

    private function offerJob(TicketType $ticketType): int
    {
        return self::getContainer()->get(OfferReleasedSeatsHandler::class)(new OfferReleasedSeats($ticketType->getId()));
    }

    /** @return list<class-string> */
    private function queued(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        \assert($transport instanceof InMemoryTransport);

        return array_values(array_map(static fn ($envelope): string => $envelope->getMessage()::class, [...$transport->getSent()]));
    }

    private function reload(WaitlistEntry $entry): WaitlistEntry
    {
        $fresh = $this->em()->find(WaitlistEntry::class, $entry->getId());
        \assert($fresh instanceof WaitlistEntry);
        $this->em()->refresh($fresh);

        return $fresh;
    }

    /** Read from the database: the handlers clear the entity manager. */
    private function sold(TicketType $ticketType): int
    {
        return (int) self::getContainer()->get(Connection::class)
            ->fetchOne('SELECT sold FROM ticket_types WHERE id = ?', [$ticketType->getId()->toRfc4122()]);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
```

Lancement :

```bash
docker compose exec php php bin/phpunit
```

Résultat attendu :

```text
OK (113 tests, ... assertions)
```

Si `testReleasedSeatsAreOfferedToTheFirstInLineByEmail` échoue avec une liste vide de messages, tu as fait une requête entre l'annulation et `runWorker()` : le kernel a redémarré et vidé le transport en mémoire.

### Corrigé 12.9

`front/src/lib/waitlist.ts` :

```ts
export type WaitlistStatus = 'waiting' | 'offered' | 'left'

export type WaitlistEntry = {
  id: string
  ticketType: string // IRI
  ticketTypeName: string
  eventTitle: string
  eventSlug: string
  quantity: number
  status: WaitlistStatus
  order?: string | null // IRI "/api/orders/{id}" once seats were offered
  offeredAt?: string | null
  joinedAt: string
}

export const WAITLIST_STATUS: Record<WaitlistStatus, { label: string; tone: 'amber' | 'green' | 'slate' }> = {
  waiting: { label: 'En attente', tone: 'amber' },
  offered: { label: 'Place proposée', tone: 'green' },
  left: { label: 'Quittée', tone: 'slate' },
}

/** "/api/orders/0193…" → "0193…" */
export function idFromIri(iri: string): string {
  return iri.slice(iri.lastIndexOf('/') + 1)
}
```

`front/src/components/WaitlistButton.tsx` :

```tsx
import { useState } from 'react'
import { useLocation, useNavigate } from 'react-router'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { api, ApiError } from '../lib/api'
import { useAuth } from '../lib/auth'
import type { TicketType } from '../lib/types'
import type { WaitlistEntry } from '../lib/waitlist'

/** Sold-out ticket type: join its waitlist. The server re-checks every rule. */
export function WaitlistButton({ ticketType }: { ticketType: TicketType }) {
  const { user } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const queryClient = useQueryClient()
  const [quantity, setQuantity] = useState(1)

  const join = useMutation({
    mutationFn: () =>
      api<WaitlistEntry>('/api/waitlist_entries', {
        method: 'POST',
        json: { ticketType: `/api/ticket_types/${ticketType.id}`, quantity },
      }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['me', 'waitlist'] }),
  })

  function submit() {
    if (!user) {
      navigate('/login', { state: { from: location.pathname } })
      return
    }
    join.mutate()
  }

  if (join.isSuccess) {
    return <p className="text-right text-xs font-medium text-green-700">Inscrit·e : on vous écrit dès qu'une place se libère.</p>
  }

  const error = join.error instanceof ApiError ? (join.error.violations[0]?.message ?? join.error.message) : null

  return (
    <div className="flex flex-col items-end gap-1">
      <span className="text-xs font-medium text-slate-400">Épuisé</span>
      <div className="flex items-center gap-2">
        <select className="input w-16" value={quantity} onChange={(e) => setQuantity(Number(e.target.value))} aria-label={`Places souhaitées ${ticketType.name}`}>
          {Array.from({ length: ticketType.maxPerOrder ?? 10 }, (_, n) => (
            <option key={n + 1} value={n + 1}>
              {n + 1}
            </option>
          ))}
        </select>
        <button className="btn-ghost" disabled={join.isPending} onClick={submit}>
          {join.isPending ? '…' : "M'avertir"}
        </button>
      </div>
      {error && <p className="text-xs text-red-600">{error}</p>}
    </div>
  )
}
```

`front/src/components/TicketPicker.tsx` — import et remplacement du texte « Épuisé » :

```tsx
import { WaitlistButton } from './WaitlistButton'

// ...
                ) : t.remaining === 0 ? (
                  <WaitlistButton ticketType={t} />
                ) : (
                  <span className="text-sm font-medium text-slate-400">Indisponible</span>
                )}
```

`front/src/pages/MyTickets.tsx` — onglets et nouvel onglet (les composants `Tickets`, `Orders` et `Empty` sont inchangés) :

```tsx
import { useState } from 'react'
import { Link } from 'react-router'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, type Collection } from '../lib/api'
import { eventDate, money, shortDate } from '../lib/format'
import { ORDER_STATUS, type Order, type Ticket } from '../lib/orders'
import { idFromIri, WAITLIST_STATUS, type WaitlistEntry } from '../lib/waitlist'
import { Badge, ErrorBox, Spinner } from '../components/ui'

const TABS = { tickets: 'Billets', orders: 'Commandes', waitlist: "Liste d'attente" } as const

export function MyTickets() {
  const [tab, setTab] = useState<keyof typeof TABS>('tickets')

  return (
    <div className="space-y-6">
      <h1 className="text-2xl font-bold text-ink">Mon espace</h1>
      <div className="flex gap-2 border-b border-slate-200">
        {(Object.keys(TABS) as (keyof typeof TABS)[]).map((t) => (
          <button
            key={t}
            onClick={() => setTab(t)}
            className={`-mb-px border-b-2 px-4 py-2 text-sm font-medium ${tab === t ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'}`}
          >
            {TABS[t]}
          </button>
        ))}
      </div>
      {tab === 'tickets' && <Tickets />}
      {tab === 'orders' && <Orders />}
      {tab === 'waitlist' && <Waitlist />}
    </div>
  )
}

function Waitlist() {
  const queryClient = useQueryClient()
  const { data, isPending, error } = useQuery({
    queryKey: ['me', 'waitlist'],
    queryFn: () => api<Collection<WaitlistEntry>>('/api/me/waitlist?itemsPerPage=100'),
  })
  const leave = useMutation({
    mutationFn: (id: string) => api<void>(`/api/waitlist_entries/${id}`, { method: 'DELETE' }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['me', 'waitlist'] }),
  })

  if (isPending) return <Spinner />
  if (error) return <ErrorBox error={error} />
  if (data.member.length === 0) return <Empty text="Aucune inscription en liste d'attente." />

  return (
    <div className="space-y-3">
      {leave.error && <ErrorBox error={leave.error} />}
      {data.member.map((w) => (
        <div key={w.id} className="card flex flex-wrap items-center justify-between gap-3 p-4">
          <div>
            <Link to={`/e/${w.eventSlug}`} className="font-semibold text-ink hover:text-brand-700">
              {w.eventTitle}
            </Link>
            <p className="text-sm text-slate-600">
              {w.quantity} × {w.ticketTypeName}
            </p>
          </div>
          <div className="flex items-center gap-3">
            <Badge tone={WAITLIST_STATUS[w.status].tone}>{WAITLIST_STATUS[w.status].label}</Badge>
            {w.status === 'waiting' && (
              <button className="btn-ghost" disabled={leave.isPending} onClick={() => leave.mutate(w.id)}>
                Quitter
              </button>
            )}
            {w.status === 'offered' && w.order && (
              <Link to={`/orders/${idFromIri(w.order)}`} className="btn-primary">
                Voir ma commande
              </Link>
            )}
          </div>
        </div>
      ))}
    </div>
  )
}
```

(Garde les imports dont `Tickets` et `Orders` ont besoin ; supprime ceux qui deviendraient inutilisés, sinon TypeScript refuse le build si `noUnusedLocals` est actif.)

`front/src/lib/stats.ts` — ajoute `waitlisted: number` dans `summary` (après `averageOrderCents`) et dans chaque élément de `ticketTypes` (après `revenueCents`).

`front/src/pages/organizer/EventDashboard.tsx` — carte « Remplissage » :

```tsx
        <Stat
          label="Remplissage"
          value={percent(summary.fillRate)}
          hint={`${summary.available} place(s) disponible(s)${summary.waitlisted > 0 ? ` · ${summary.waitlisted} en liste d'attente` : ''}`}
        />
```

Vérification :

```bash
cd ../front
npm run build
```

Résultat attendu (fin) :

```text
✓ built in ...
```

### Corrigé 12.10

Depuis `api/`, la même séquence que `.github/workflows/ci.yml`, dans le conteneur :

```bash
docker compose exec php composer validate --strict --no-check-publish
docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff --show-progress=none
docker compose exec php php bin/console lint:yaml config --parse-tags
docker compose exec php php bin/console lint:twig templates
docker compose exec php php bin/console lint:container
docker compose exec php vendor/bin/phpstan analyse --no-progress --memory-limit=1G
docker compose exec php php bin/console doctrine:schema:validate
docker compose exec php php bin/phpunit
```

Erreurs fréquentes :

- **CS-Fixer** montre un diff → lance `fix` sans `--dry-run`, relis, recommence.
- **PHPStan** : `Method ... process() has parameter $data with no type` ou `Cannot access property $ticketType on mixed` → vérifie l'annotation `@implements ProcessorInterface<JoinWaitlistRequest, WaitlistEntry>` ; `Variable $entry might not be defined` → retourne depuis le `try`.
- **schema:validate** en échec → une différence entre l'entité et la migration (nom d'index, `onDelete`) : régénère une migration de correction plutôt que modifier une migration déjà appliquée ailleurs.

Puis le front : `cd ../front && npm run build`.

Regrouper et pousser :

```bash
git reset --soft main
git commit
git push -u origin feature/waitlist
git push -u github feature/waitlist
```

Message de commit proposé, dans le style du dépôt :

```text
feat(api,front): waitlist on sold-out ticket types

Customers join the waitlist of a sold-out ticket type. Released seats
(expiry, cancellation, refund) are offered first come first served: a
pending order is created for the customer, holding the seats for
WAITLIST_OFFER_MINUTES, and an e-mail sends the payment link. Unpaid
offers expire like any order and go to the next in line.

- WaitlistEntry resource: join (DTO + lock), my entries, leave (soft)
- ReleaseHeldSeatsListener queues OfferReleasedSeats in the release transaction
- OrderPlacer::place() accepts a custom hold time
- organizer stats: seats requested on the waitlist (cache invalidated)
- tests: API flow with e-mail, integration with mocked clock
```

Bonus (index partiel) : dans l'entité, `#[ORM\UniqueConstraint(name: 'uniq_waitlist_waiting', columns: ['customer_id', 'ticket_type_id'], options: ['where' => "(status = 'waiting')"])]`, puis `make:migration` et `doctrine:schema:validate`. Si la validation n'est pas stable (Doctrine regénère sans cesse l'index), retire-le : la règle reste garantie par le verrou du processor, et tu sais maintenant expliquer pourquoi.
