# Annexe A — Glossaire

Les termes sont classés par ordre alphabétique. Entre parenthèses : le module où la notion est expliquée en détail (M0 à M12 ; « T1 » = Tome 1).

**ACID** — Les quatre garanties d'une transaction de base de données : atomicité, cohérence, isolation, durabilité. (M5)

**Advisory lock (verrou consultatif)** — Verrou PostgreSQL posé sur un nombre arbitraire, sans lien avec une table ; utilisé par le composant Lock de Fety (`LOCK_DSN=postgresql+advisory://…`). (M5)

**Agrégat (SQL)** — Fonction qui résume plusieurs lignes : `COUNT`, `SUM`, `MAX`… combinée à `GROUP BY`. (M8)

**Anti-survente** — Garantie qu'on ne vend jamais plus de billets que le quota ; dans Fety, un `UPDATE … WHERE sold + n <= quota` atomique et une contrainte `CHECK`. (M2, M5)

**API Platform** — Framework qui expose des ressources REST/JSON-LD à partir d'attributs PHP (`#[ApiResource]`). (M4)

**ApiTestCase** — Classe de base des tests HTTP d'API Platform ; Fety l'étend dans `api/tests/Api/ApiTestCase.php`. (M3, M9)

**Atomique (opération)** — Qui s'exécute entièrement ou pas du tout, sans état intermédiaire visible. (M2, M5)

**Attribut PHP** — Métadonnée `#[...]` posée sur une classe, une propriété ou une méthode (`#[ORM\Entity]`, `#[AsMessageHandler]`). (M1)

**Audit trail** — Journalisation des transitions d'un workflow (`audit_trail` dans `workflow.yaml`). (M2)

**Autowiring** — Injection automatique des dépendances d'un service d'après les types de son constructeur. (M1)

**Bind mount** — Montage d'un dossier de l'hôte dans un conteneur ; très lent sous Windows/macOS pour `vendor/`. (M1)

**Blocklist (JWT)** — Liste des jetons d'accès révoqués avant expiration (déconnexion). (M3)

**Cache taggé** — Cache dont les entrées portent des étiquettes permettant d'en invalider plusieurs d'un coup (`event-…`, `organizer-…`). (M8)

**CHECK (contrainte)** — Règle vérifiée par la base à chaque écriture (`CHECK (sold >= 0 AND sold <= quota)`). (M2)

**CI/CD** — Intégration et livraison continues : pipeline automatique qui teste et construit le code à chaque push. (M9)

**Clock (composant)** — Horloge injectable (`ClockInterface`) qu'on peut figer en test avec `mockTime()`. (M2, M5)

**Cookie httpOnly** — Cookie illisible par JavaScript ; Fety y range le refresh token. (M3)

**Correlated subquery (sous-requête corrélée)** — Sous-requête qui référence une colonne de la requête englobante. (M8, M12)

**CORS** — Mécanisme du navigateur qui autorise ou non un site à appeler une API d'une autre origine (`nelmio_cors.yaml`). (M3, M10)

**CVE** — Identifiant public d'une faille de sécurité ; détectées par `composer audit`. (M9)

**DAMA DoctrineTestBundle** — Bundle qui enveloppe chaque test dans une transaction annulée à la fin. (M9)

**date_bin** — Fonction PostgreSQL qui regroupe des dates par intervalles fixes (créneaux de 15 min des entrées). (M8)

**DBAL** — Couche d'accès à la base de Doctrine, sous l'ORM ; utilisée pour les transactions manuelles et le SQL des stats. (M5, M8)

**Décoration (de service)** — Envelopper un service existant pour en modifier le comportement ; `AssignOwnerProcessor` compose le `PersistProcessor`. (M4)

**Dénormalisation** — Transformation d'un JSON entrant en objet PHP (l'inverse de la normalisation). (M4)

**Docker Compose** — Outil qui décrit et lance plusieurs conteneurs (`api/compose.yaml`). (M1)

**Dompdf** — Bibliothèque qui transforme du HTML en PDF (billets). (M7)

**DTO** — *Data Transfer Object* : objet simple qui porte les données d'une requête (`CreateOrderRequest`). (M3, M5)

**Entity Manager** — Service Doctrine qui suit les entités et écrit en base au `flush()`. (T1, M2)

**Entrypoint** — Script exécuté au démarrage du conteneur (attente de la base, migrations…). (M1, M11)

**Enum PHP** — Type énuméré (`OrderStatus`), mappé en colonne avec `enumType:`. (M2)

**Extension Doctrine (API Platform)** — Classe qui modifie la requête d'une collection ou d'un élément (visibilité, « mes commandes »). (M4)

