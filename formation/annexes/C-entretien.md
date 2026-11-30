# Annexe C — Préparer un entretien avec Fety

Fety est ton meilleur argument en entretien : un projet complet, déployé, testé, dont tu peux expliquer **chaque** décision. Cette annexe t'aide à le présenter, puis à répondre aux questions techniques qu'on te posera presque à coup sûr.

## 1. Le pitch

### 1.1 En 30 secondes

> « Fety est une API de billetterie événementielle que j'ai construite avec Symfony 8 et API Platform 5, avec un front React. Les organisateurs publient des événements et suivent leurs ventes ; les clients achètent, paient par Stripe et reçoivent des billets PDF avec QR code, scannés à l'entrée. Le point fort, c'est la robustesse : pas de survente même sous forte charge, des webhooks de paiement idempotents, des tâches asynchrones avec Messenger, plus d'une centaine de tests et une CI sur GitLab et GitHub. C'est déployé sur Render, Neon et Vercel. »

### 1.2 En 2 minutes

1. **Le problème** (20 s) : vendre des places limitées à beaucoup de gens en même temps. Les vrais risques sont la survente, les paiements en double ou tardifs, et les places bloquées par des paniers abandonnés.
2. **L'architecture** (30 s) : API Symfony 8.1 / API Platform 5 servie par FrankenPHP en mode worker, PostgreSQL 16, Messenger sur transport Doctrine (pas d'infrastructure en plus), Scheduler pour l'expiration des commandes, front React 19 avec TanStack Query.
3. **Trois décisions dont je suis fier** (50 s) :
   - le stock est modifié uniquement par un `UPDATE … WHERE sold + n <= quota` : la base sérialise, deux acheteurs ne peuvent pas prendre la dernière place ;
   - les transitions de commande (payer, annuler, expirer, rembourser) passent par un workflow Symfony, dans une transaction qui verrouille la commande : un paiement qui arrive pendant l'expiration est traité correctement, et remboursé si besoin ;
   - les statistiques organisateur sont du SQL agrégé, mis en cache avec des tags, invalidé **après** le commit pour ne jamais remettre en cache des chiffres périmés.
4. **La qualité** (20 s) : PHPStan niveau 8, tests API et d'intégration avec horloge simulée, `composer audit` en CI qui a trouvé de vraies failles, image de production construite en CI.

## 2. Questions techniques probables

### Architecture et choix

**1. Pourquoi Symfony et API Platform plutôt qu'un framework plus léger ?**
API Platform génère le CRUD, la documentation OpenAPI, la pagination, les filtres et la validation ; je me concentre sur le métier (processors, voters). Symfony apporte des composants solides pour ce que Fety exige : Workflow, Messenger, Lock, RateLimiter, Scheduler.

**2. Pourquoi FrankenPHP ?**
Son mode worker garde l'application démarrée entre les requêtes : beaucoup plus rapide que PHP-FPM. Contrepartie : il faut des services sans état entre requêtes (d'où `ResetInterface` sur `StatsCacheInvalidator`) et surveiller la mémoire (2 workers pour tenir dans 512 Mo).

**3. Pourquoi Messenger sur Doctrine et pas RabbitMQ ?**
Pas d'infrastructure supplémentaire à héberger, et surtout : un message dispatché dans une transaction est écrit par la même connexion, donc validé ou annulé avec elle. C'est un outbox gratuit. Avec RabbitMQ, il faudrait un vrai outbox.

**4. Pourquoi des UUID v7 ?**
Pas d'identifiant devinable dans les URL, génération côté PHP (avant l'insert), et ordre chronologique (utile pour trier et pour les index B-tree, contrairement aux v4).

**5. Pourquoi stocker les dates en UTC ?**
Un événement a son propre fuseau (`timezone`). On stocke en UTC (type Doctrine personnalisé) et on convertit à l'affichage, y compris en SQL pour les ventes par jour (`AT TIME ZONE`).

### Concurrence

**6. Comment empêches-tu la survente ?**
`TicketTypeRepository::reserve()` fait un seul `UPDATE ticket_types SET sold = sold + :q WHERE id = :id AND sold + :q <= quota`. Si 0 ligne est modifiée, il n'y a plus de place. Une contrainte `CHECK (sold <= quota)` protège en dernier recours. Une lecture puis écriture en PHP survendrait.

**7. Et si le client double-clique sur « Réserver » ?**
`PlaceOrderProcessor` prend un verrou PostgreSQL (advisory lock) par client, non bloquant : la seconde requête reçoit 409. De plus, une règle refuse une seconde commande en attente pour le même événement.

