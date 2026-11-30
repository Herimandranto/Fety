# Module 0 — Bienvenue & architecture

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - expliquer ce que fait **Fety**, pour qui, et quels sont ses parcours principaux (client, organisateur, admin) ;
> - dessiner de mémoire l'architecture du projet (navigateur, front React, API Symfony, worker, PostgreSQL, Stripe, e-mails) ;
> - justifier chaque brique de la stack (pourquoi FrankenPHP, pourquoi API Platform, pourquoi Messenger…) ;
> - utiliser le dépôt de référence comme **corrigé** : lire un commit, comparer ton travail, revenir à une étape ;
> - préparer ton espace de travail `D:\Projects\fety-tuto` et ta méthode d'apprentissage ;
> - repérer les notions du Tome 1 qu'il faut avoir en tête avant d'attaquer le Module 1.
>
> **Prérequis** : avoir terminé le Tome 1 (« Devenir développeur full-stack », appli Sakafo). **Durée estimée** : 3 heures (lecture + exercices). **Commit de référence** : aucun (module de présentation) ; on s'appuie sur l'état final du dépôt, `cced2cd`.

## 1. Pourquoi ce livre ? Pourquoi Fety ?

Bienvenue dans le Tome 2. Si tu es ici, tu as déjà construit Sakafo dans le Tome 1 : une application de restaurant avec une API Symfony, une base de données, une authentification JWT, un front React, quelques tests et une intégration continue. Bravo. Tu sais déjà « faire marcher » une application web complète.

Mais il existe une grande différence entre une application qui **marche** sur ta machine et une application qui **tient** en production. Une application qui tient, c'est une application qui reste correcte quand :

- deux cents personnes essaient d'acheter les dix dernières places d'un concert **en même temps** ;
- un prestataire de paiement t'envoie **deux fois** la même notification « paiement réussi » ;
- un client paie **après** que sa réservation a expiré ;
- un pirate vole un jeton de connexion et essaie de le **rejouer** ;
- la page de statistiques de l'organisateur est consultée cent fois par minute et ne doit pas écraser la base de données ;
- le serveur gratuit n'a que **512 Mo** de mémoire.

Ces situations, on ne les rencontre pas dans un tutoriel de débutant. On les rencontre le jour où un vrai client utilise ton application. Et c'est exactement ce qu'un recruteur veut savoir quand il te demande : « Comment tu gères la concurrence ? Qu'est-ce que l'idempotence ? Où stockes-tu le refresh token ? »

Ce livre te fait **reconstruire de zéro** une application qui affronte ces problèmes : **Fety**, une billetterie événementielle. « Fety » veut dire « fête » en malgache : l'application vend des billets pour des concerts, des festivals, des pièces de théâtre, des matchs, des conférences ou des ateliers.

Pourquoi une billetterie ? Parce que c'est un des domaines les plus riches pour apprendre :

| Problème professionnel | Où il apparaît dans une billetterie |
|---|---|
| Concurrence, verrous | Plusieurs clients achètent la dernière place au même moment |
| Machine à états | Un événement passe de brouillon à publié, puis annulé ou terminé |
| Temps et expiration | Une place est bloquée 15 minutes pendant le paiement, puis libérée |
| Paiement externe | Stripe redirige le client et notifie l'API par un webhook |
| Idempotence | Le même webhook arrive deux fois : il ne faut pas créer deux fois les billets |
| Tâches asynchrones | Générer un PDF et envoyer un e-mail sans faire attendre le client |
| Sécurité fine | Un organisateur ne voit que **ses** événements et **ses** ventes |
| Performance, cache | Les statistiques agrégées sont coûteuses : on les met en cache |
| Contrôle d'accès physique | À l'entrée, on scanne un QR code ; un billet ne passe qu'une fois |

Chaque ligne de ce tableau correspond à un module du livre. À la fin, tu auras écrit chaque ligne toi-même.

> [!ANALOGIE]
> Le Tome 1 t'a appris à construire une maison : murs, toit, portes, électricité. Le Tome 2 t'apprend à construire une maison qui résiste au cyclone : fondations profondes, toit arrimé, circuit électrique avec disjoncteur. Les murs sont les mêmes ; ce qui change, c'est tout ce que tu prévois pour le jour où les choses tournent mal.

### 1.1 La promesse

À la fin du livre, tu sauras :

1. refaire **seul** une API Symfony de niveau production, du `docker compose up` au déploiement ;
2. expliquer **pourquoi** chaque choix a été fait, avec des mots simples, comme en entretien ;
3. lire un code professionnel inconnu sans paniquer, parce que tu reconnaîtras les motifs (voter, processor, provider, handler, listener, middleware…).

### 1.2 Ce que ce livre n'est pas

Ce n'est pas un catalogue de toutes les options de Symfony. On n'utilise que ce dont Fety a besoin. Quand une notion n'apparaît pas dans le code, on l'indique dans un encadré `[!EXEMPLE]` pour que tu ne la confondes pas avec le vrai projet.

Ce n'est pas non plus un livre à lire dans le bus. C'est un **livre d'atelier** : tu tapes, tu lances, tu casses, tu répares. Si tu lis sans taper, tu retiendras 10 %. Si tu tapes, tu retiendras l'essentiel.

## 2. Fety, côté fonctionnel

Avant de parler de code, regardons l'application comme un utilisateur la voit. Un développeur professionnel commence **toujours** par comprendre le métier. Un bug de code se corrige en dix minutes ; un malentendu sur le métier peut coûter des semaines.

### 2.1 Les trois profils

Fety connaît trois **rôles**. Un **rôle**, dans Symfony, est une étiquette (une chaîne qui commence par `ROLE_`) attachée à un utilisateur ; le système de sécurité s'en sert pour autoriser ou refuser une action. On en parle en détail au Module 3.

| Profil | Rôle Symfony | Ce qu'il fait |
|---|---|---|
| Client | `ROLE_CUSTOMER` | Parcourt le catalogue, commande, paie, télécharge ses billets |
| Organisateur | `ROLE_ORGANIZER` | Crée des salles et des événements, définit les types de billets et les codes promo, publie ou annule, suit ses ventes, scanne les billets à l'entrée |
| Administrateur | `ROLE_ADMIN` | Voit et peut corriger tout ; sert surtout au support |

Tous les utilisateurs connectés ont aussi `ROLE_USER`. Tu peux le vérifier dans le dépôt : une recherche de `ROLE_` dans `api/src` fait apparaître exactement ces quatre chaînes.