**Factory (Foundry)** — Classe qui fabrique des entités de test avec des valeurs par défaut (`TicketTypeFactory`). (M2, M9)

**Failure transport** — Transport Messenger où atterrissent les messages en échec après les retries (`failed`). (M5)

**FakeGateway** — Prestataire de paiement simulé pour la démo et les tests. (M6)

**FILTER (SQL)** — Clause qui restreint un agrégat : `COUNT(*) FILTER (WHERE status = 'paid')`. (M8)

**Firewall** — Zone de sécurité Symfony avec son mode d'authentification (`security.yaml`). (M3)

**Fixtures** — Données de démonstration chargées en base (`AppFixtures`, stories). (M2, M11)

**Flex** — Plugin Composer qui installe et configure les paquets Symfony via des recettes. (M1)

**Foundry** — Bibliothèque de factories et de stories pour tests et fixtures. (M2)

**FrankenPHP** — Serveur d'applications PHP basé sur Caddy, avec mode worker. (M1, M11)

**generate_series** — Fonction PostgreSQL qui produit une suite de valeurs (jours sans ventes). (M8)

**Gesdinet** — Bundle des refresh tokens JWT. (M3)

**GHCR** — GitHub Container Registry, où la CI GitHub pousse l'image. (M9)

**Groupe de sérialisation** — Étiquette qui choisit les propriétés lues/écrites (`order:read`). (M4)

**Handler (Messenger)** — Classe qui traite un message (`#[AsMessageHandler]`). (M5)

**Healthcheck** — Commande qui indique si un conteneur est sain ; désactivé pour le worker. (M1, M11)

**Hexagonale (architecture)** — Organisation qui isole le domaine des détails techniques par des ports et adaptateurs ; `PaymentGateway` en est une application. (M6)

**Idempotence** — Propriété d'une opération qu'on peut répéter sans changer le résultat (webhooks). (M6)

**Identity map** — Registre de l'Entity Manager : une seule instance par ligne ; vidé par `clear()`. (M5, M12)

**In-memory transport** — Transport Messenger de test qui garde les messages en mémoire. (M5, M9)

**Inbox (pattern)** — Table qui enregistre chaque événement reçu pour ne le traiter qu'une fois (`PaymentInbox`). (M6)

**Invalidation de cache** — Suppression des entrées périmées ; dans Fety, après le commit. (M8)

**IRI** — Identifiant d'une ressource en JSON-LD (`/api/orders/0193…`). (M4, M8)

**JSON-LD / Hydra** — Format JSON enrichi d'API Platform (`@id`, `member`). (M4)

**JWT** — Jeton signé portant l'identité, valable 15 minutes dans Fety. (M3)

**Kernel (Symfony)** — Cœur de l'application ; redémarré entre deux requêtes de test. (M1, M9)

**Lexik JWT** — Bundle qui génère et vérifie les JWT. (M3)

**Listener** — Fonction appelée lors d'un événement (Doctrine, kernel, workflow). (M2, M6)

**Liste d'attente (waitlist)** — File de clients servis dans l'ordre quand des places se libèrent. (M12)

**Lock (composant)** — Verrous applicatifs partagés entre processus (`LockFactory`). (M5)

**Mailpit** — Faux serveur SMTP avec interface web, pour voir les e-mails en dev. (M1, M7)

**Marking store** — Façon dont un workflow lit/écrit l'état de l'objet (`method`, propriété `status`). (M2)

**Messenger** — Composant de messages et de files asynchrones. (M5)

**Middleware (Messenger)** — Couche autour du traitement d'un message (`InvalidateStatsMiddleware`). (M8)

**Migration** — Script versionné qui fait évoluer le schéma de la base. (T1, M2)

**Mode worker** — FrankenPHP garde l'application en mémoire entre les requêtes. (M1, M11)

**N+1** — Problème : une requête pour la liste, puis une par élément ; à remplacer par une jointure. (M4)

**Neon** — PostgreSQL hébergé utilisé en production. (M11)

**Normalisation** — Transformation d'un objet PHP en tableau/JSON. (M4)

**OpenAPI** — Description standard d'une API, affichée par Swagger UI. (M4)

**Optimistic / pessimistic lock** — Verrou optimiste (version) ou pessimiste (`SELECT … FOR UPDATE`). (M5)

**Outbox** — Table de messages écrite dans la transaction métier puis relayée ; le transport Doctrine en offre une version légère. (M6, M12)

**PCOV** — Extension PHP rapide de couverture de code, utilisée en CI. (M9)