**8. Que se passe-t-il si le paiement arrive au moment où la commande expire ?**
`OrderLifecycle` exécute chaque transition dans une transaction avec `refresh($order, PESSIMISTIC_WRITE)` : le second acteur attend, relit le statut et agit en conséquence. Si la commande a expiré, le paiement est classé « tardif » et un remboursement est mis en file.

**9. Pourquoi `refresh()` et pas `find()` avec un verrou ?**
`find()` ne recharge pas une entité déjà gérée par l'EntityManager : on aurait le verrou mais un statut périmé. `refresh()` relit la ligne et la verrouille.

**10. Pourquoi ne pas utiliser `wrapInTransaction()` ?**
En cas d'exception, il ferme l'EntityManager ; dans un worker qui traite des centaines de commandes, tout le reste échouerait. J'utilise la transaction DBAL manuelle.

**11. 409 ou 422 ?**
422 : la requête viole une règle métier liée à son contenu (code promo invalide, plus de places). 409 : conflit avec l'état actuel (commande déjà en cours). Un 403 est réservé aux droits.

### Paiement

**12. Comment rends-tu les webhooks idempotents ?**
Chaque événement reçu est enregistré dans `payment_events` avec son identifiant externe unique (`PaymentInbox`) ; un doublon est détecté et ignoré. La référence de paiement de la commande est aussi unique.

**13. Comment vérifies-tu qu'un webhook vient bien de Stripe ?**
Par la signature de l'en-tête, vérifiée avec le secret du webhook ; sinon 400. Le traitement lui-même est asynchrone (`ProcessPaymentEvent`), la réponse est immédiate.

**14. Quels cas tordus de paiement gères-tu ?**
Paiement tardif (commande expirée ou annulée), montant incorrect, double paiement par deux pages de paiement : tous donnent lieu à un remboursement automatique, avec une clé d'idempotence côté prestataire.

**15. Comment testes-tu sans Stripe ?**
Une interface `PaymentGateway`, un `StripeGateway` et un `FakeGateway`, sélectionnés via un service locator. Les tests et la démo utilisent le faux prestataire.

### Sécurité

**16. Où est stocké le JWT côté front ?**
En mémoire seulement, jamais en `localStorage` (lisible par un script injecté). Le refresh token est un cookie httpOnly, Secure, SameSite, limité au chemin `/api/auth`.

**17. Que se passe-t-il si un refresh token est volé ?**
Il est à usage unique et stocké haché. S'il est rejoué après usage, toute la session est révoquée (reuse detection).

**18. Comment gères-tu les droits ?**
`security` sur chaque opération pour le rôle, voters pour les droits sur un objet (`OrderVoter`), extensions Doctrine pour filtrer les collections (« mes commandes », événements visibles). Le propriétaire est toujours l'utilisateur connecté, jamais une valeur du corps de la requête.

**19. Pourquoi des DTO d'entrée ?**
Le client n'envoie que son intention (un panier) ; les prix, totaux et dates sont calculés par le serveur. Un test vérifie qu'un `totalCents` envoyé par le client est ignoré.

**20. Comment protèges-tu l'inscription et la connexion ?**
Rate limiter : 5 inscriptions par heure et par IP, throttling de 5 essais de connexion par minute.

### Données et performance

**21. Comment évites-tu le N+1 ?**
Jointures et `addSelect` dans les extensions Doctrine et les repositories, groupes de sérialisation qui n'embarquent que le nécessaire ; vérification du nombre de requêtes dans le profiler.

**22. Comment calcules-tu les statistiques ?**
En SQL agrégé via DBAL : `COUNT … FILTER`, `generate_series` pour les jours sans vente, `date_bin` pour les créneaux d'entrée. Une requête par bloc, quel que soit le nombre de commandes.

**23. Pourquoi invalider le cache après le commit ?**
Si on invalide avant, une requête concurrente peut recalculer les chiffres à partir des anciennes lignes et les remettre en cache. Les tags sont collectés par un listener Doctrine et invalidés à la réponse HTTP, à la fin d'un message ou d'une commande.

**24. Quel bug t'a le plus appris ?**
L'IRI de l'organisateur : la première opération `Get` d'une ressource fabrique l'IRI de ses objets. `/me` étant déclaré en premier sur `User`, tous les organisateurs avaient l'IRI `/api/me`. Corrigé dans `cced2cd` en réordonnant les opérations, avec un test.

### Asynchrone

**25. Qu'est-ce qui est asynchrone dans Fety, et pourquoi ?**
Les e-mails avec PDF (centaines de millisecondes), le traitement des webhooks, les remboursements, la fermeture des sessions de paiement, le règlement d'un événement annulé. La requête HTTP reste rapide et les échecs sont réessayés.