Des comptes de démonstration existent (on les crée par des **fixtures**, c'est-à-dire des données de test chargées en base) : `client@fety.test`, `orga@fety.test`, `orga2@fety.test`, `admin@fety.test`, tous avec le mot de passe `demo1234`. C'est indiqué dans `api/README.md` et dans `DEPLOY.md`.

### 2.2 Le parcours du client

Suivons Hery, une cliente, qui veut aller au concert de Mahaleo.

1. **Catalogue.** Hery ouvre Fety. Elle voit la liste des événements **publiés** et **à venir**. Elle peut chercher un mot (« Mahaleo »), filtrer par catégorie (`concert`, `festival`, `theatre`, `sport`, `conference`, `workshop`, `other`), par ville, par date, trier, et paginer. Côté API, c'est `GET /api/events`.
2. **Fiche événement.** Elle clique sur le concert. Elle voit la description, la salle, la date, et les **types de billets** : « Fosse » à 50 000 Ar, « Balcon » à 80 000 Ar, chacun avec un **quota** (nombre maximum de places). C'est `GET /api/events/{id}`.
3. **Commande.** Elle choisit deux billets « Fosse », saisit éventuellement un **code promo**, et valide. L'API crée une **commande** au statut `pending` (en attente) et **bloque** deux places pendant un temps limité (15 minutes dans la démo, réglable par la variable `ORDER_HOLD_MINUTES`). C'est `POST /api/orders`. Si deux places ne sont plus disponibles, l'API refuse proprement : pas de survente.
4. **Paiement.** Elle clique sur « Payer ». L'API crée une session de paiement chez Stripe (ou chez un faux prestataire en démo) et renvoie l'adresse où rediriger Hery. C'est `POST /api/orders/{id}/checkout`. Dans la démo, une page de paiement factice remplace Stripe : `POST /api/orders/{id}/fake-payment`.
5. **Confirmation.** Le prestataire de paiement prévient l'API par un **webhook** (une requête HTTP que le prestataire envoie à ton serveur, de lui-même, quand un événement se produit). L'API passe la commande à `paid`, crée les **billets**, et met en file l'envoi d'un e-mail de confirmation avec les billets en PDF. Le front de Hery interroge l'API toutes les secondes ou deux jusqu'à voir « payée » : c'est du **polling**.
6. **Billets.** Hery retrouve ses billets dans « Mes billets » (`GET /api/me/tickets`) et peut télécharger le PDF (`GET /api/orders/{id}/tickets.pdf`). Chaque billet porte un **QR code** unique.
7. **Entrée.** Le soir du concert, un contrôleur scanne le QR code (`POST /api/events/{id}/scan`). Le billet passe de `valid` à `used`. Un second scan du même billet est refusé.

Et si Hery ne paie pas ? Toutes les minutes, une tâche planifiée cherche les commandes `pending` dont le délai est dépassé, les passe à `expired`, et **rend** les places au stock. Si Hery annule elle-même (`POST /api/orders/{id}/cancel`), même chose, immédiatement.

> [!NOTE]
> Tu peux voir la tâche planifiée dans `api/src/Schedule.php` (état final) : on y trouve `RecurringMessage::every('1 minute', new ExpirePendingOrders())`. Tu la construiras au Module 5.

### 2.3 Le parcours de l'organisateur

Rado organise le concert.

1. Il crée (ou réutilise) une **salle** (`/api/venues`) : nom, ville, capacité.
2. Il crée un **événement** au statut `draft` (brouillon) : titre, description, catégorie, dates, fuseau horaire, devise.
3. Il ajoute des **types de billets** (`/api/ticket_types`) avec prix et quota. Règle métier : la somme des quotas ne peut pas dépasser la capacité de la salle, et on ne peut pas descendre un quota en dessous du nombre de billets déjà vendus.
4. Il crée éventuellement des **codes promo** (`/api/promo_codes`).
5. Il **publie** l'événement (`POST /api/events/{id}/publish`). La publication n'est possible que si les règles sont respectées (au moins un type de billet, date future, capacité cohérente).
6. Il suit ses ventes dans son **espace organisateur** : synthèse (`GET /api/organizer/stats`), liste de ses événements tous statuts confondus (`GET /api/organizer/events`), statistiques détaillées d'un événement (`GET /api/organizer/events/{id}/stats`) avec graphe des ventes par jour, taux de remplissage, chiffre d'affaires brut / remboursé / net, et entrées scannées en direct.
7. S'il doit **annuler** (`POST /api/events/{id}/cancel`, raison obligatoire), toutes les commandes payées sont remboursées automatiquement, en tâche de fond.

Un organisateur ne voit **jamais** les événements ou les ventes d'un autre organisateur. C'est pour cela que la démo a deux comptes organisateurs (`orga` et `orga2`) : pour vérifier ce cloisonnement.

### 2.4 L'administrateur

L'administrateur a tous les droits. Dans Fety, il sert surtout à montrer comment on écrit une règle « le propriétaire OU un admin », par exemple dans les **voters** (Module 4). Il peut aussi déclencher un remboursement (`POST /api/orders/{id}/refund`).

### 2.5 Les cycles de vie : deux machines à états

Deux objets métier ont un cycle de vie strict. On les décrit avec le composant **Workflow** de Symfony, en mode `state_machine` (une **machine à états** : un objet est dans un seul état à la fois, et ne peut changer d'état que par des **transitions** autorisées). Voici la configuration réelle, extraite de `api/config/packages/workflow.yaml` :

```yaml
framework:
    workflows:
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

        order:
            type: state_machine
            # ...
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

En dessin :

```text
Événement :

   draft ──publish──► published ──complete──► completed
     │                    │
     └──────cancel────────┴──────► cancelled

Commande :

               ┌──pay────► paid ──refund──► refunded
   pending ────┼──cancel─► cancelled
               └──expire─► expired
```

Pourquoi c'est important ? Parce qu'un code naïf écrirait `$order->setStatus('paid')` n'importe où. Le jour où un webhook tardif arrive sur une commande déjà expirée, ce code naïf la marquerait payée… alors que ses places ont été rendues et peut-être revendues. Avec une machine à états, la transition `pay` depuis `expired` **n'existe pas** : le code est obligé de traiter ce cas (dans Fety : rembourser automatiquement le paiement tardif, statut `late_refunded` dans l'enum `api/src/Enum/PaymentOutcome.php`).

Les billets ont aussi un statut, plus simple (`api/src/Enum/TicketStatus.php`) : `valid`, `used`, `cancelled`.

### 2.6 Le modèle de données en un coup d'œil

Les **entités** (classes PHP que Doctrine enregistre en base, rappel — Tome 1, Module 5) se trouvent dans `api/src/Entity/` :

| Entité | Rôle |
|---|---|
| `User` | Compte (client, organisateur, admin) |
| `Venue` | Salle : nom, ville, capacité |
| `Event` | Événement : titre, slug, catégorie, dates, fuseau, devise, statut, salle, organisateur |
| `TicketType` | Type de billet d'un événement : nom, prix, quota, vendus, bloqués |
| `PromoCode` | Code de réduction lié à un événement |
| `Order` | Commande d'un client pour un événement : référence, statut, montant, échéance |
| `OrderItem` | Ligne de commande : un type de billet × une quantité |
| `Ticket` | Billet individuel émis après paiement, avec son code QR |
| `PaymentEvent` | Notification de paiement reçue (journal des webhooks, pour l'idempotence) |
| `RefreshToken` | Jeton de rafraîchissement de session (stocké haché) |

```text
                 ┌──────────┐
                 │  User    │ (organisateur)
                 └────┬─────┘
                      │ 1..n
┌────────┐ 1..n ┌─────▼────┐ 1..n ┌────────────┐
│ Venue  ├──────►  Event   ├──────► TicketType │
└────────┘      └──┬────┬──┘      └─────▲──────┘
                   │    │ 1..n          │
                   │  ┌─▼─────────┐     │
                   │  │ PromoCode │     │
                   │  └───────────┘     │
                   │ 1..n               │
┌────────┐ 1..n ┌──▼────┐ 1..n ┌────────┴──┐
│ User   ├──────► Order ├──────► OrderItem │
│(client)│      └──┬────┘      └───────────┘
└────────┘         │ 1..n
              ┌────▼───┐       ┌──────────────┐
              │ Ticket │       │ PaymentEvent │ (journal des webhooks)
              └────────┘       └──────────────┘
```

Ne cherche pas à tout retenir maintenant. Le Module 2 construit ces entités une par une.

## 3. L'architecture technique

Passons de « ce que fait Fety » à « comment Fety est construit ».

### 3.1 Un monorepo

Le dépôt `D:\Projects\fety` est un **monorepo** : un seul dépôt Git qui contient plusieurs applications. Ici :

```text
fety/
├── api/                  ← l'API Symfony (le cœur du livre)
│   ├── Dockerfile
│   ├── compose.yaml
│   ├── Makefile
│   ├── frankenphp/       ← configuration du serveur (Caddy, PHP, entrypoint)
│   ├── config/
│   ├── migrations/
│   ├── src/
│   ├── templates/        ← Twig : PDF des billets, e-mails
│   └── tests/
├── front/                ← l'application React (Module 10)
│   ├── src/
│   ├── vite.config.ts
│   └── vercel.json
├── formation/            ← ce livre
├── .gitlab-ci.yml        ← intégration continue GitLab (Module 9)
├── .github/workflows/ci.yml   ← intégration continue GitHub (Module 9)
├── render.yaml           ← déploiement de l'API sur Render (Module 11)
└── DEPLOY.md             ← procédure de déploiement
```

Pourquoi un monorepo plutôt que deux dépôts ? Parce qu'une fonctionnalité touche souvent les deux côtés (un nouveau champ dans l'API **et** son affichage dans le front). Avec un seul dépôt, un seul commit raconte toute l'histoire. Les pipelines de CI et de déploiement filtrent ensuite par dossier : `render.yaml` ne redéploie l'API que si `api/**` a changé (clé `buildFilter`).

### 3.2 Le schéma d'ensemble

Voici l'architecture en développement local :

```text
 Ton navigateur
      │  http://localhost:5173
      ▼
┌──────────────────────┐   /api/*  (proxy Vite, même origine)
│ Front React (Vite)   │─────────────────────────┐
│ front/               │                         │
└──────────────────────┘                         ▼
                                   ┌───────────────────────────────┐
                                   │ Conteneur "php"  :8000         │
                                   │ FrankenPHP = Caddy + PHP 8.4   │
                                   │ Symfony 8.1 + API Platform 5   │
                                   └───┬──────────────┬────────────┘
                                       │ SQL          │ SMTP
                                       ▼              ▼
     ┌───────────────────────┐   ┌──────────────┐  ┌──────────────────┐
     │ Conteneur "worker"    │──►│ "database"   │  │ "mailer" Mailpit │
     │ messenger:consume     │SQL│ PostgreSQL 16│  │ :8025 (web)      │
     │ async + scheduler     │   │ :55432       │  └──────────────────┘
     └──────────┬────────────┘   └──────────────┘          ▲
                │ e-mails (SMTP)                            │
                └───────────────────────────────────────────┘

     Stripe (optionnel) ──webhook──► POST /api/webhooks/stripe
```

Et en production (Module 11, d'après `DEPLOY.md`) :

```text
navigateur ──► Vercel (front React)
                 │  /api/*  (rewrite : même origine → cookie de refresh OK)
                 ▼
               Render, Francfort (conteneur FrankenPHP : API + worker Messenger)
                 │
                 ▼
               Neon (PostgreSQL 16)
```

Remarque trois choses importantes.

**Première chose : le front n'appelle jamais l'API sur une autre origine.** En local, Vite sert de **proxy** : le navigateur parle à `localhost:5173`, et Vite transmet les requêtes `/api/*` à `localhost:8000`. En production, Vercel fait la même chose avec une **règle de réécriture** (rewrite). Pourquoi ? Parce que le **refresh token** est stocké dans un **cookie httpOnly** (un cookie que JavaScript ne peut pas lire, donc qu'un script malveillant ne peut pas voler). Un cookie est attaché à une origine ; si front et API sont sur la même origine, tout fonctionne sans configuration CORS compliquée. On y revient aux Modules 3 et 10.

**Deuxième chose : il y a deux processus PHP.** Le conteneur `php` répond aux requêtes HTTP. Le conteneur `worker` exécute la commande `messenger:consume` : il lit une file de messages en base et exécute les tâches longues (envoi d'e-mail, génération de PDF, remboursements) et les tâches planifiées (expiration des commandes). Ainsi, le client n'attend jamais qu'un e-mail parte pour recevoir sa réponse.

**Troisième chose : PostgreSQL fait beaucoup plus que stocker les tables.** Dans Fety, PostgreSQL sert aussi de **file de messages** (transport Doctrine de Messenger), de **stockage de cache** (statistiques, Module 8) et garantit l'**anti-survente** grâce à des mises à jour atomiques et des contraintes `CHECK` (Modules 2 et 5). Une seule brique d'infrastructure, utilisée à fond : c'est un choix pragmatique pour un projet hébergé gratuitement.

### 3.3 Le trajet d'une requête

Suivons `POST /api/orders` (Hery commande deux billets) de bout en bout. Ne t'inquiète pas des noms inconnus : ce schéma est une carte que tu reliras au fil des modules.

```text
1. Navigateur ──POST /api/orders {eventId, items, promoCode} + Authorization: Bearer <JWT>
2. Caddy (FrankenPHP) reçoit, passe la main à PHP → public/index.php → Kernel Symfony
3. Firewall "api" : vérifie le JWT (Lexik) → l'utilisateur est Hery, ROLE_CUSTOMER
4. API Platform : route l'opération Post de la ressource Order
5. Désérialisation du JSON dans un DTO d'entrée + validation (Validator)
6. Processor → service OrderPlacer :
      BEGIN
        UPDATE ticket_type SET held = held + 2 WHERE id = ? AND sold + held + 2 <= quota
        (0 ligne modifiée ? → plus de place → 409 Conflict)
        INSERT order (pending, expires_at = now + 15 min), INSERT order_item
      COMMIT
7. Sérialisation de la commande en JSON-LD → 201 Created
8. Plus tard : le worker passe les commandes échues à "expired" et rend les places
```

Tu vois déjà la différence avec Sakafo : l'étape 6 n'est pas un simple `persist()` + `flush()`. C'est une transaction pensée pour rester juste quand mille requêtes arrivent en même temps. C'est le Module 5.

> [!ATTENTION]
> Le SQL de l'étape 6 est une **simplification** pour te donner l'idée. Le vrai code (`api/src/Checkout/OrderPlacer.php`) est plus riche ; tu l'écriras et tu le liras ligne à ligne au Module 5. Ne le recopie pas d'ici.

### 3.4 L'organisation du code de l'API

Ouvre `api/src/`. Chaque dossier correspond à une **responsabilité**. Voici à quoi ils servent ; tu les créeras progressivement.

| Dossier | Contenu | Module |
|---|---|---|
| `Entity/`, `Repository/`, `Enum/` | Modèle de domaine, accès aux données, statuts | 2 |
| `Factory/`, `Story/`, `DataFixtures/` | Fabriques de données de test (Foundry) | 2 |
| `Doctrine/` | Types personnalisés (UTC), extensions de requêtes API Platform | 2, 4 |
| `Controller/` | Contrôleurs Symfony classiques (auth, webhooks, PDF, scan) | 3, 6, 7 |
| `Dto/` | Objets d'entrée/sortie de l'API (formulaires « propres ») | 3, 4, 5 |
| `State/` | Providers et processors API Platform (lecture et écriture) | 3, 4, 5, 8 |
| `Security/Voter/` | Règles d'autorisation (« est-ce le propriétaire ? ») | 4 |
| `EventListener/` | Réactions à des événements (slug, workflow, JWT, billets) | 2 à 7 |
| `Validator/` | Contraintes de validation personnalisées | 4 |
| `Checkout/` | Prise de commande, anti-survente, cycle de vie | 5 |
| `Message/`, `MessageHandler/` | Tâches asynchrones (Messenger) | 5, 6, 7 |
| `Payment/` | Passerelles de paiement (Stripe, fausse), boîte de réception des webhooks | 6 |
| `Ticketing/` | QR codes, PDF, e-mails de billets | 7 |
| `ApiResource/`, `Stats/` | Ressources en lecture seule pour les statistiques, requêtes SQL agrégées | 8 |
| `Command/` | Commandes console (`app:checkout:rush` pour tester la concurrence) | 5 |
| `Schedule.php` | Tâches planifiées (Scheduler) | 5 |

Et les tests, dans `api/tests/` :

```text
tests/
├── Unit/           ← une classe isolée, sans base de données
├── Integration/    ← plusieurs services + vraie base PostgreSQL
└── Api/            ← requêtes HTTP réelles sur l'API (ApiTestCase)
    ├── Auth/ Catalog/ Checkout/ Payment/ Stats/ Ticket/
```

### 3.5 Le front

`front/src/` est volontairement petit. Le front est un **client léger** : toute la logique métier reste côté Symfony (`front/README.md` le dit explicitement).

```text
front/src/
├── main.tsx              ← point d'entrée, routes, QueryClient
├── index.css             ← Tailwind CSS 4
├── lib/
│   ├── api.ts            ← client HTTP : JWT en mémoire, refresh partagé
│   ├── auth.tsx          ← AuthProvider (contexte React)
│   ├── types.ts, format.ts, orders.ts, stats.ts
├── components/           ← EventCard, Layout, TicketPicker, ui
└── pages/
    ├── Catalog.tsx, EventPage.tsx, OrderPage.tsx, FakeCheckout.tsx
    ├── MyTickets.tsx, AuthPages.tsx
    └── organizer/        ← Organizer, EventDashboard (Recharts), Stat
```

Un point de sécurité à retenir dès maintenant : le JWT (valable 15 minutes) est gardé **en mémoire seulement**, jamais dans `localStorage`. Au chargement de la page, le front appelle `POST /api/auth/refresh` : le navigateur envoie automatiquement le cookie httpOnly, et l'API renvoie un nouveau JWT. On détaille ce mécanisme au Module 10.


## 4. La stack, brique par brique, et pourquoi

Un recruteur ne te demandera pas « quelles technologies as-tu utilisées ? ». Il te demandera « **pourquoi** celles-là ? ». Voici les réponses, telles que tu pourras les donner.

### 4.1 Le socle PHP

| Brique | Version | Pourquoi |
|---|---|---|
| PHP | 8.4 | Typage fort, enums, propriétés `readonly`, attributs : le code se documente seul et PHPStan peut le vérifier |
| Symfony | 8.1 | Framework mature, composants découplés, excellente documentation, très demandé dans les ESN |
| API Platform | 5 | Génère une API REST/JSON-LD documentée (OpenAPI/Swagger) à partir de tes classes ; pagination, filtres, validation, sérialisation inclus |
| Doctrine ORM | 3 | Rappel — Tome 1, Module 5 : il fait le lien entre objets PHP et tables SQL ; migrations versionnées |
| PostgreSQL | 16 | Base robuste, contraintes `CHECK`, verrous fins, fonctions d'agrégat avancées (`FILTER`, `generate_series`, `date_bin`) utilisées au Module 8 |

Tu peux vérifier les versions installées dans `api/composer.lock` : par exemple `symfony/framework-bundle` est en `v8.1.12` et `api-platform/symfony` en `v5.0.9` dans l'état final du dépôt.

> [!NOTE]
> Pourquoi API Platform plutôt que des contrôleurs écrits à la main ? Parce que dans une vraie API, une grande partie du travail est répétitive : lire du JSON, valider, paginer, filtrer, documenter, renvoyer des erreurs au bon format. API Platform fait cela de manière standard. Tu gardes ton énergie pour ce qui compte : les règles métier. Et quand API Platform ne convient pas (webhook Stripe, PDF, scan), Fety utilise des **contrôleurs Symfony classiques** à côté (`api/src/Controller/`). Savoir choisir l'un ou l'autre est une compétence en soi (Module 7).

### 4.2 Le serveur : FrankenPHP

Dans le Tome 1, tu as peut-être utilisé Nginx + PHP-FPM, ou le serveur `symfony serve`. Fety utilise **FrankenPHP** : un serveur web moderne écrit en Go, basé sur **Caddy**, qui embarque PHP directement.

Pourquoi ?

1. **Un seul conteneur** au lieu de deux (Nginx + PHP-FPM). Moins de configuration, moins de mémoire.
2. **Compression, en-têtes, HTTPS** gérés par Caddy avec une configuration très courte (`api/frankenphp/Caddyfile` fait une trentaine de lignes).
3. **Mode worker** : en production, FrankenPHP démarre Symfony **une fois** et garde l'application en mémoire entre les requêtes. Avec PHP-FPM classique, chaque requête redémarre le noyau Symfony. Le mode worker rend l'API nettement plus rapide. On l'active dans l'image de production (Module 1 pour la configuration, Module 11 pour le réglage mémoire).

Le mode worker a un prix : comme l'application reste en mémoire, un service qui garde un état d'une requête à l'autre peut « fuir » des données d'un utilisateur vers le suivant. Symfony réinitialise ses propres services, mais tu dois y penser pour les tiens. On en reparle au Module 11.

### 4.3 Docker et Docker Compose

Rappel — Tome 1, Module 2 : **Docker** emballe une application et son environnement dans une **image** ; un **conteneur** est une image en cours d'exécution. **Docker Compose** décrit plusieurs conteneurs qui travaillent ensemble dans un fichier YAML et les lance d'une commande.

Fety a quatre services dans `api/compose.yaml` : `php` (l'API), `worker` (Messenger, lancé seulement avec le **profil** `worker`), `database` (PostgreSQL 16) et `mailer` (Mailpit, un faux serveur d'e-mails qui affiche les messages dans une page web). Pourquoi tout dans Docker ? Pour que **toute** l'équipe, la CI et la production utilisent **exactement** la même version de PHP et les mêmes extensions. Le fameux « chez moi ça marche » disparaît.

Le `api/Dockerfile` est **multi-étapes** (multi-stage) : une étape de base commune, une étape `dev` (avec Xdebug, code monté depuis ton disque) et une étape `prod` (code copié dans l'image, mode worker, sans dépendances de développement). Tout cela est le sujet du Module 1.

### 4.4 Les composants Symfony « pro »

Ce sont eux qui font de Fety une application de niveau production. Pour chacun : le problème qu'il résout.

| Composant | Problème résolu dans Fety | Module |
|---|---|---|
| **Workflow** | Interdire les transitions de statut illégales (payer une commande expirée) | 2, 4 |
| **Messenger** (transport Doctrine) | Exécuter en arrière-plan : e-mails, PDF, remboursements, traitement des webhooks ; réessayer en cas d'échec | 5, 6, 7 |
| **Scheduler** | Lancer périodiquement l'expiration des commandes et le nettoyage des tokens | 5 |
| **Lock** | Empêcher deux traitements concurrents de la même ressource | 5 |
| **RateLimiter** | Limiter les inscriptions (5 par heure et par IP) et les tentatives de connexion | 3 |
| **Mailer** + Twig | Construire et envoyer les e-mails de confirmation | 7 |
| **Cache** (taggé) | Garder les statistiques calculées et les invalider précisément | 8 |
| **Validator** | Refuser les données invalides avec des messages clairs (422) | 2 à 5 |
| **Security** + voters | Authentifier (JWT) et autoriser (propriétaire ou admin) | 3, 4 |

### 4.5 Les bibliothèques externes

| Bibliothèque | Rôle |
|---|---|
| `lexik/jwt-authentication-bundle` | Crée et vérifie les **JWT** (JSON Web Token : jeton signé qui prouve l'identité) |
| `gesdinet/jwt-refresh-token-bundle` | Gère les **refresh tokens** (jetons longs pour obtenir de nouveaux JWT) |
| `nelmio/cors-bundle` | En-têtes **CORS** (autoriser un front sur une autre origine, utile en dev) |
| `stripe/stripe-php` | SDK officiel Stripe : sessions Checkout, remboursements, vérification des webhooks |
| `dompdf/dompdf` | Transforme du HTML (Twig) en PDF pour les billets |
| `endroid/qr-code` | Génère les QR codes des billets |
| `zenstruck/foundry` | Fabriques de données (tests et fixtures) |
| `dama/doctrine-test-bundle` | Chaque test tourne dans une transaction annulée à la fin : base propre et tests rapides |

### 4.6 La qualité

| Outil | Rôle |
|---|---|
| **PHPUnit** 13 | Tests unitaires, d'intégration et d'API |
| **PHPStan** niveau 8 | **Analyse statique** : lit ton code sans l'exécuter et trouve les erreurs de type, les `null` oubliés, les méthodes inexistantes |
| **PHP-CS-Fixer** | Formate le code selon les règles `@Symfony` et `@Symfony:risky` : tout le monde écrit pareil |
| `composer audit` | Signale les dépendances avec des failles de sécurité connues (CVE) |
| CI GitLab + GitHub Actions | Lance tout cela à chaque `git push` |

> [!ASTUCE]
> En entretien, une phrase comme « PHPStan niveau 8 et PHP-CS-Fixer tournent en CI, et `composer audit` a détecté de vraies CVE sur Symfony et Twig que j'ai corrigées par une mise à jour de patch » vaut plus qu'une liste de dix technologies. Elle prouve que tu as **vécu** la qualité, pas seulement installé des outils. Cette histoire est vraie dans Fety : tu la revivras au Module 9.

### 4.7 Le front

| Brique | Pourquoi |
|---|---|
| React 19 + TypeScript | Rappel — Tome 1 : composants et typage ; TypeScript attrape les erreurs de forme des données de l'API |
| Vite | Serveur de dev instantané, et **proxy** `/api` vers Symfony |
| TanStack Query | Cache des requêtes, rechargement, état de chargement/erreur sans `useEffect` écrit à la main |
| React Router 7 | Navigation, routes protégées |
| Tailwind CSS 4 | Styles utilitaires, pas de fichier CSS géant |
| Recharts | Graphiques du tableau de bord organisateur |

### 4.8 L'hébergement

| Service | Rôle | Pourquoi |
|---|---|---|
| Render (Francfort) | Conteneur de l'API + worker | Gratuit, construit directement un `Dockerfile` |
| Neon | PostgreSQL 16 managé | Gratuit, sans expiration (la base gratuite de Render est supprimée après 30 jours, comme le rappelle `render.yaml`) |
| Vercel | Front React | Gratuit, réécritures `/api/*` vers Render (même origine) |

Les limites du gratuit (mise en veille après 15 minutes sans trafic, 512 Mo de mémoire) sont de vrais problèmes d'ingénierie que tu résoudras au Module 11.

## 5. Comment suivre ce livre

### 5.1 Deux dépôts : la référence et le tien

Tu vas travailler avec **deux dépôts** :

```text
D:\Projects\fety        ← dépôt de RÉFÉRENCE : le corrigé, tu le lis, tu ne le modifies pas
D:\Projects\fety-tuto   ← TON dépôt : tu le crées au Module 1 et tu y tapes tout
```

La règle est simple : **tu tapes dans `fety-tuto`, tu compares avec `fety`**. Jamais l'inverse. Si tu modifies le dépôt de référence par erreur, tu abîmes ton corrigé.

> [!ATTENTION]
> Ne copie pas des dossiers entiers de `fety` vers `fety-tuto`. Tu gagnerais une heure et tu perdrais tout l'intérêt du livre. Copier un fichier généré automatiquement (par exemple `api/config/reference.php`, 2 000 lignes produites par Symfony) est sans intérêt : laisse Symfony le générer. Copier `src/` est interdit.

### 5.2 Une étape = un commit

Chaque module (sauf celui-ci et le Module 12) reconstruit une étape qui correspond à **un commit réel** du dépôt de référence :

| Étape | Commit | Contenu | Module |
|---|---|---|---|
| 1 | `e10a826` | Bootstrap Symfony 8.1 + API Platform 5, Docker FrankenPHP, outils qualité | 1 |
| 2 | `016fb7a` | Modèle de domaine, workflows, stock atomique, factories | 2 |
| 3 | `460b401` | Authentification JWT + refresh token | 3 |
| 4 | `39d0fd7` | Catalogue, back-office organisateur, voters, filtres | 4 |
| 5 | `ced5a2c` | Commande, blocage des places, expiration, anti-survente | 5 |
| 6 | `a2e9b20` | Paiement Stripe / fake, webhooks idempotents, remboursements | 6 |
| 7 | `e7c2391` | Billets PDF + QR, e-mail asynchrone, scan | 7 |
| 8 | `a9fb5d7` | Statistiques organisateur, cache taggé | 8 |
| 9 | `32ac6b2` | CI GitLab + GitHub Actions | 9 |
| 10 | `0ee2850` | Front React | 10 |
| — | `cced2cd` | Correctif IRI de l'organisateur (bon cas d'étude) | 8 |
| 11 | (non commité au moment de la rédaction) | Déploiement Render + Neon + Vercel | 11 |

Le **hash** d'un commit (les 7 premiers caractères, comme `e10a826`) est son identifiant unique. Tu peux voir l'historique complet avec :

```bash
cd D:\Projects\fety
git log --oneline
```

Résultat attendu (les plus récents en haut ; d'autres commits peuvent s'ajouter en tête si le dépôt a évolué) :

```text
cced2cd fix(api): organizer IRI pointed to /api/me instead of /api/users/{id}
0ee2850 feat(front): React demo app — catalog, checkout with demo payment, tickets, organizer dashboards
32ac6b2 ci: GitLab CI and GitHub Actions pipelines (lint, PHPStan, tests with coverage, prod image)
a9fb5d7 feat(api): organizer dashboards with cached SQL aggregates and live check-ins:
e7c2391 feat(api): PDF tickets with QR codes, confirmation e-mail and door scanning
a2e9b20 feat(api): payments with Stripe Checkout, idempotent webhooks and automatic refunds
ced5a2c feat API: checkout with seat hold, expiry scheduler and anti-oversell guarantees
39d0fd7 feat api: event catalog, organizer back-office and access rules
460b401 feat api: JWT authentification
016fb7a feat api: domain model, workflows and overshell-safe stock
e10a826 chore (API): bootstrap symfony 8.1 + API Plateform 5
```

> [!NOTE]
> Les messages de commit ne sont pas parfaitement homogènes (« feat api: » puis « feat(api): », une coquille « overshell » pour « oversell », « Plateform »). C'est le vrai historique d'un vrai projet. Garde-le comme exemple : au Module 9, tu verras pourquoi une convention de messages (**Conventional Commits** : `type(portée): description`) aide les outils et les collègues.

### 5.3 Les commandes Git du lecteur

Rappel — Tome 1, Module 1 : un commit est une photo de tout le projet à un instant donné. Quatre commandes suffisent pour exploiter le dépôt de référence comme corrigé. Toutes se lancent depuis `D:\Projects\fety`.

**Voir ce qu'une étape a changé (la liste des fichiers) :**

```bash
git show e10a826 --stat
```

Résultat attendu (début et fin) :

```text
commit e10a826b9773a44341ee9fcfc6989b28e4d64ebe
Author: ...
Date:   Mon Nov 23 19:03:36 2026 +0300

    chore (API): bootstrap symfony 8.1 + API Plateform 5

 api/.dockerignore                                 |    18 +
 api/.editorconfig                                 |    17 +
 api/.env                                          |    64 +
 ...
 68 files changed, 17655 insertions(+)
```

**Voir le détail d'une étape (le contenu des modifications) :**

```bash
git diff 016fb7a~1 016fb7a -- api/src/Entity
```

`016fb7a~1` signifie « le commit juste avant `016fb7a` ». Le `--` suivi d'un chemin limite l'affichage à ce dossier. Sans ce filtre, certains diffs sont énormes (le `api/composer.lock` fait près de 14 000 lignes).

**Lire un fichier tel qu'il était à une étape, sans rien changer :**

```bash
git show e10a826:api/compose.yaml
```

C'est la commande la plus sûre : elle affiche le fichier dans le terminal, sans toucher à ton dossier de travail. Retiens bien la syntaxe `hash:chemin` (deux-points, pas d'espace, chemin depuis la racine du dépôt).

**Remonter le temps (consultation uniquement) :**

```bash
git switch --detach e10a826
# ... tu explores les fichiers dans ton éditeur ...
git switch -
```

`--detach` place le dépôt dans l'état exact du commit, en mode « tête détachée » : tu peux regarder, mais un commit fait dans cet état n'appartiendrait à aucune branche. `git switch -` te ramène là où tu étais.

> [!ATTENTION]
> Avant un `git switch --detach`, vérifie que `git status` dans le dépôt de référence n'affiche aucune modification. Et ne lance **pas** `docker compose up` dans le dépôt de référence pendant que tu es sur un vieux commit : l'entrypoint exécuterait les migrations de cette époque. Pour lire, `git show <hash>:<chemin>` suffit presque toujours.

### 5.4 La méthode de travail pour chaque module

Chaque module suit le même rythme. Adopte-le dès maintenant :

1. **Lis la section 1** (« Pourquoi ? ») sans rien taper. Comprends le besoin et le risque.
2. **Construis pas à pas** dans `fety-tuto`. Tape le code, ne le colle pas. Lis chaque explication.
3. **Respecte les points de contrôle.** Le livre dit par exemple « à ce stade, `bin/phpunit` doit afficher OK ». Si ce n'est pas le cas, arrête-toi et corrige avant d'avancer. Une erreur non corrigée devient trois erreurs au module suivant.
4. **Compare avec la référence** : `git diff` de l'étape, ou `git show <hash>:<fichier>`.
5. **Commite** ton étape dans `fety-tuto` avec un message clair.
6. **Fais les exercices** sur une branche dédiée (`git switch -c exo/N-1`), puis reviens sur `main`.
7. **Relis le résumé** et réponds à voix haute aux questions « Ce qu'un recruteur peut te demander ».

> [!ASTUCE]
> Garde un **carnet de bord** (un fichier texte hors du dépôt, ou un cahier). Note chaque erreur rencontrée, son message exact, et la solution. Au bout de trois modules, tu auras ton propre guide de dépannage, et tu remarqueras que tu fais souvent les mêmes erreurs : c'est la meilleure façon de progresser.

### 5.5 Lire les encadrés

| Encadré | Signification |
|---|---|
| `[!OBJECTIFS]` | Ce que tu sauras faire à la fin du module |
| `[!NOTE]` | Information complémentaire, utile mais pas indispensable |
| `[!ASTUCE]` | Raccourci, bonne pratique, conseil d'entretien |
| `[!ATTENTION]` | Piège classique : lis-le deux fois |
| `[!EXEMPLE]` | Exemple **inventé** (absent du vrai code) pour illustrer une notion |
| `[!DANS-LE-CODE]` | Où trouver la notion dans le dépôt de référence |
| `[!ANALOGIE]` | Comparaison avec la vie courante |

### 5.6 Sous Windows

Le livre est écrit pour un lecteur sous **Windows** avec **Docker Desktop**. Trois conséquences :

1. **Pas de `make`.** Le dépôt fournit un `api/Makefile` avec des raccourcis (`make up`, `make test`…), mais `make` n'est pas installé par défaut sous Windows. Le livre donne donc toujours la **commande Docker Compose complète**, par exemple `docker compose exec php php bin/console debug:router`. Le Makefile reste une excellente documentation : chaque cible y montre la vraie commande.
2. **Toutes les commandes PHP s'exécutent dans le conteneur.** Tu n'as pas besoin d'installer PHP ni Composer sur Windows. C'est voulu : `vendor/` et `var/` vivent dans des **volumes Docker**, parce que le partage de fichiers Windows → Linux est très lent (pendant la construction de Fety, on a mesuré environ 5 secondes par requête avec tout dans le partage, contre 0,2 seconde avec les volumes ; détails au Module 1).
3. **Les fins de ligne.** Git sous Windows peut convertir les fins de ligne `LF` en `CRLF`. Un script shell en `CRLF` casse dans un conteneur Linux (message typique : `/bin/sh^M: bad interpreter` ou `exec format error`). Le Module 1 te montre comment l'éviter.

Les commandes du livre fonctionnent dans **PowerShell** et dans **Git Bash**. Quand une syntaxe diffère, le livre le précise.

## 6. Préparer ton poste de travail

Le Module 1 crée ton dépôt `fety-tuto`. Avant cela, vérifie que ta machine est prête. C'est le premier « point de contrôle » du livre.

### 6.1 Les logiciels

| Logiciel | Pourquoi | Vérification |
|---|---|---|
| Git | Versionner ton travail, lire la référence | `git --version` |
| Docker Desktop (moteur WSL 2) | Faire tourner PHP, PostgreSQL, Mailpit | `docker version` et `docker compose version` |
| Node.js 20 ou plus + npm | Le front React (Module 10) | `node --version` |
| Un éditeur (VS Code ou PhpStorm) | Écrire le code | — |
| Un client HTTP (navigateur + Swagger, ou `curl`) | Tester l'API | `curl --version` |

Lance chaque commande de vérification dans un terminal :

```bash
git --version
docker version
docker compose version
node --version
```

Résultat attendu (les numéros peuvent être plus récents) :

```text
git version 2.4x.x.windows.1
Client: ...
 Version:           2x.x.x
Server: Docker Desktop ...
Docker Compose version v2.x.x
v20.x.x   (ou plus)
```

> [!ATTENTION]
> Si `docker version` affiche la partie `Client` mais une erreur pour `Server` (« error during connect » ou « The system cannot find the file specified »), c'est que Docker Desktop n'est pas démarré. Lance-le depuis le menu Démarrer et attends que la baleine en bas à droite soit stable. Si `docker compose version` échoue alors que `docker-compose version` (avec tiret) fonctionne, ta version est trop ancienne : le livre utilise **Compose v2** (`docker compose`, avec un espace).

### 6.2 La mémoire de Docker

FrankenPHP, PostgreSQL, Mailpit et un worker tiennent sans problème dans 2 Go. Si ta machine a 8 Go de RAM, laisse Docker Desktop utiliser au moins 4 Go (par défaut, WSL 2 en prend jusqu'à la moitié de la mémoire, c'est suffisant).

### 6.3 Les ports

Fety utilise ces ports sur ta machine. Vérifie qu'aucun autre programme ne les occupe :

| Port | Service | Remarque |
|---|---|---|
| 8000 | API (FrankenPHP) | `http://localhost:8000/api` |
| 55432 | PostgreSQL | port inhabituel exprès, pour ne pas gêner un PostgreSQL déjà installé sur 5432 |
| 8025 | Interface web de Mailpit | réglable par la variable `MAILPIT_PORT` |
| 5173 | Front Vite | Module 10 |

> [!NOTE]
> Le port de Mailpit est réglable parce que c'est arrivé pendant la construction de Fety : un autre projet (avec son propre Mailpit) occupait déjà le port 8025, et `docker compose up` échouait avec « port is already allocated ». La solution, visible dans `api/compose.yaml`, est `"${MAILPIT_PORT:-8025}:8025"` : 8025 par défaut, une autre valeur si tu la fournis. `api/README.md` le documente : `MAILPIT_PORT=8026 docker compose up -d --wait`.

### 6.4 Où ranger les projets

Range tes projets sur un disque local (par exemple `D:\Projects`), **pas** dans un dossier synchronisé (OneDrive, Google Drive, Dropbox). Les outils de synchronisation se battent avec Docker et Git pour les mêmes fichiers et provoquent des erreurs étranges (fichiers verrouillés, conflits fantômes).

## 7. Les rappels du Tome 1 nécessaires

Le Tome 2 suppose que tu maîtrises les notions ci-dessous. Pour chacune, un rappel court. Si l'une d'elles te semble floue, relis le module indiqué **avant** de commencer le Module 1.

### 7.1 Git (rappel — Tome 1, Module 1)

Un **dépôt** contient l'historique du projet. Un **commit** enregistre une photo de l'état des fichiers. Une **branche** est une ligne de travail ; `main` est la branche principale. Les commandes de base : `git status`, `git add`, `git commit -m "..."`, `git log --oneline`, `git switch -c nom` (créer une branche), `git diff`. Tu dois être à l'aise avec elles, car tu vas créer une branche par exercice.

### 7.2 Docker et Compose (rappel — Tome 1, Module 2)

Une **image** est un modèle figé ; un **conteneur** en est une instance qui tourne. Un **volume** stocke des données qui survivent à la suppression du conteneur. Un **bind mount** monte un dossier de ta machine dans le conteneur. `docker compose up -d` démarre les services en arrière-plan ; `docker compose exec php <commande>` exécute une commande dans le service `php` déjà démarré ; `docker compose logs -f` suit les journaux ; `docker compose down` arrête tout.

### 7.3 PHP moderne (rappel — Tome 1, Module 3)

Classes, interfaces, **namespaces** et autoload **PSR-4** (`App\` correspond à `src/`), **typage** des paramètres et des retours, `declare(strict_types=1);`, **attributs** (`#[Route(...)]`), **enums** (`enum OrderStatus: string { case Paid = 'paid'; }`), **promotion de propriétés** dans le constructeur (`public function __construct(private Foo $foo) {}`). Le code de Fety utilise tout cela partout.

### 7.4 Symfony (rappel — Tome 1, Module 4)

Le **Kernel** démarre l'application. Le **conteneur de services** crée les objets pour toi ; l'**autowiring** devine quoi injecter d'après les types du constructeur. Les **bundles** ajoutent des fonctionnalités ; **Symfony Flex** installe un paquet et sa configuration de base (sa **recette**) avec un simple `composer require`. La console : `bin/console debug:router`, `debug:container`, `cache:clear`. Les **environnements** `dev`, `test`, `prod` et les fichiers `.env`.

### 7.5 Doctrine (rappel — Tome 1, Module 5)

Une **entité** est une classe mappée sur une table par des attributs (`#[ORM\Entity]`, `#[ORM\Column]`). L'**EntityManager** suit les objets : `persist()` les prépare, `flush()` écrit en base dans une transaction. Les **repositories** cherchent des objets. Les **migrations** sont des fichiers PHP versionnés qui modifient le schéma (`make:migration`, `doctrine:migrations:migrate`). Les relations `ManyToOne` / `OneToMany`.

### 7.6 API Platform et JWT (rappel — Tome 1, Modules 6 et 7)

`#[ApiResource]` sur une classe expose des **opérations** (`Get`, `GetCollection`, `Post`, `Patch`, `Delete`). Les **groupes de sérialisation** choisissent les champs lus et écrits. Un **JWT** est un jeton signé envoyé dans l'en-tête `Authorization: Bearer ...` ; l'API le vérifie sans session. Au Module 3, tu iras beaucoup plus loin : refresh token, rotation, détection de rejeu.

### 7.7 React et TypeScript (rappel — Tome 1, Modules 9, 10 et 11)

Composants, props, `useState`, `useEffect`, contexte, appels `fetch`, routes avec React Router, types TypeScript pour les réponses de l'API. Le Module 10 ajoute TanStack Query et un client HTTP plus robuste.

### 7.8 Tests et CI (rappel — Tome 1, Modules 13 et 14)

Un **test unitaire** vérifie une classe isolée ; un **test fonctionnel** (ou d'API) envoie une vraie requête HTTP à l'application. `assertSame`, `assertCount`, codes HTTP attendus. Une **CI** (intégration continue) lance les tests à chaque `push`. Le Module 9 en fait une chaîne complète : style, analyse statique, audit de sécurité, couverture, image de production.

> [!ASTUCE]
> Fais l'exercice 0.6 ci-dessous : il te fait évaluer honnêtement chacun de ces rappels. Mieux vaut perdre une heure maintenant à relire un module du Tome 1 que trois heures plus tard bloqué sur une notion de base.

## 8. Tester ce qu'on a construit

Dans ce module, on n'a rien construit… mais on peut **vérifier** deux choses : que ta machine est prête (section 6) et que tu sais naviguer dans le dépôt de référence. Fais ce petit parcours, dans l'ordre.

1. Ouvre un terminal dans `D:\Projects\fety`.
2. Lance `git status`. Résultat attendu : ta branche, et aucune modification à valider (ou seulement le dossier `formation/` si tu lis ce livre depuis le dépôt).
3. Lance `git log --oneline | Select-Object -Last 1` (PowerShell) ou `git log --oneline | tail -1` (Git Bash). Résultat attendu :

```text
e10a826 chore (API): bootstrap symfony 8.1 + API Plateform 5
```

4. Lance `git show e10a826 --stat` et vérifie la dernière ligne : `68 files changed, 17655 insertions(+)`.
5. Lance `git show e10a826:api/README.md` : tu dois lire le README de l'API tel qu'il était à l'étape 1. Compare avec `api/README.md` actuel : les sections « Authentification », « Catalogue », « Statistiques » et « Intégration continue » ont été ajoutées au fil des étapes. Un README vivant, qui grandit avec le projet, est une très bonne pratique.

Si ces cinq étapes passent, tu es prêt pour le Module 1.

## Ce qu'un recruteur peut te demander

**1. « Présente-moi Fety en une minute. »**
C'est une billetterie événementielle : des organisateurs publient des événements avec plusieurs types de billets, des clients commandent, paient par Stripe et reçoivent des billets PDF avec QR code, scannés à l'entrée. Techniquement : API Symfony 8.1 + API Platform 5 sur FrankenPHP, PostgreSQL, Messenger pour l'asynchrone, front React. Les points forts sont l'anti-survente sous forte concurrence, les webhooks de paiement idempotents et les statistiques en cache invalidées après commit.

**2. « Pourquoi FrankenPHP plutôt que Nginx + PHP-FPM ? »**
Un seul conteneur au lieu de deux, une configuration Caddy très courte, et surtout le mode worker en production : l'application Symfony reste chargée en mémoire entre les requêtes, ce qui évite de redémarrer le noyau à chaque appel. En contrepartie, il faut surveiller l'état partagé et la mémoire (nombre de workers).

**3. « Pourquoi un worker séparé ? »**
Pour ne pas faire attendre le client. Envoyer un e-mail, générer un PDF ou rembourser chez Stripe peut prendre plusieurs secondes ou échouer temporairement. On met un message en file, la requête répond tout de suite, et le worker traite le message avec des réessais automatiques et une file des échecs.

**4. « Comment évites-tu de vendre plus de places qu'il n'y en a ? »**
Par une mise à jour atomique en base : on incrémente le compteur de places bloquées seulement si le quota le permet, dans la même requête SQL, et une contrainte `CHECK` en base sert de filet de sécurité. Si la requête ne modifie aucune ligne, il n'y a plus de place : on répond 409. Détail au Module 5.

**5. « Pourquoi PostgreSQL pour tout (file de messages, cache) ? »**
Pragmatisme : une seule brique d'infrastructure à héberger, gratuite chez Neon, et transactionnelle. Pour un trafic modeste, c'est largement suffisant ; si la charge augmentait, on pourrait passer Messenger sur RabbitMQ ou le cache sur Redis en changeant un DSN, sans toucher au code métier.

**6. « Pourquoi garder le JWT en mémoire côté front ? »**
Parce que `localStorage` est lisible par n'importe quel script de la page : une faille XSS suffirait à voler le jeton. En mémoire, le JWT disparaît au rechargement ; on le récupère grâce au refresh token stocké dans un cookie httpOnly, illisible par JavaScript. Le front et l'API partagent la même origine (proxy Vite, rewrites Vercel), donc le cookie est envoyé naturellement.

**7. « Qu'est-ce qu'un monorepo et pourquoi l'avoir choisi ? »**
Un seul dépôt pour l'API, le front, la CI et le déploiement. Une fonctionnalité qui touche les deux côtés tient dans un seul commit ; les pipelines filtrent par dossier pour ne redéployer que ce qui a changé.

## Résumé du module

- **Fety** est une billetterie : clients (`ROLE_CUSTOMER`), organisateurs (`ROLE_ORGANIZER`), administrateurs (`ROLE_ADMIN`).
- Le parcours client : catalogue → commande (places bloquées 15 minutes) → paiement (Stripe ou démo) → webhook → billets PDF + QR → scan à l'entrée.
- Deux **machines à états** (`api/config/packages/workflow.yaml`) protègent les cycles de vie des événements et des commandes.
- L'architecture : front React (même origine via proxy), API FrankenPHP + Symfony 8.1 + API Platform 5, worker Messenger, PostgreSQL 16 (données, file, cache), Mailpit en dev, Stripe en option.
- En production : Vercel → Render (API + worker dans un conteneur) → Neon.
- Chaque brique a une raison : le livre t'apprend à l'expliquer.
- Méthode : tu tapes dans `D:\Projects\fety-tuto`, tu compares avec `D:\Projects\fety` ; une étape = un commit (`e10a826` … `0ee2850`, plus `cced2cd`).
- Outils Git du lecteur : `git log --oneline`, `git show <hash> --stat`, `git diff <hash>~1 <hash> -- <chemin>`, `git show <hash>:<chemin>`, `git switch --detach <hash>`.
- Sous Windows : pas de `make`, tout dans le conteneur, attention aux fins de ligne.

## Mémo des commandes

| Commande | Effet |
|---|---|
| `git log --oneline` | Historique condensé |
| `git show <hash> --stat` | Fichiers modifiés par un commit |
| `git diff <hash>~1 <hash> -- <chemin>` | Détail des modifications d'un commit, limité à un chemin |
| `git show <hash>:<chemin>` | Contenu d'un fichier à un commit donné |
| `git switch --detach <hash>` / `git switch -` | Consulter un ancien état / revenir |
| `docker version`, `docker compose version` | Vérifier Docker et Compose v2 |
| `git --version`, `node --version` | Vérifier Git et Node |

## Exercices

### Exercice 0.1 — Le parcours de Hery au tableau ⭐

**Objectif** : savoir raconter le parcours client et le relier aux endpoints.

**Consignes** :
1. Sans regarder le module, écris sur une feuille les 7 étapes du parcours client (de la recherche au scan).
2. Pour chaque étape, note la méthode HTTP et l'URL de l'endpoint correspondant.
3. Compare avec la section 2.2 et avec le tableau « Parcours » de `front/README.md`.

**Vérification** : tu as au moins 7 endpoints corrects, dont `POST /api/orders` et `POST /api/events/{id}/scan`.

### Exercice 0.2 — Les transitions interdites ⭐

**Objectif** : comprendre ce qu'apporte une machine à états.

**Consignes** :
1. Relis `api/config/packages/workflow.yaml`.
2. Pour chacune de ces situations, dis si la transition existe, et sinon ce que cela empêche : (a) payer une commande `expired` ; (b) rembourser une commande `pending` ; (c) annuler un événement `draft` ; (d) republier un événement `cancelled` ; (e) terminer (`complete`) un événement `draft`.

**Vérification** : une seule de ces cinq transitions est autorisée.

### Exercice 0.3 — Explorer l'étape 1 dans l'historique ⭐

**Objectif** : maîtriser `git show` sur le dépôt de référence.

**Consignes** :
1. Dans `D:\Projects\fety`, affiche la liste des fichiers du commit `e10a826`.
2. Affiche le contenu de `api/config/packages/messenger.yaml` **à ce commit**, puis dans l'état actuel du dépôt.
3. Note une différence importante entre les deux versions.

**Indice** : `git show <hash>:<chemin>` ; l'état actuel se lit simplement dans ton éditeur.

**Vérification** : tu sais dire quels transports existaient à l'étape 1.

### Exercice 0.4 — Qui a changé `compose.yaml` ? ⭐⭐

**Objectif** : retrouver dans l'historique la trace d'un piège réel.

**Consignes** :
1. Affiche les différences de `api/compose.yaml` entre `e10a826` et l'état actuel (`HEAD`).
2. Identifie les deux modifications et explique, pour chacune, le problème réel qu'elle corrige.
3. Trouve dans quel(s) commit(s) elles ont été introduites.

**Indice** : `git diff e10a826 HEAD -- api/compose.yaml` puis `git log --oneline -- api/compose.yaml`.

**Vérification** : tu cites le port de Mailpit et le healthcheck du worker.

### Exercice 0.5 — Redessine l'architecture ⭐⭐

**Objectif** : fixer l'architecture en mémoire.

**Consignes** :
1. Sans regarder la section 3.2, dessine (sur papier ou en ASCII dans un fichier hors dépôt) l'architecture de développement : navigateur, front, API, worker, base, Mailpit, Stripe.
2. Ajoute sur chaque flèche le protocole ou la nature de l'échange (HTTP, SQL, SMTP, webhook).
3. Dessine ensuite l'architecture de production et entoure ce qui change.

**Vérification** : ton schéma contient deux processus PHP distincts et indique que le front et l'API partagent la même origine.

### Exercice 0.6 — Autodiagnostic Tome 1 ⭐⭐

**Objectif** : repérer tes lacunes avant de commencer.

**Consignes** :
1. Pour chacun des huit rappels de la section 7, note-toi de 0 (je ne sais pas) à 3 (je sais l'expliquer et le faire sans aide).
2. Pour chaque note inférieure à 2, écris une question précise que tu te poses.
3. Planifie la relecture du module du Tome 1 correspondant.

**Vérification** : tu as un tableau de 8 lignes, et un plan de relecture daté si au moins une note est inférieure à 2.

### Exercice 0.7 — Associer problèmes et composants ⭐⭐

**Objectif** : relier un besoin métier à la bonne brique technique.

**Consignes** : pour chacune de ces demandes, nomme le composant (ou la bibliothèque) de Fety qui y répond, et le module où tu le construiras :
(a) « Les e-mails de confirmation ne doivent pas ralentir le paiement. »
(b) « On ne peut pas publier un événement annulé. »
(c) « Un pirate ne doit pas tester 10 000 mots de passe par minute. »
(d) « Toutes les minutes, libérer les places des commandes non payées. »
(e) « Le tableau de bord organisateur doit s'afficher vite même avec beaucoup de commandes. »
(f) « Un organisateur ne doit pas modifier l'événement d'un autre. »

**Vérification** : six associations correctes.

### Exercice 0.8 — Ton pitch d'entretien ⭐⭐⭐

**Objectif** : produire une présentation orale de Fety, que tu amélioreras à chaque module.

**Consignes** :
1. Rédige (hors dépôt) un texte de 150 à 200 mots qui présente Fety : le besoin, les utilisateurs, l'architecture, et **trois** défis techniques avec une phrase de solution chacun.
2. Ajoute une liste de 5 questions qu'un recruteur pourrait te poser après ce pitch.
3. Chronomètre-toi en le disant à voix haute : il doit tenir en 90 secondes.
4. Garde ce fichier : à la fin de chaque module, ajoute une ligne « ce que je sais maintenant expliquer ».

**Vérification** : le texte cite au moins la concurrence (anti-survente), l'idempotence des webhooks et le traitement asynchrone, et tient en 90 secondes.

## Corrigés

### Corrigé 0.1

| Étape | Endpoint |
|---|---|
| 1. Catalogue | `GET /api/events` (avec filtres `q`, `category`, `city`, `startsAt[...]`, `order[...]`, `page`) |
| 2. Fiche événement | `GET /api/events/{id}` |
| 3. Commande | `POST /api/orders` → commande `pending`, places bloquées |
| 4. Paiement | `POST /api/orders/{id}/checkout` (Stripe) ou `POST /api/orders/{id}/fake-payment` (démo) |
| 5. Confirmation | `POST /api/webhooks/{provider}` (appelé par le prestataire), puis le front interroge `GET /api/orders/{id}` |
| 6. Billets | `GET /api/me/tickets`, `GET /api/orders/{id}/tickets.pdf` |
| 7. Entrée | `POST /api/events/{id}/scan` |

Bonus : `POST /api/orders/{id}/cancel` pour annuler, `GET /api/me/orders` pour l'historique. Le webhook n'est pas appelé par le front mais par Stripe (ou par le worker dans le cas du paiement de démo, d'où la mention « confirmé par le worker » dans `front/README.md`).

### Corrigé 0.2

- (a) Payer une commande `expired` : **interdit**, `pay` part seulement de `pending`. Cela empêche de valider une commande dont les places ont été rendues et peut-être revendues ; le paiement tardif doit être remboursé.
- (b) Rembourser une commande `pending` : **interdit**, `refund` part seulement de `paid`. On ne rembourse pas ce qui n'a pas été encaissé.
- (c) Annuler un événement `draft` : **autorisé** (`cancel` part de `[draft, published]`).
- (d) Republier un événement `cancelled` : **interdit**, `publish` part seulement de `draft`. Des clients ont été remboursés : republier créerait une situation incohérente.
- (e) Terminer un événement `draft` : **interdit**, `complete` part seulement de `published`.

### Corrigé 0.3

```bash
cd D:\Projects\fety
git show e10a826 --stat
git show e10a826:api/config/packages/messenger.yaml
```

À l'étape 1, seul le transport `sync: 'sync://'` est actif ; `async` et `failed` sont en commentaire, et la section `routing` est vide. C'est la recette Flex par défaut, non modifiée. Dans l'état actuel, la configuration a été enrichie aux Modules 5 à 7 (transport asynchrone sur Doctrine, transport des échecs, routage des messages). Ouvre `api/config/packages/messenger.yaml` pour comparer en détail. Leçon : l'étape 1 installe les composants ; les étapes suivantes les configurent quand on en a besoin.

### Corrigé 0.4

```bash
git diff e10a826 HEAD -- api/compose.yaml
git log --oneline -- api/compose.yaml
```

Les deux modifications :

1. Service `mailer` : `"8025:8025"` devient `"${MAILPIT_PORT:-8025}:8025"`. Problème réel : un autre projet occupait déjà le port 8025 avec son propre Mailpit, et le démarrage échouait (« port is already allocated »). La variable permet de choisir un autre port sans modifier le fichier.
2. Service `worker` : ajout de `healthcheck: disable: true`. Problème réel : l'image hérite du `HEALTHCHECK` du `Dockerfile`, qui interroge Caddy sur le port 2019. Le worker ne lance pas Caddy (il exécute `messenger:consume`), donc il était marqué `unhealthy` en permanence. Le commentaire dans le fichier le dit : « The image's healthcheck probes Caddy (port 2019), which a consumer never starts. »

La commande `git log` te donne les commits concernés ; ces corrections sont arrivées après l'étape 1, en cours de construction (ce qui est normal : on découvre ces problèmes en utilisant la pile).

### Corrigé 0.5

Ton schéma doit ressembler à celui de la section 3.2. Points à vérifier :

- navigateur → front (HTTP, `localhost:5173`) ; front → API via le **proxy** Vite (`/api/*`, HTTP) ;
- API (`php`) → PostgreSQL (SQL) ; API → Mailpit (SMTP) seulement si un envoi est synchrone, sinon c'est le worker qui envoie ;
- worker → PostgreSQL (SQL : il lit la file de messages et écrit) ; worker → Mailpit (SMTP) ;
- Stripe → API (HTTP, webhook `POST /api/webhooks/stripe`) ; API → Stripe (HTTPS, création de session, remboursement).

En production (section 3.2, second schéma) : le proxy Vite est remplacé par les **rewrites Vercel**, les conteneurs `php` et `worker` sont fusionnés en **un seul conteneur Render** (variable `RUN_WORKER` dans `render.yaml`), PostgreSQL est chez **Neon**, Mailpit disparaît (`MAILER_DSN=null://null` d'après `DEPLOY.md`).

### Corrigé 0.6

Il n'y a pas de « bonne » réponse unique ; voici un exemple de tableau :

| Rappel | Note | Question | Relecture |
|---|---|---|---|
| Git | 3 | — | — |
| Docker / Compose | 1 | Différence volume nommé / bind mount ? | Tome 1, Module 2, samedi |
| PHP moderne | 2 | — | — |
| Symfony | 2 | — | — |
| Doctrine | 1 | Quand `flush()` ouvre-t-il une transaction ? | Tome 1, Module 5, dimanche |
| API Platform / JWT | 2 | — | — |
| React / TS | 2 | — | — |
| Tests / CI | 1 | Différence test unitaire / test d'API ? | Tome 1, Module 13, lundi |

Priorité absolue avant le Module 1 : **Docker / Compose**. Le Module 1 en dépend entièrement.

### Corrigé 0.7

- (a) **Messenger** (transport asynchrone + worker) — Modules 5 et 7.
- (b) **Workflow** (`event_publishing` : `publish` part seulement de `draft`) — Modules 2 et 4.
- (c) **Login throttling / RateLimiter** — Module 3.
- (d) **Scheduler** (`RecurringMessage::every('1 minute', new ExpirePendingOrders())`) exécuté par le worker — Module 5.
- (e) **Cache taggé** sur PostgreSQL + requêtes SQL agrégées — Module 8.
- (f) **Voters** (`api/src/Security/Voter/EventVoter.php`) — Module 4.

### Corrigé 0.8

Exemple de pitch (environ 170 mots) :

« Fety est une billetterie événementielle que j'ai construite de zéro. Les organisateurs créent des événements avec plusieurs types de billets et des codes promo ; les clients commandent, paient par Stripe et reçoivent des billets PDF avec QR code, scannés à l'entrée. L'API est en Symfony 8.1 et API Platform 5, servie par FrankenPHP en mode worker, avec PostgreSQL et un worker Messenger ; le front est en React et TypeScript. Trois défis m'ont particulièrement appris. D'abord la concurrence : des centaines de clients peuvent viser les dernières places, donc la réservation est une mise à jour SQL atomique protégée par une contrainte CHECK. Ensuite l'idempotence : Stripe peut envoyer deux fois le même webhook, donc chaque notification est enregistrée une seule fois et traitée en tâche de fond, avec remboursement automatique des paiements tardifs ou en double. Enfin la performance : les statistiques des organisateurs sont des agrégats SQL mis en cache et invalidés précisément après le commit. Le tout est testé, analysé par PHPStan niveau 8 et déployé gratuitement sur Render, Neon et Vercel. »

Questions probables : « Comment testes-tu la concurrence ? », « Que se passe-t-il si le worker tombe ? », « Pourquoi invalider après le commit et pas avant ? », « Comment stockes-tu le refresh token ? », « Quelle est la limite de ton hébergement gratuit ? ». Tu sauras répondre à chacune à la fin du livre.