**PESSIMISTIC_WRITE** — Mode de verrouillage Doctrine (`FOR UPDATE`) ; à utiliser avec `refresh()`. (M5)

**PHP-CS-Fixer** — Outil qui vérifie et corrige le style du code. (M1, M9)

**PHPStan** — Analyseur statique ; Fety est au niveau 8. (M1, M9)

**Processor (API Platform)** — Classe qui traite l'écriture d'une opération (`PlaceOrderProcessor`). (M3, M4)

**Provider (API Platform)** — Classe qui fournit les données d'une lecture (`EventStatsProvider`). (M3, M8)

**QR code** — Code-barres 2D imprimé sur le billet (endroid/qr-code). (M7)

**Query parameter filter** — Filtres déclarés par `QueryParameter` sur une opération (`q`, `category`…). (M4)

**Rate limiter** — Limite le nombre d'actions par période (inscription, connexion). (M3)

**Read model** — Modèle dédié à la lecture, calculé et non écrit (`EventStats`). (M8)

**Refresh token** — Jeton longue durée qui permet d'obtenir un nouveau JWT ; usage unique dans Fety. (M3)

**Render** — Hébergeur du conteneur de l'API (`render.yaml`). (M11)

**Retry strategy** — Règles de nouvelle tentative d'un message en échec (3 fois, délai ×3). (M5)

**Reuse detection** — Détection du rejeu d'un refresh token déjà utilisé : toute la session est révoquée. (M3)

**Rewrite (Vercel)** — Redirection interne de `/api/*` vers Render pour rester sur la même origine. (M11)

**SameSite** — Attribut de cookie qui limite son envoi depuis d'autres sites. (M3)

**Savepoint** — Point de sauvegarde dans une transaction, utilisé pour les transactions imbriquées. (M12)

**Scheduler** — Composant de tâches récurrentes (`App\Schedule`, expiration chaque minute). (M5)

**Security (attribut d'opération)** — Expression d'autorisation API Platform (`is_granted('ORDER_VIEW', object)`). (M4)

**Single flight** — Une seule requête de rafraîchissement partagée par tous les appels concurrents (front). (M10)

**Slug** — Version lisible d'un titre pour l'URL (`concert-mahaleo`). (M2)

**Soft delete** — Suppression logique : on marque la ligne au lieu de l'effacer. (M12)

**State machine** — Workflow où un objet n'a qu'un état à la fois (`order`, `event_publishing`). (M2)

**Story (Foundry)** — Scénario de données réutilisable (`DemoStory`). (M2)

**StrictMode (React)** — Mode de développement qui monte deux fois les composants. (M10)

**Stripe Checkout** — Page de paiement hébergée par Stripe. (M6)

**Swagger UI** — Interface web de documentation et d'essai de l'API. (M4)

**TanStack Query** — Bibliothèque React de cache et de synchronisation des requêtes. (M10)

**Tailwind CSS** — Framework CSS utilitaire (v4, `@utility`). (M10)

**Transaction** — Groupe d'écritures validé (`COMMIT`) ou annulé (`ROLLBACK`) ensemble. (T1, M5)

**Transition** — Passage d'un état à un autre dans un workflow (`pay`, `expire`). (M2)

**Transport (Messenger)** — Lieu où sont stockés les messages (`doctrine://`, `in-memory://`). (M5)

**Trusted proxies** — Proxies dont Symfony accepte les en-têtes `X-Forwarded-*`. (M11)

**UptimeRobot** — Service de surveillance qui appelle l'API pour la garder éveillée. (M11)

**UTC** — Temps universel ; toutes les dates de Fety sont stockées en UTC. (M2)

**UUID v7** — Identifiant unique ordonné dans le temps. (M2)

**Validation (contrainte)** — Règle sur un objet (`#[Assert\Range]`), erreur 422. (T1, M4)

**Vite** — Outil de build et serveur de dev du front, avec proxy vers l'API. (M10)

**Volume nommé** — Stockage géré par Docker ; Fety y met `vendor/` et `var/`. (M1)

**Voter** — Classe qui décide d'un droit sur un objet (`OrderVoter`). (M4)

**Webhook** — Requête envoyée par un service externe pour signaler un événement (paiement). (M6)

**Worker (Messenger)** — Processus long qui consomme les messages (`messenger:consume`). (M5, M11)

**Workflow (composant)** — Machine à états déclarée en YAML, avec gardes et listeners. (M2)

**409 Conflict** — Code HTTP : la requête entre en conflit avec l'état courant. (M5)

**422 Unprocessable Content** — Code HTTP : données bien formées mais règle métier violée. (M4, M5)