**26. Et si un message échoue ?**
Trois nouvelles tentatives avec délai croissant, puis transport `failed`, inspectable et rejouable (`messenger:failed:show` / `retry`).

**27. Comment fonctionne l'expiration des commandes ?**
Le Scheduler envoie `ExpirePendingOrders` chaque minute ; le handler expire chaque commande dans sa propre transaction courte. Le schedule est stateful : un worker redémarré rattrape une seule exécution manquée.

### Tests et CI

**28. Quelle est ta stratégie de tests ?**
Unitaires pour les règles d'entités, intégration (noyau + vraie base) pour les scénarios dans le temps avec horloge simulée, API pour les parcours HTTP complets. DAMA annule la transaction après chaque test.

**29. Un piège de test rencontré ?**
Le transport Messenger en mémoire est vidé quand le kernel redémarre entre deux requêtes : il faut exécuter le worker (`runWorker()`) juste après la requête. Autre piège : le client de test est partagé, `clientAs()` change l'identité de toutes les variables.

**30. Que fait ta CI ?**
Lint (CS-Fixer, YAML, Twig, conteneur), PHPStan 8, validation du schéma, `composer audit` (non bloquant), tests sur un vrai PostgreSQL avec couverture, build de l'image de production, poussée sur le registre depuis `main`. Même pipeline sur GitLab et GitHub.

**31. `composer audit` t'a-t-il servi ?**
Oui : il a détecté de vraies failles (Symfony 8.1.11, Twig 3.30), corrigées par une mise à jour de patch.

### Déploiement

**32. Comment est déployé Fety ?**
Front sur Vercel, API dans un conteneur FrankenPHP sur Render (avec le worker dans le même conteneur), PostgreSQL sur Neon. Vercel réécrit `/api/*` vers Render : même origine, donc le cookie de refresh fonctionne.

**33. Quelles limites de l'hébergement gratuit ?**
512 Mo de mémoire (2 workers PHP), mise en veille après 15 minutes (UptimeRobot), clés JWT régénérées à chaque déploiement, e-mails non envoyés par défaut.

### Conception (projet final)

**34. Comment ajouterais-tu une liste d'attente ?**
Une entité d'inscription ; `ReleaseHeldSeatsListener`, point de passage unique de la libération des places, met en file un message dans sa transaction ; un handler crée pour le premier inscrit une commande en attente avec un délai plus long et envoie un e-mail. Si elle n'est pas payée, elle expire et passe au suivant. Voir Module 12.

**35. Qu'améliorerais-tu ?**
Un outbox explicite si je change de transport, une file d'attente prioritaire sur le catalogue pour les inscrits, de l'observabilité (métriques, traces), des tests de charge automatisés à partir de `app:checkout:rush`.

## 3. Présenter Fety sur un CV et un portfolio

### 3.1 Sur le CV

Une entrée « Projets » courte, orientée résultats :

```text
Fety — billetterie événementielle (projet personnel, 2026)
Symfony 8.1, API Platform 5, PostgreSQL 16, Messenger, React 19, Docker, CI GitLab/GitHub
- API REST avec paiement Stripe, billets PDF/QR, contrôle d'accès et tableaux de bord
- Anti-survente par réservation atomique, verrous et workflow de commande
- Webhooks idempotents et remboursements automatiques des paiements tardifs
- 100+ tests (API, intégration), PHPStan niveau 8, CI avec couverture et build Docker
- Déployée : Vercel (front), Render (API), Neon (PostgreSQL)
```

Évite les listes de technologies sans contexte ; chaque ligne doit montrer un **problème résolu**.

### 3.2 Sur le portfolio / GitHub

- Un README racine clair : capture d'écran, lien de démo, comptes de démonstration (`client@fety.test` / `demo1234`), schéma d'architecture, commandes pour lancer le projet.
- Une section « Décisions techniques » qui reprend les trois décisions du pitch.
- Le badge de CI vert, et un historique de commits lisible (un commit par étape, messages explicites).
- La démo réveillée avant l'entretien (Render met ~50 s à démarrer).

### 3.3 Pendant l'entretien

- Aie le dépôt ouvert ; montre `TicketTypeRepository::reserve()`, `OrderLifecycle` et un test. Le code réel convainc plus qu'un discours.
- Parle des **erreurs** que tu as corrigées (IRI `/api/me`, invalidation de cache avant commit, transport vidé en test) : elles prouvent que tu as vraiment construit le projet.
- Si tu ne sais pas, dis comment tu chercherais (documentation, test qui reproduit, profiler).
