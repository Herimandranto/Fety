# Module 3 — Authentification

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - expliquer ce qu'est un **JWT**, ce qu'il contient, et pourquoi on lui donne une durée de vie très courte ;
> - configurer **LexikJWTAuthenticationBundle** (durée, tolérance d'horloge, liste noire) ;
> - mettre en place des **refresh tokens** professionnels avec **Gesdinet** : usage unique, stockage haché, détection de rejeu, cookie `httpOnly` `Secure` `SameSite` limité à un chemin ;
> - organiser les **firewalls** Symfony (`login`, `api`), `json_login`, `login_throttling` ;
> - écrire une inscription propre : **DTO d'entrée** validé + **processor** API Platform + **rate limiter** ;
> - exposer le profil courant via `/api/me` et un **state provider** ;
> - changer un mot de passe et **révoquer toutes les sessions** ;
> - enrichir le JWT et la réponse de connexion avec un **listener** ;
> - écrire des tests HTTP complets avec une classe `ApiTestCase` maison.
>
> **Prérequis** : Modules 1 et 2 (+ Tome 1 Module « Sécurité et JWT »). **Durée estimée** : 7 à 9 heures. **Commit de référence** : `460b401`.

## 1. Pourquoi cette étape ?

Au Module 2, on a construit le modèle : des utilisateurs, des événements, des commandes. Mais l'API ne sait pas encore **qui** lui parle. Or presque toutes les règles de Fety en dépendent : seul un organisateur crée un événement, seul le client voit ses billets, seul un admin consulte un autre compte.

L'**authentification** répond à la question « qui es-tu ? ». L'**autorisation** (Module 4, avec les voters) répond à « as-tu le droit ? ». Ce module traite la première, et pose les bases de la seconde.

> [!NOTE]
> Rappel — Tome 1, Module Sécurité et JWT. Dans Sakafo, tu as utilisé un **JWT** (*JSON Web Token*) : après connexion, le serveur renvoie une chaîne signée que le client renvoie ensuite dans l'en-tête `Authorization: Bearer <jeton>`. Le serveur vérifie la signature et sait qui parle, sans session ni requête en base. Ici, on garde le principe, mais on le rend **robuste** pour la production.

### 1.1 Ce qui se passe si on fait naïvement

La version « tutoriel de blog » d'une authentification JWT ressemble à ceci : un JWT valable 30 jours, stocké dans le `localStorage` du navigateur, et c'est tout. Voyons les risques un par un.

**Un JWT ne se révoque pas.** Un JWT est **autoporteur** (*self-contained*) : sa validité se vérifie uniquement par sa signature et sa date d'expiration. Le serveur ne garde aucune trace des jetons émis. Si on te vole un JWT valable 30 jours, le voleur est toi pendant 30 jours. Même si tu changes ton mot de passe. Même si tu te déconnectes.

**Le `localStorage` est lisible par n'importe quel script de la page.** Une seule faille **XSS** (*Cross-Site Scripting* : un script malveillant injecté dans la page, par exemple via une dépendance npm compromise) suffit pour exfiltrer le jeton.

**Rien n'arrête un robot qui teste des mots de passe.** Sans limitation, un attaquant essaie 10 000 mots de passe courants par minute sur l'e-mail d'un organisateur.

**L'inscription peut être abusée** : création massive de comptes, injection de `"roles": ["ROLE_ADMIN"]` dans le JSON si on désérialise directement dans l'entité.

### 1.2 L'architecture qu'on va construire

```text
                         POST /api/auth/login {email, password}
  navigateur  ---------------------------------------------------->  API
              <----------------------------------------------------
                 200 { token: <JWT 15 min>, user: {...} }
                 Set-Cookie: refresh_token=<aléatoire>; HttpOnly; Secure;
                             SameSite=Lax; Path=/api/auth

  ... chaque appel :  Authorization: Bearer <JWT>  (JWT gardé en mémoire JS)

  ... toutes les ~15 min :
              POST /api/auth/refresh   (le cookie part tout seul)
              <- 200 { token: <nouveau JWT> }
                 Set-Cookie: refresh_token=<NOUVEAU>   (l'ancien est mort)
```

Les principes :

- **JWT court (15 min)** : s'il est volé, la fenêtre de nuisance est petite.
- **Refresh token long (30 jours)** mais **à usage unique**, **haché en base**, transporté dans un **cookie inaccessible au JavaScript**, envoyé **uniquement** aux routes `/api/auth`.
- **Détection de rejeu** : si un refresh token déjà utilisé revient, c'est qu'il a été volé ; on tue toute la session.
- **Liste noire** des JWT à la déconnexion et au changement de mot de passe.
- **Limitation de débit** (*rate limiting*) sur la connexion, le refresh et l'inscription.

À la fin, tu auras ces routes :

| Endpoint | Rôle |
|---|---|
| `POST /api/auth/register` | création de compte client ou organisateur (5/h par IP) |
| `POST /api/auth/login` | JWT 15 min + refresh token en cookie httpOnly (5 essais/min) |
| `POST /api/auth/refresh` | nouveau JWT ; le refresh token est renouvelé à chaque usage |
| `POST /api/auth/logout` | invalide le refresh token et met le JWT en liste noire |
| `GET/PATCH /api/me` | profil de l'utilisateur connecté |
| `POST /api/me/password` | changement de mot de passe, déconnecte toutes les sessions |

C'est le tableau que le commit `460b401` ajoute à `api/README.md`.

Crée ta branche :

```bash
cd D:/Projects/fety-tuto
git switch -c etape-03-auth
```

## 2. Les briques : JWT, refresh token, cookie

Avant la configuration, prenons le temps de bien comprendre les trois objets qu'on manipule.

### 2.1 Anatomie d'un JWT

Un JWT est formé de trois parties encodées en **base64url**, séparées par des points : `en-tête.charge-utile.signature`.

```text
eyJhbGciOiJSUzI1NiJ9 . eyJ1c2VybmFtZSI6ImxvdmFAZXhhbXBsZS5jb20iLC4uLn0 . Xk3...
     en-tête                         charge utile (payload)                signature
```

Décodée, la **charge utile** (*payload*) d'un JWT Fety ressemble à :

```json
{
  "iat": 1795600000,
  "exp": 1795600900,
  "roles": ["ROLE_ORGANIZER", "ROLE_USER"],
  "username": "orga@fety.test",
  "id": "0193a1b2-...",
  "name": "Hery Rakoto"
}
```

- `iat` (*issued at*) et `exp` (*expiration*) : horodatages Unix ; `exp - iat = 900` secondes, soit 15 minutes.
- `username` et `roles` : ajoutés par Lexik.
- `id` et `name` : ajoutés par **notre** listener (section 9).

> [!ATTENTION]
> La charge utile est **encodée**, pas **chiffrée**. N'importe qui peut la lire (essaie de coller un JWT sur un décodeur). La signature empêche seulement de la **modifier**. Ne mets jamais de secret dans un JWT (mot de passe, numéro de carte, adresse).

La **signature** est calculée avec la **clé privée** du serveur (algorithme RS256 : RSA + SHA-256) et vérifiée avec la **clé publique**. Ces clés ont été générées au Module 1 dans `api/config/jwt/` (`private.pem`, `public.pem`), et `api/.env` y fait référence :

```ini
###> lexik/jwt-authentication-bundle ###
JWT_SECRET_KEY=%kernel.project_dir%/config/jwt/private.pem
JWT_PUBLIC_KEY=%kernel.project_dir%/config/jwt/public.pem
JWT_PASSPHRASE=...
###< lexik/jwt-authentication-bundle ###
```

Si les fichiers `.pem` n'existent pas dans ton dépôt `fety-tuto`, génère-les :

```bash
docker compose exec php bin/console lexik:jwt:generate-keypair
```

Résultat attendu :

```text
 [OK] Done!
```

> [!ATTENTION]
> La clé privée ne doit **jamais** être commitée. Vérifie que `api/.gitignore` contient `/config/jwt/*.pem` (la recette Flex l'ajoute). Une clé privée qui fuit permet de fabriquer des JWT pour n'importe quel compte, y compris admin.

### 2.2 Le refresh token

Un **refresh token** est une simple chaîne aléatoire (128 caractères), sans signification, stockée en base dans la table `refresh_tokens` créée au Module 2. Il sert à **une seule chose** : obtenir un nouveau JWT sans redemander le mot de passe.

Contrairement au JWT, il est **révocable** : il suffit de supprimer ou d'invalider sa ligne en base. C'est le compromis classique :

| | JWT (access token) | Refresh token |
|---|---|---|
| Durée | 15 min | 30 jours (max 90 jours de session) |
| Vérification | signature, sans base | ligne en base |
| Révocable | non (sauf liste noire) | oui |
| Envoyé | à chaque requête API | uniquement à `/api/auth/refresh` et `/logout` |
| Stockage côté client | mémoire JavaScript | cookie httpOnly |

### 2.3 Les attributs du cookie

Un **cookie** est une petite donnée que le serveur demande au navigateur de garder et de renvoyer automatiquement. Ses attributs de sécurité sont essentiels :

- **`HttpOnly`** : le JavaScript de la page ne peut pas le lire (`document.cookie` ne le voit pas). Une faille XSS ne peut donc pas le voler.
- **`Secure`** : il n'est envoyé qu'en HTTPS. Pas d'interception sur un Wi-Fi public.
- **`SameSite=Lax`** : il n'est pas envoyé par une requête `POST` déclenchée depuis un autre site. C'est la protection contre le **CSRF** (*Cross-Site Request Forgery* : un site malveillant qui fait faire une action à ton navigateur à ton insu).
- **`Path=/api/auth`** : il n'est envoyé qu'aux URL qui commencent par `/api/auth`. Les centaines d'appels à `/api/events` ne le transportent pas : moins d'exposition, moins de bande passante.

> [!ANALOGIE]
> Le JWT est un **bracelet de festival** valable une journée : on le montre à chaque stand, personne n'appelle l'accueil pour vérifier. Le refresh token est le **ticket de vestiaire** : il reste au vestiaire (le cookie), ne sert qu'au comptoir de l'accueil (`/api/auth`), et l'accueil le déchire et t'en donne un neuf à chaque passage. Si quelqu'un présente un ticket déjà déchiré, l'accueil sait qu'il y a eu une copie et annule tout.

## 3. Configurer Lexik JWT

Ouvre `api/config/packages/lexik_jwt_authentication.yaml`. À l'issue du Module 1, il ne contenait que les clés. Le commit `460b401` le complète :

```yaml
lexik_jwt_authentication:
    secret_key: '%env(resolve:JWT_SECRET_KEY)%'
    public_key: '%env(resolve:JWT_PUBLIC_KEY)%'
    pass_phrase: '%env(JWT_PASSPHRASE)%'

    # Short-lived access token: the refresh token (30 days, rotated) renews it.
    token_ttl: 900
    clock_skew: 30

    # A JWT presented on logout is blocklisted until it expires.
    blocklist_token:
        enabled: true
        cache: cache.app

    # Documents POST /api/auth/login in the OpenAPI spec.
    api_platform:
        check_path: /api/auth/login
        username_path: email
        password_path: password
```

- **`token_ttl: 900`** : 15 minutes de vie (*TTL* = *time to live*). La valeur par défaut de Lexik est 3600 (1 h) ; on la réduit parce que le refresh token prend le relais.
- **`clock_skew: 30`** : tolérance de 30 secondes sur les horloges. Si le serveur qui vérifie a 10 secondes d'avance sur celui qui a signé (fréquent avec plusieurs machines), un jeton tout juste émis ne sera pas jugé « pas encore valide » ou « déjà expiré ».
- **`blocklist_token`** : à la déconnexion, l'identifiant du JWT (`jti`) est mis dans le cache `cache.app` jusqu'à son expiration. Un JWT en liste noire est refusé même si sa signature est valide. C'est ce qui permet de « révoquer » malgré tout un JWT, pour 15 minutes au plus. Le cache peut être stocké en base PostgreSQL (Module 8), donc partagé entre tous les workers.
- **`api_platform`** : documente la route de connexion dans la page Swagger (`/api/docs`), avec nos noms de champs `email` et `password`.

## 4. Configurer Gesdinet : des refresh tokens de niveau production

Le fichier `api/config/packages/gesdinet_jwt_refresh_token.yaml` passe d'une ligne à ceci :

```yaml
gesdinet_jwt_refresh_token:
    refresh_token_class: App\Entity\RefreshToken
    token_parameter_name: refresh_token

    # 30 days, renewed on each use, but a session never lives longer than 90 days.
    ttl: 2592000
    single_use: true
    max_session_lifetime: 7776000
    # At most 10 devices signed in at once (the oldest session is revoked).
    max_tokens_per_user: 10

    # Only a hash is stored: a database dump cannot be used to refresh.
    hash_tokens:
        enabled: true
        accept_stored_in_the_clear: false

    # A refresh token used twice = stolen: the whole session family is revoked.
    reuse_detection:
        enabled: true

    # Revoking a user's refresh tokens (password change) also kills their live JWTs.
    block_jwts_on_revocation:
        enabled: true
        ttl: 960 # > lexik token_ttl (900)

    rate_limiter:
        enabled: true
        limiter: limiter.token_refresh
        key: ip

    return_expiration: true

    # The refresh token travels in an httpOnly cookie scoped to /api/auth:
    # JavaScript can never read it (XSS-proof), and it is not sent to other endpoints.
    cookie:
        enabled: true
        same_site: lax
        path: /api/auth
        http_only: true
        secure: true
        remove_token_from_body: true

    api_platform:
        enabled: true
```

Chaque bloc est une décision de sécurité. Prenons-les dans l'ordre.

### 4.1 Durées : `ttl`, `single_use`, `max_session_lifetime`

- **`ttl: 2592000`** = 30 jours. Un utilisateur qui revient au moins une fois par mois reste connecté.
- **`single_use: true`** : chaque utilisation du refresh token en émet un **nouveau** et invalide l'ancien. On parle de **rotation** des refresh tokens. Un token volé et utilisé par l'attaquant rend celui du vrai utilisateur invalide (et vice versa) : le vol se voit.
- **`max_session_lifetime: 7776000`** = 90 jours. Avec la rotation, une session pourrait vivre éternellement (chaque refresh repousse l'échéance). Ce plafond force une vraie reconnexion avec mot de passe au moins tous les trois mois.
- **`max_tokens_per_user: 10`** : au plus dix appareils connectés. Au onzième, la session la plus ancienne est révoquée. Ça limite l'accumulation de sessions oubliées sur des ordinateurs publics.

### 4.2 `hash_tokens` : ne stocker qu'une empreinte

Avec `hash_tokens.enabled: true`, la table `refresh_tokens` ne contient **pas** le jeton, mais son **empreinte** (*hash*). Le client présente le jeton, le serveur le hache et compare. C'est exactement le principe des mots de passe.

Pourquoi ? Si un attaquant obtient une copie de la base (sauvegarde mal protégée, injection SQL), il ne peut pas utiliser les refresh tokens qu'elle contient. `accept_stored_in_the_clear: false` refuse aussi d'éventuels anciens jetons stockés en clair : on n'a pas d'historique à migrer, autant être strict.

### 4.3 `reuse_detection` : détecter le vol

Les refresh tokens issus d'une même connexion forment une **famille** (colonnes `family` et `family_valid` de la table, visibles dans la migration du Module 2). Avec `single_use`, chaque token de la famille ne sert qu'une fois.

Scénario d'attaque :

```text
 1. Lova se connecte                 -> token R1 (famille F)
 2. Un malware copie R1
 3. Lova rafraîchit                  -> R1 consommé, nouveau R2 (famille F)
 4. L'attaquant présente R1          -> R1 déjà utilisé = REJEU DÉTECTÉ
                                        -> toute la famille F est révoquée
 5. Lova rafraîchit avec R2          -> 401 : elle doit se reconnecter avec son mot de passe
```

L'attaquant n'obtient rien, et la victime est déconnectée : c'est désagréable, mais c'est le comportement sûr. Le test `testRefreshRotatesTheTokenAndDetectsReuse` (section 11) rejoue exactement ce scénario.

### 4.4 `block_jwts_on_revocation`

Quand on révoque les refresh tokens d'un utilisateur (changement de mot de passe, section 8), Gesdinet met aussi en liste noire ses JWT encore vivants pendant `ttl: 960` secondes. Le commentaire `# > lexik token_ttl (900)` est important : la durée du blocage doit **dépasser** la durée de vie d'un JWT, sinon un JWT émis juste avant la révocation pourrait survivre à son blocage.

### 4.5 `rate_limiter`

L'endpoint `/api/auth/refresh` est limité par adresse IP grâce au limiteur `token_refresh`, défini en section 6. Sans limite, un attaquant pourrait tenter des milliards de refresh tokens au hasard (vain avec 128 caractères aléatoires, mais il saturerait le serveur).

### 4.6 `cookie`

Le bloc `cookie` applique la section 2.3 : `http_only`, `secure`, `same_site: lax`, `path: /api/auth`. Et surtout **`remove_token_from_body: true`** : le refresh token n'apparaît **pas** dans le JSON de réponse. S'il y était, le JavaScript du front pourrait le lire, et tout l'intérêt du cookie `HttpOnly` disparaîtrait.

`return_expiration: true` ajoute au JSON la date d'expiration du refresh token : le front sait quand la session finira, sans pouvoir lire le token lui-même.

> [!NOTE]
> Avec `Path=/api/auth` et `SameSite=Lax`, le cookie n'est envoyé que si le front et l'API sont sur la **même origine** (ou un sous-domaine du même site). Au Module 10, le serveur de développement Vite servira de **proxy** vers l'API ; au Module 11, Vercel fera une réécriture d'URL (*rewrite*) pour que tout soit servi depuis le même domaine. C'est ce qui fait fonctionner le cookie en production.

### 4.7 La route du bundle

Le Module 2 avait laissé un fichier `api/config/routes/gesdinet_jwt_refresh_token.yaml` créé par la recette Flex :

```yaml
gesdinet_jwt_refresh_token:
    path: /api/token/refresh
```

Le commit le **supprime** : on déclare notre propre route `/api/auth/refresh` (section 5.3) pour que tout ce qui touche à l'authentification vive sous `/api/auth`, là où le cookie est envoyé.

```bash
git rm api/config/routes/gesdinet_jwt_refresh_token.yaml
```

## 5. Les firewalls

> [!NOTE]
> Rappel — Tome 1, Module Sécurité. Un **firewall** Symfony décrit **comment** on s'authentifie pour un ensemble d'URL (motif `pattern`). Pour chaque requête, Symfony prend le **premier** firewall dont le motif correspond. Le **provider** dit où trouver les utilisateurs. L'**access control** fixe des règles d'accès par chemin.

### 5.1 Le fichier complet

`api/config/packages/security.yaml` au commit `460b401` :

```yaml
security:
    password_hashers:
        Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface: 'auto'

    providers:
        app_user_provider:
            entity:
                class: App\Entity\User
                property: email

    role_hierarchy:
        ROLE_ORGANIZER: ROLE_USER
        ROLE_ADMIN: [ROLE_ORGANIZER, ROLE_USER]

    firewalls:
        dev:
            pattern: ^/(_profiler|_wdt)/
            security: false

        # POST /api/auth/login {email, password} → JWT (+ refresh token cookie)
        login:
            pattern: ^/api/auth/login$
            stateless: true
            provider: app_user_provider
            json_login:
                check_path: api_auth_login
                username_path: email
                password_path: password
                success_handler: lexik_jwt_authentication.handler.authentication_success
                failure_handler: lexik_jwt_authentication.handler.authentication_failure
            # Brute force protection: per e-mail+IP and per IP (rate limiter component)
            login_throttling:
                max_attempts: 5
                interval: '1 minute'

        api:
            pattern: ^/api
            stateless: true
            provider: app_user_provider
            entry_point: jwt
            jwt: ~
            refresh_jwt:
                check_path: /api/auth/refresh
                invalidate_token_on_logout: true
            logout:
                path: api_auth_logout

    # Fine-grained rules live on each API operation (security: "is_granted(...)").
    access_control:
        - { path: ^/api/auth/, roles: PUBLIC_ACCESS }
        - { path: ^/api/docs, roles: PUBLIC_ACCESS }

when@test:
    security:
        password_hashers:
            # Password hashers are resource-intensive by design to ensure security.
            # In tests, it's safe to reduce their cost to improve performance.
            Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface:
                algorithm: auto
                cost: 4 # Lowest possible value for bcrypt
                time_cost: 3 # Lowest possible value for argon
                memory_cost: 10 # Lowest possible value for argon
```

### 5.2 Ligne par ligne

**`password_hashers: ... 'auto'`** : Symfony choisit le meilleur algorithme disponible (bcrypt ou argon2id selon PHP). Combiné au `PasswordUpgraderInterface` du `UserRepository` (Module 2), les hashs sont mis à niveau automatiquement le jour où l'algorithme change. En test, le coût est abaissé au minimum : hacher un mot de passe en bcrypt coût 13 prend ~0,5 s, ce qui multiplié par des centaines de tests rendrait la suite insupportable.

**`providers.app_user_provider`** : les utilisateurs sont des entités `User`, cherchées par la propriété `email`. Le `setEmail()` du Module 2 normalise en minuscules ; la recherche du provider est sensible à la casse en PostgreSQL. Si un utilisateur tape `Lova@Example.com` à la connexion, le provider cherche `Lova@Example.com` et ne trouve rien. Garde ce point en tête pour l'exercice 3.3.

**`role_hierarchy`** : un organisateur **est aussi** un client ; un admin est aussi un organisateur. `is_granted('ROLE_USER')` est donc vrai pour tout le monde connecté.

**Le firewall `dev`** désactive la sécurité pour le profiler.

**Le firewall `login`** ne correspond qu'à **une** URL exacte (`^/api/auth/login$`). Il est **avant** `api` : sinon `^/api` l'avalerait.
- `stateless: true` : aucune session ; l'authentification n'est valable que pour cette requête.
- `json_login` : l'authentificateur Symfony qui lit `{"email": "...", "password": "..."}` dans le corps JSON, charge l'utilisateur et vérifie le hash. `check_path` est le **nom de route** `api_auth_login`.
- `success_handler` : en cas de succès, c'est Lexik qui répond, avec le JWT. Gesdinet se greffe dessus pour ajouter le cookie de refresh token.
- `failure_handler` : en cas d'échec, Lexik répond `401 {"code": 401, "message": "Invalid credentials."}`.
- `login_throttling` : **5 essais par minute**. Le composant limite à la fois par couple (e-mail + IP) et par IP seule. Il nécessite le composant `symfony/rate-limiter`.

**Le firewall `api`** couvre tout le reste de `/api`.
- `jwt: ~` : l'authentificateur Lexik lit l'en-tête `Authorization: Bearer ...`.
- `entry_point: jwt` : quand une ressource protégée est demandée sans jeton, c'est Lexik qui répond `401 JWT Token not found`, et non une redirection vers un formulaire.
- `refresh_jwt` : l'authentificateur Gesdinet, sur `/api/auth/refresh`. `invalidate_token_on_logout: true` invalide le refresh token à la déconnexion.
- `logout.path: api_auth_logout` : Symfony gère la déconnexion sur cette route. Lexik écoute l'événement de déconnexion pour mettre le JWT en liste noire.

**`access_control`** : tout `/api/auth/` (connexion, inscription, refresh) et la documentation sont publics. Le reste n'a pas de règle globale : chaque opération API Platform porte sa propre règle `security: "is_granted(...)"`. C'est plus précis qu'une règle par chemin (un même chemin `/api/events` peut être public en `GET` et réservé aux organisateurs en `POST`).

> [!ATTENTION]
> Si toutes tes requêtes de connexion répondent `401 JWT Token not found`, c'est que le firewall `api` a été déclaré **avant** `login` : le premier motif qui correspond gagne. Vérifie l'ordre avec `docker compose exec php bin/console debug:firewall`.

### 5.3 Des routes pour le firewall : AuthController

Les authentificateurs `json_login`, `refresh_jwt` et `logout` interceptent la requête **avant** tout contrôleur. Mais Symfony a quand même besoin que la **route existe** : sinon le routeur répond 404 avant même que le firewall ne s'en occupe (et `check_path: api_auth_login` doit désigner un nom de route réel).

Crée `api/src/Controller/AuthController.php` :

```php
<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * These routes only exist so the firewall can match them: the security
 * listeners (json_login, refresh_jwt, logout) answer before any controller runs.
 *
 * @see config/packages/security.yaml
 */
#[Route('/api/auth', name: 'api_auth_')]
final class AuthController extends AbstractController
{
    #[Route('/login', name: 'login', methods: ['POST'])]
    public function login(): never
    {
        throw new \LogicException('Intercepted by the "login" firewall (json_login).');
    }

    #[Route('/refresh', name: 'refresh', methods: ['POST'])]
    public function refresh(): never
    {
        throw new \LogicException('Intercepted by the "api" firewall (refresh_jwt).');
    }

    #[Route('/logout', name: 'logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepted by the "api" firewall (logout).');
    }
}
```

Le type de retour **`never`** (PHP 8.1) dit « cette fonction ne revient jamais normalement ». Si un jour une méthode est vraiment exécutée, c'est un bug de configuration du firewall : l'exception `LogicException` le signale bruyamment au lieu de renvoyer une réponse vide.

**Point de contrôle** :

```bash
docker compose exec php bin/console debug:router | grep api_auth
```

Résultat attendu :

```text
  api_auth_login     POST   ANY   ANY   /api/auth/login
  api_auth_refresh   POST   ANY   ANY   /api/auth/refresh
  api_auth_logout    POST   ANY   ANY   /api/auth/logout
```

(Sous PowerShell, remplace `| grep api_auth` par `| Select-String api_auth`.)

Tu peux maintenant tester la connexion à la main avec un compte de démo du Module 2 (`doctrine:fixtures:load` d'abord si besoin) :

```bash
curl -k -i -X POST https://localhost/api/auth/login -H "Content-Type: application/json" -d "{\"email\":\"client@fety.test\",\"password\":\"demo1234\"}"
```

Résultat attendu (extrait) :

```text
HTTP/2 200
set-cookie: refresh_token=...; expires=...; path=/api/auth; secure; httponly; samesite=lax
content-type: application/json

{"token":"eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9...","refresh_token_expiration":1797...}
```

L'option `-k` de curl accepte le certificat auto-signé de Caddy en local. Note que le JSON ne contient **pas** `refresh_token` : il est uniquement dans le cookie. Le champ `user` n'apparaît pas encore : il viendra avec le listener de la section 9.

## 6. Les limiteurs de débit

Crée `api/config/packages/rate_limiter.yaml` :

```yaml
framework:
    rate_limiter:
        # Refresh endpoint (see gesdinet_jwt_refresh_token.rate_limiter)
        token_refresh:
            policy: sliding_window
            limit: 30
            interval: '1 minute'

        # Account creation, per IP address
        registration:
            policy: sliding_window
            limit: 5
            interval: '1 hour'
```

Le composant **RateLimiter** compte les appels par clé (ici une adresse IP) et refuse au-delà d'une limite. Plusieurs **politiques** existent :

| Politique | Fonctionnement | Défaut |
|---|---|---|
| `fixed_window` | compteur remis à zéro à heure fixe | pic possible à la frontière (5 à 59 s + 5 à 01 s) |
| `sliding_window` | fenêtre glissante, pondère la fenêtre précédente | lisse, simple : notre choix |
| `token_bucket` | un « seau » se remplit à débit constant | autorise des rafales contrôlées |

Chaque limiteur déclaré crée un service `limiter.<nom>` : `limiter.token_refresh` est celui que Gesdinet utilise. Les compteurs sont stockés dans le cache applicatif.

> [!NOTE]
> 30 refresh par minute par IP, c'est large : plusieurs onglets ou plusieurs utilisateurs derrière la même box (fréquent à Madagascar avec le NAT des opérateurs mobiles) ne doivent pas être bloqués. La limite vise les abus massifs, pas l'usage normal. Pour l'inscription, 5 par heure suffit largement à une famille, et bloque un robot.

## 7. L'inscription : DTO, processor, rate limiter

### 7.1 Pourquoi un DTO ?

Avec API Platform, la tentation est d'exposer l'entité `User` en `POST /api/users` et de laisser la désérialisation remplir ses propriétés. Danger :

- le client pourrait envoyer `"roles": ["ROLE_ADMIN"]` ;
- il enverrait un mot de passe en clair dans une propriété censée contenir un **hash** ;
- les règles de validation de l'inscription (force du mot de passe, type de compte) n'ont rien à faire sur l'entité.

La solution : un **DTO** (*Data Transfer Object*), une petite classe qui décrit **exactement** ce que le client a le droit d'envoyer, avec sa propre validation. Un **state processor** transforme ensuite le DTO en entité.

> [!NOTE]
> Rappel — Tome 1, Module API Platform. Un **state provider** fournit les données d'une opération (lecture), un **state processor** les traite (écriture). Par défaut, API Platform utilise ceux de Doctrine. On peut les remplacer opération par opération.

### 7.2 RegistrationRequest

Crée `api/src/Dto/Auth/RegistrationRequest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Dto\Auth;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/auth/register. Never mapped directly onto the User entity:
 * the client cannot choose its roles or send a hashed password.
 */
final readonly class RegistrationRequest
{
    public const string CUSTOMER = 'customer';
    public const string ORGANIZER = 'organizer';

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Email]
        #[Assert\Length(max: 180)]
        public string $email = '',

        #[Assert\NotBlank]
        #[Assert\Length(min: 8, max: 4096)]
        #[Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM, message: 'Mot de passe trop faible : mélangez lettres, chiffres et symboles.')]
        #[Assert\NotCompromisedPassword(message: 'Ce mot de passe a fuité lors d\'une fuite de données connue, choisissez-en un autre.', skipOnError: true)]
        public string $password = '',

        #[Assert\NotBlank]
        #[Assert\Length(max: 80)]
        public string $firstName = '',

        #[Assert\NotBlank]
        #[Assert\Length(max: 80)]
        public string $lastName = '',

        #[Assert\Choice(choices: [self::CUSTOMER, self::ORGANIZER])]
        public string $accountType = self::CUSTOMER,

        #[Assert\When(
            expression: 'this.accountType === "organizer"',
            constraints: [new Assert\NotBlank(message: 'Le nom de l\'organisation est obligatoire pour un compte organisateur.')],
        )]
        #[Assert\Length(max: 120)]
        public ?string $organizationName = null,
    ) {
    }
}
```

Points remarquables :

- **`final readonly class`** : toutes les propriétés sont en lecture seule après construction. Un DTO est une donnée, pas un objet qui évolue. API Platform le construit via le constructeur (**promotion de propriétés** : les propriétés sont déclarées directement dans les paramètres).
- **Il n'y a pas de champ `roles`.** C'est ça, la vraie protection contre l'injection de rôles : si le client envoie `roles`, le champ est simplement ignoré. Le client choisit seulement un `accountType` parmi deux valeurs autorisées.
- **`Length(max: 4096)` sur le mot de passe** : sans maximum, un attaquant envoie un mot de passe de 10 Mo, et le hachage (volontairement lent) bloque un worker PHP. C'est une attaque par déni de service bon marché.
- **`PasswordStrength`** estime l'**entropie** (le nombre de combinaisons qu'il faudrait essayer) ; `STRENGTH_MEDIUM` refuse `azerty123` mais accepte `Tr0ub4dour&3-horse`.
- **`NotCompromisedPassword`** interroge l'API **Have I Been Pwned** avec la technique du **k-anonymat** : seuls les 5 premiers caractères du hash SHA-1 du mot de passe partent sur le réseau, jamais le mot de passe. `skipOnError: true` : si le service est injoignable (pas d'Internet dans le conteneur, panne), on n'empêche pas l'inscription.
- **`Assert\When`** : une contrainte conditionnelle. Le nom d'organisation n'est obligatoire **que** pour un compte organisateur. L'expression utilise le composant ExpressionLanguage (`this` = l'objet validé).

> [!ATTENTION]
> `NotCompromisedPassword` fait un appel HTTP sortant. En CI ou dans un conteneur sans accès réseau, sans `skipOnError: true`, tous tes tests d'inscription échoueraient de façon aléatoire. Garde cette option.

### 7.3 RegisterUserProcessor

Crée `api/src/State/Auth/RegisterUserProcessor.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\ValidatorInterface;
use App\Dto\Auth\RegistrationRequest;
use App\Entity\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * POST /api/auth/register: RegistrationRequest (validated DTO) → new User.
 *
 * @implements ProcessorInterface<RegistrationRequest, User>
 */
final readonly class RegisterUserProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private ValidatorInterface $validator,
        #[Target('registration')]
        private RateLimiterFactoryInterface $registrationLimiter,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): User
    {
        $this->throttle($context['request'] ?? null);

        $user = (new User())
            ->setEmail($data->email)
            ->setFirstName($data->firstName)
            ->setLastName($data->lastName);

        if (RegistrationRequest::ORGANIZER === $data->accountType) {
            $user->setRoles([User::ROLE_ORGANIZER])->setOrganizationName($data->organizationName);
        }

        // Entity constraints (UniqueEntity on email...) → 422 with a proper violation list.
        $this->validator->validate($user);

        $user->setPassword($this->passwordHasher->hashPassword($user, $data->password));

        try {
            $this->entityManager->persist($user);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Two simultaneous sign-ups with the same e-mail: the unique index wins.
            throw new ConflictHttpException('Un compte existe déjà avec cet e-mail.');
        }

        return $user;
    }

    private function throttle(?Request $request): void
    {
        $limit = $this->registrationLimiter->create($request?->getClientIp() ?? 'unknown')->consume();

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - time(), 'Trop de créations de compte depuis cette adresse, réessayez plus tard.');
        }
    }
}
```

Lisons le déroulement d'une inscription :

1. **Avant** d'arriver ici, API Platform a désérialisé le JSON dans un `RegistrationRequest` et l'a **validé** : un mot de passe faible donne déjà un 422 sans jamais entrer dans `process()`.
2. **`throttle()`** consomme un jeton du limiteur `registration` pour l'IP du client. Au sixième appel de l'heure, `TooManyRequestsHttpException` produit une réponse **429 Too Many Requests** avec un en-tête **`Retry-After`** (le nombre de secondes à attendre). `#[Target('registration')]` choisit le bon limiteur parmi ceux déclarés (Symfony enregistre chaque limiteur sous un alias nommé).
3. On **construit** l'entité à partir des champs autorisés, en choisissant les rôles côté serveur.
4. On **valide l'entité** : c'est là que `#[UniqueEntity]` (Module 2) détecte un e-mail déjà pris et renvoie un **422** avec le joli message « Un compte existe déjà avec cet e-mail. ». Le `ValidatorInterface` d'API Platform lève une exception qu'API Platform transforme en liste de violations JSON.
5. On **hache** le mot de passe.
6. On persiste. Si deux inscriptions identiques arrivent **en même temps**, toutes deux passent l'étape 4 (aucune n'est encore en base), mais l'index unique fait échouer la seconde : on la transforme en **409 Conflict** propre plutôt qu'en erreur 500.

> [!NOTE]
> Tu retrouves le motif du Module 2 : **la validation applicative pour le confort** (un message clair dans 99,9 % des cas) et **la contrainte en base pour la garantie** (le 0,1 % de requêtes simultanées). Le Module 5 approfondira la différence entre 409 et 422.

> [!ATTENTION]
> `getClientIp()` derrière un proxy (Render, Vercel) renvoie l'IP du proxy, pas celle du client : tous les visiteurs partageraient le même compteur ! Il faut déclarer les **trusted proxies** pour que Symfony lise l'en-tête `X-Forwarded-For`. On le fera au Module 11.

## 8. Le profil courant : /api/me

### 8.1 Exposer User avec des opérations choisies

On transforme maintenant `User` en ressource API Platform, mais **uniquement** avec des opérations précises. Ajoute à `api/src/Entity/User.php` les imports et l'attribut `#[ApiResource]` (version du commit `460b401`) :

```php
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Dto\Auth\ChangePasswordRequest;
use App\Dto\Auth\RegistrationRequest;
// ...
use App\State\Auth\ChangePasswordProcessor;
use App\State\Auth\CurrentUserProvider;
use App\State\Auth\RegisterUserProcessor;
// ...
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['email'], message: 'Un compte existe déjà avec cet e-mail.')]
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
        new Get(
            uriTemplate: '/me',
            description: 'Profil de l\'utilisateur connecté.',
            security: "is_granted('ROLE_USER')",
            provider: CurrentUserProvider::class,
            name: 'me_get',
        ),
        new Patch(
            uriTemplate: '/me',
            description: 'Modifie le profil de l\'utilisateur connecté.',
            security: "is_granted('ROLE_USER')",
            denormalizationContext: ['groups' => ['me:update']],
            provider: CurrentUserProvider::class,
            // No {id} in the URI: API Platform would skip the provider by default.
            read: true,
            name: 'me_update',
        ),
        new Post(
            uriTemplate: '/me/password',
            status: 204,
            description: 'Change le mot de passe puis déconnecte toutes les sessions.',
            security: "is_granted('ROLE_USER')",
            input: ChangePasswordRequest::class,
            output: false,
            processor: ChangePasswordProcessor::class,
            name: 'me_password',
        ),
        // Canonical IRI of a user: readable by the user themself or an admin only.
        new Get(security: "is_granted('ROLE_ADMIN') or object == user"),
    ],
    normalizationContext: ['groups' => ['user:read']],
)]
class User implements UserInterface, PasswordAuthenticatedUserInterface
```

Et les **groupes de sérialisation** sur les propriétés :

```php
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['user:read'])]
    private Uuid $id;

    // email : #[Groups(['user:read'])]
    // roles : #[Groups(['user:read'])]

    /** Hashed password (never the plain one, never serialized). */
    #[ORM\Column]
    private string $password = '';

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    #[Groups(['user:read', 'me:update'])]
    private string $firstName = '';

    // lastName et organizationName : #[Groups(['user:read', 'me:update'])]
```

Décortiquons.

**Les groupes.** `normalizationContext: ['groups' => ['user:read']]` : à la **sortie** (normalisation), seules les propriétés du groupe `user:read` apparaissent dans le JSON. `password` n'a **aucun** groupe : il ne sort jamais. À l'**entrée** du `PATCH /me`, seul le groupe `me:update` est accepté : `firstName`, `lastName`, `organizationName`. Si le client envoie `email` ou `roles`, ils sont **ignorés**. Le test `testUserCanUpdateTheirNameButNotTheirRolesOrEmail` le vérifie.

**L'opération d'inscription** a `input: RegistrationRequest::class` : API Platform désérialise le corps dans le DTO, le valide, puis appelle notre processor, qui renvoie un `User`, sérialisé avec `user:read`. Le client reçoit son profil, sans mot de passe.

**`/me` n'a pas d'identifiant dans l'URL.** Pourquoi pas `/api/users/{id}` ? Parce qu'avec un identifiant dans l'URL, il faut vérifier à chaque fois que c'est bien le sien (sinon, faille **IDOR** — *Insecure Direct Object Reference* : accéder à l'objet d'un autre en changeant l'identifiant). `/me` se résout toujours vers l'utilisateur connecté : l'erreur devient **impossible**.

**`read: true` sur le `PATCH`.** API Platform appelle normalement le provider des opérations d'écriture uniquement s'il y a des variables d'URI à résoudre. Ici, il n'y en a pas : sans `read: true`, notre provider serait ignoré et le `PATCH` partirait d'un objet vide.

**`output: false` et `status: 204`** sur le changement de mot de passe : pas de corps de réponse, juste « c'est fait ».

**La dernière opération `Get`** est l'opération canonique `/api/users/{id}`. Elle est nécessaire : API Platform a besoin d'une opération d'item « classique » pour construire l'**IRI** (`@id`) d'un utilisateur quand il apparaît ailleurs (l'organisateur d'un événement, au Module 4). Sa règle `is_granted('ROLE_ADMIN') or object == user` limite la lecture à l'utilisateur lui-même et aux admins.

> [!ATTENTION]
> **Piège réel rencontré pendant la construction de Fety** : API Platform fabrique l'IRI des objets à partir de la **première** opération `Get` déclarée. Ici, `/me` est déclarée avant `/api/users/{id}`. Conséquence, découverte plus tard (Module 8) : l'organisateur de **chaque** événement avait pour IRI `/api/me` ! Le correctif `cced2cd` déplace l'opération canonique `new Get(security: ...)` **en première position** des `Get`, avec ce commentaire :
>
> ```php
>         // Canonical IRI of a user: readable by the user themself or an admin only.
>         // Must be the FIRST Get: API Platform builds the @id of every User
>         // (e.g. an event's organizer) from the first item operation; /me first
>         // made every user's IRI "/api/me".
>         new Get(security: "is_granted('ROLE_ADMIN') or object == user"),
> ```
>
> Dans `fety-tuto`, place-la **dès maintenant** juste après l'opération d'inscription : tu t'épargneras ce bug. On en refera l'analyse complète au Module 8.

### 8.2 CurrentUserProvider

Crée `api/src/State/Auth/CurrentUserProvider.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Resolves /api/me (and /api/me/...) to the authenticated user: no id in the URL,
 * so a user can never read or edit somebody else's profile by guessing an id.
 *
 * @implements ProviderInterface<User>
 */
final readonly class CurrentUserProvider implements ProviderInterface
{
    public function __construct(
        private Security $security,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): User
    {
        $user = $this->security->getUser();

        if (!$user instanceof User) {
            throw new AccessDeniedException();
        }

        return $user;
    }
}
```

Le service `Security` donne l'utilisateur authentifié par le firewall. Comme le firewall `api` est sans état, cet utilisateur a été rechargé depuis la base à partir du `username` du JWT : c'est un objet géré par Doctrine. Pour le `PATCH`, API Platform le modifie avec les champs du groupe `me:update`, le **valide** (les `#[Assert\NotBlank]` de l'entité s'appliquent : `lastName` vide donne 422), puis le processor Doctrine par défaut fait le `flush()`.

**Point de contrôle** — avec le JWT obtenu par curl en section 5.3 :

```bash
curl -k https://localhost/api/me -H "Accept: application/json" -H "Authorization: Bearer <colle ton token ici>"
```

Résultat attendu :

```text
{"id":"0193...","email":"client@fety.test","roles":["ROLE_USER"],"firstName":"Lova","lastName":"Rasoa","organizationName":null}
```

Sans en-tête `Authorization`, tu dois obtenir `401` avec `{"code":401,"message":"JWT Token not found"}`.

### 8.3 Changer son mot de passe et tout révoquer

Le DTO `api/src/Dto/Auth/ChangePasswordRequest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Dto\Auth;

use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/me/password.
 */
final readonly class ChangePasswordRequest
{
    public function __construct(
        /** Checked against the hash of the authenticated user. */
        #[UserPassword(message: 'Mot de passe actuel incorrect.')]
        public string $currentPassword = '',

        #[Assert\NotBlank]
        #[Assert\Length(min: 8, max: 4096)]
        #[Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM, message: 'Mot de passe trop faible : mélangez lettres, chiffres et symboles.')]
        #[Assert\NotCompromisedPassword(skipOnError: true)]
        #[Assert\NotEqualTo(propertyPath: 'currentPassword', message: 'Le nouveau mot de passe doit être différent de l\'ancien.')]
        public string $newPassword = '',
    ) {
    }
}
```

- **`#[UserPassword]`** (composant Security) vérifie que la valeur correspond au hash de l'utilisateur **connecté**. Pourquoi redemander l'ancien mot de passe alors qu'on est déjà authentifié ? Parce qu'un JWT volé ne doit pas suffire à **prendre le contrôle définitif** du compte. Sans ce contrôle, un voleur changerait le mot de passe et le vrai propriétaire serait exclu.
- **`NotEqualTo(propertyPath: 'currentPassword')`** interdit de « changer » pour le même mot de passe.

Le processor `api/src/State/Auth/ChangePasswordProcessor.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\Auth\ChangePasswordRequest;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RevokeRefreshTokenManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * POST /api/me/password. After the change every session is signed out:
 * refresh tokens are revoked and, thanks to block_jwts_on_revocation,
 * the JWTs already issued stop working too.
 *
 * @implements ProcessorInterface<ChangePasswordRequest, null>
 */
final readonly class ChangePasswordProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private UserPasswordHasherInterface $passwordHasher,
        private EntityManagerInterface $entityManager,
        private RevokeRefreshTokenManagerInterface $refreshTokens,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $user = $this->security->getUser();
        \assert($user instanceof User);

        $user->setPassword($this->passwordHasher->hashPassword($user, $data->newPassword));
        $this->entityManager->flush();

        $this->refreshTokens->revokeAllForUser($user);

        return null;
    }
}
```

Après le changement, **toutes les sessions** de l'utilisateur sont fermées : `revokeAllForUser()` invalide tous ses refresh tokens, et grâce à `block_jwts_on_revocation` (section 4.4), ses JWT encore valides sont mis en liste noire. C'est le comportement attendu : on change souvent son mot de passe **parce qu'on soupçonne** un piratage. Si l'attaquant gardait sa session, le changement ne servirait à rien.

Le type de retour `null` (PHP 8.2 accepte `null` comme type autonome) correspond à `output: false` : rien à sérialiser.

## 9. Enrichir le JWT et la réponse : JwtListener

Après la connexion, le front a besoin de savoir **qui** est connecté pour afficher « Bonjour Lova » et le menu organisateur. Sans rien faire, il devrait appeler `GET /api/me` juste après le login : un aller-retour réseau de plus, sensible sur une connexion mobile lente.

Lexik émet des événements qu'on peut écouter. Crée `api/src/EventListener/JwtListener.php` :

```php
<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Enriches the JWT payload and the login response so the front-end can
 * display the user without an extra GET /api/me round-trip.
 */
final class JwtListener
{
    #[AsEventListener(event: Events::JWT_CREATED)]
    public function onJwtCreated(JWTCreatedEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User) {
            return;
        }

        $payload = $event->getData();
        $payload['id'] = $user->getId()->toRfc4122();
        $payload['name'] = $user->getFullName();
        $event->setData($payload);
    }

    #[AsEventListener(event: Events::AUTHENTICATION_SUCCESS)]
    public function onAuthenticationSuccess(AuthenticationSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User) {
            return;
        }

        $data = $event->getData();
        $data['user'] = [
            'id' => $user->getId()->toRfc4122(),
            'email' => $user->getEmail(),
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'organizationName' => $user->getOrganizationName(),
            'roles' => $user->getRoles(),
        ];
        $event->setData($data);
    }
}
```

Deux événements, deux usages :

- **`JWT_CREATED`** : on ajoute `id` et `name` dans la **charge utile** du JWT. N'importe quel service qui lit le jeton connaît l'identifiant sans requête. Reste sobre : chaque octet ajouté au JWT voyage dans **chaque** requête.
- **`AUTHENTICATION_SUCCESS`** : on ajoute un objet `user` dans la **réponse JSON** de connexion (et de refresh). Le front a tout ce qu'il lui faut en un appel.

`#[AsEventListener]` enregistre chaque méthode comme écouteur, sans configuration YAML. Une seule classe peut porter plusieurs écouteurs.

> [!ATTENTION]
> Ne mets **pas** dans le JWT des données qui changent souvent (le nom d'organisation, par exemple) en comptant dessus pour l'affichage : elles resteraient périmées jusqu'au prochain refresh. Et rappelle-toi : la charge utile est lisible par tous.

## 10. Une base pour les tests HTTP : ApiTestCase

### 10.1 Installer le client de test

Le commit ajoute le paquet de test d'API Platform :

```bash
docker compose exec php composer require --dev api-platform/test
```

Il fournit `ApiPlatform\Test\ApiTestCase`, un client HTTP qui envoie les requêtes **à travers tout le noyau Symfony** (firewalls, sérialisation, validation, base), sans serveur web.

### 10.2 Notre classe de base

Crée `api/tests/Api/ApiTestCase.php` :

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

    /** Client already carrying a valid JWT for $user. */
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

Chaque ligne de cette classe vient d'un problème réel rencontré pendant la construction.

**Piège n°1 : le cookie `Secure` et `https://localhost`.** Le refresh token est dans un cookie `Secure`. Le client de test (BrowserKit) se comporte comme un navigateur : il ne renvoie un cookie `Secure` **que** sur une URL HTTPS. Avec la base par défaut `http://localhost`, le login fonctionne, mais le `POST /api/auth/refresh` suivant part **sans** cookie et répond 401. On a perdu du temps à chercher un bug dans la configuration Gesdinet alors qu'il suffisait de `base_uri: https://localhost`.

**Piège n°2 : le cache entre les tests.** Le limiteur de connexion, la liste noire des JWT et la détection de rejeu stockent leur état dans des **pools de cache**. Deux contraintes contradictoires :
- au sein d'un test, l'état doit **survivre** d'une requête à l'autre : le client de test peut redémarrer le noyau entre deux requêtes, et un cache de type `array` (en mémoire) serait alors vidé — le test de limitation « 5 échecs puis refus » ne verrait jamais le 6e refus ;
- entre deux tests, l'état doit être **remis à zéro**, sinon les 5 échecs d'un test bloquent la connexion du test suivant.

La solution : un cache persistant (le système de fichiers par défaut en test) **vidé au début de chaque test** par le service `cache.global_clearer`.

**`$alwaysBootKernel = false`** : on ne démarre pas le noyau tant que le test n'en a pas besoin ; c'est le comportement recommandé par API Platform 5.

**`clientAs()`** se connecte par la **vraie** route de login, puis configure le client pour envoyer le JWT (`auth_bearer`) à chaque requête. On teste ainsi le vrai chemin, sans fabriquer de jeton à la main.

> [!ATTENTION]
> **Piège n°3 (à garder en tête pour la suite)** : le client de test API Platform est un **service partagé**. Si tu écris `$alice = static::clientAs($a); $bob = static::clientAs($b);`, les deux variables pointent vers le **même** client, configuré pour Bob : `$alice` envoie le jeton de Bob ! Dans un test qui fait parler deux utilisateurs, fais les requêtes de l'un, puis appelle `clientAs()` pour l'autre au moment de basculer. On y reviendra au Module 9.

## 11. Tester ce qu'on a construit

### 11.1 L'authentification

`api/tests/Api/Auth/AuthenticationTest.php` contient sept tests. Les plus instructifs :

```php
final class AuthenticationTest extends ApiTestCase
{
    public function testLoginReturnsAJwtTheUserAndARefreshCookie(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com', 'firstName' => 'Lova']);

        $response = static::client()->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]]);

        self::assertResponseIsSuccessful();
        $data = $response->toArray();
        self::assertMatchesRegularExpression('/^[\w-]+\.[\w-]+\.[\w-]+$/', $data['token']);
        self::assertSame('Lova', $data['user']['firstName']);
        self::assertArrayNotHasKey('refresh_token', $data, 'refresh token only travels in the httpOnly cookie');

        $cookie = $response->getHeaders()['set-cookie'][0];
        self::assertStringContainsString('refresh_token=', $cookie);
        self::assertStringContainsStringIgnoringCase('httponly', $cookie);
        self::assertStringContainsStringIgnoringCase('path=/api/auth', $cookie);
    }

    public function testLoginIsThrottledAfterFiveFailures(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com']);
        $client = static::client();

        for ($i = 0; $i < 5; ++$i) {
            $client->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => 'wrong']]);
        }
        // Even the right password is refused while throttled.
        $response = $client->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]]);

        self::assertResponseStatusCodeSame(401);
        self::assertStringStartsWith('Too many failed login attempts', $response->toArray(false)['message']);
    }

    public function testRefreshRotatesTheTokenAndDetectsReuse(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com']);
        $client = static::client();
        $login = $client->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]]);
        $firstRefreshToken = $this->cookieValue($login->getHeaders()['set-cookie'][0]);

        // The browser sends the cookie automatically.
        $refresh = $client->request('POST', '/api/auth/refresh');
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', $refresh->toArray());
        $secondRefreshToken = $this->cookieValue($refresh->getHeaders()['set-cookie'][0]);
        self::assertNotSame($firstRefreshToken, $secondRefreshToken, 'single use: a new refresh token is issued');

        // An attacker replays the first (already used) token...
        $attacker = static::client();
        $attacker->request('POST', '/api/auth/refresh', ['headers' => ['Cookie' => 'refresh_token='.$firstRefreshToken]]);
        self::assertResponseStatusCodeSame(401);

        // ...which revokes the whole session: the legitimate token is dead too.
        $client->request('POST', '/api/auth/refresh');
        self::assertResponseStatusCodeSame(401);
    }

    public function testLogoutInvalidatesTheRefreshToken(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com']);
        $client = static::client();
        $client->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]]);

        $client->request('POST', '/api/auth/logout');
        self::assertResponseIsSuccessful();

        $client->request('POST', '/api/auth/refresh');
        self::assertResponseStatusCodeSame(401);
    }

    // ... testWrongPasswordIsRejected (401), testMeRequiresAToken (401),
    //     testMeReturnsTheAuthenticatedUser, cookieValue()
}
```

Observations :

- **Le test de limitation** prouve que, une fois bloqué, même le **bon** mot de passe est refusé. Sinon, l'attaquant saurait qu'il a trouvé : la réponse serait différente.
- **Le test de rejeu** suit exactement le scénario de la section 4.3, avec un « attaquant » qui forge l'en-tête `Cookie` à la main. Remarque : ici `$attacker` et `$client` sont le **même** service partagé (piège n°3), mais ça ne gêne pas, car l'attaquant fournit explicitement son propre cookie dans les en-têtes de sa requête.
- **Le refresh n'envoie aucun JWT** : il n'en a pas besoin, le cookie suffit. Le JWT a peut-être expiré, c'est justement le cas d'usage.

### 11.2 L'inscription

`api/tests/Api/Auth/RegistrationTest.php` couvre six cas : inscription client, organisateur sans/avec nom d'organisation, injection de rôles, mot de passe faible et e-mail invalide, unicité, limitation par IP. Deux extraits :

```php
    public function testRolesCannotBeInjected(): void
    {
        $response = static::client()->request('POST', '/api/auth/register', ['json' => [...self::VALID, 'roles' => ['ROLE_ADMIN']]]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['ROLE_USER'], $response->toArray()['roles']);
    }

    public function testRegistrationIsRateLimitedPerIp(): void
    {
        $client = static::client();
        for ($i = 1; $i <= 5; ++$i) {
            $client->request('POST', '/api/auth/register', ['json' => [...self::VALID, 'email' => "user{$i}@example.com"]]);
            self::assertResponseStatusCodeSame(201);
        }

        $client->request('POST', '/api/auth/register', ['json' => [...self::VALID, 'email' => 'user6@example.com']]);

        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('Retry-After');
    }
```

La constante `VALID` utilise l'e-mail `Nouveau@Example.com` et le mot de passe `Tr0ub4dour&3-horse` : le premier test vérifie que l'e-mail est **normalisé** en minuscules et que le mot de passe stocké n'est pas le mot de passe en clair. Le test d'injection montre qu'envoyer `roles` ne provoque même pas d'erreur : le champ est simplement ignoré, puisqu'il n'existe pas dans le DTO.

### 11.3 Le profil

`api/tests/Api/Auth/ProfileTest.php` :

```php
    public function testUserCanUpdateTheirNameButNotTheirRolesOrEmail(): void
    {
        $user = UserFactory::createOne(['email' => 'lova@example.com', 'firstName' => 'Lova']);

        static::clientAs($user)->request('PATCH', '/api/me', [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['firstName' => 'Lovasoa', 'roles' => ['ROLE_ADMIN'], 'email' => 'hacker@example.com'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertJsonContains(['firstName' => 'Lovasoa', 'email' => 'lova@example.com', 'roles' => ['ROLE_USER']]);
    }

    public function testAUserCannotReadAnotherUser(): void
    {
        $me = UserFactory::createOne();
        $other = UserFactory::createOne();

        static::clientAs($me)->request('GET', '/api/users/'.$other->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testChangingPasswordRequiresTheCurrentOneAndSignsEverythingOut(): void
    {
        $user = UserFactory::createOne(['email' => 'lova@example.com']);
        $client = static::clientAs($user);

        $client->request('POST', '/api/me/password', ['json' => ['currentPassword' => 'wrong', 'newPassword' => 'N3w-Str0ng-Passw0rd!']]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'currentPassword']]]);

        $client->request('POST', '/api/me/password', ['json' => ['currentPassword' => UserFactory::DEFAULT_PASSWORD, 'newPassword' => 'N3w-Str0ng-Passw0rd!']]);
        self::assertResponseStatusCodeSame(204);

        // Sessions are revoked: the refresh cookie of this client no longer works...
        $client->request('POST', '/api/auth/refresh');
        self::assertResponseStatusCodeSame(401);

        // ...and only the new password opens a new one.
        static::client()->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]]);
        self::assertResponseStatusCodeSame(401);
        static::client()->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => 'N3w-Str0ng-Passw0rd!']]);
        self::assertResponseIsSuccessful();
    }
```

Le `PATCH` utilise le type de contenu `application/merge-patch+json` (RFC 7396) : c'est le format attendu par API Platform pour une modification partielle. Avec `application/json`, tu obtiendrais une **415 Unsupported Media Type**.

### 11.4 Lancer la suite

```bash
docker compose exec php bin/phpunit
```

**Point de contrôle** — résultat attendu :

```text
OK (40 tests, ... assertions)
```

Les 23 tests du Module 2, plus 7 (`AuthenticationTest`) + 6 (`RegistrationTest`) + 4 (`ProfileTest`) = 40.

> [!ATTENTION]
> Erreurs fréquentes :
> - Le refresh répond **401** juste après un login réussi : ta `base_uri` est en `http://` (piège n°1).
> - `testLoginIsThrottledAfterFiveFailures` passe seul mais **un autre test échoue** quand tu lances toute la suite : le cache n'est pas vidé dans `setUp()` (piège n°2).
> - `Unable to load key` / `Failed to load private key` : les fichiers `.pem` manquent dans le conteneur ; régénère-les (section 2.1).
> - `Too many failed login attempts` dès le premier test : `login_throttling` utilise le cache ; vérifie le `cache.global_clearer`.
> - Les tests d'inscription sont lents (plusieurs secondes) : `NotCompromisedPassword` attend le réseau. C'est normal hors ligne grâce à `skipOnError`, mais tu peux le désactiver en test si besoin (exercice 3.6).

Puis la qualité :

```bash
docker compose exec php vendor/bin/phpstan analyse
docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff
```

Et commite :

```bash
git add -A
git commit -m "feat api: JWT authentication"
```

Compare avec la référence : `git show 460b401 --stat` (20 fichiers).

## Ce qu'un recruteur peut te demander

**1. Pourquoi un JWT de 15 minutes plutôt qu'une journée ?**
Un JWT n'est pas révocable : sa durée de vie est la fenêtre d'exploitation en cas de vol. Le refresh token, révocable, prolonge la session.

**2. Où stockes-tu les jetons côté navigateur ?**
Le JWT en mémoire JavaScript (perdu au rechargement, restauré par un refresh) ; le refresh token dans un cookie `HttpOnly`, `Secure`, `SameSite=Lax`, `Path=/api/auth`, inaccessible au JavaScript donc à l'abri d'une XSS.

**3. Qu'est-ce que la rotation et la détection de rejeu ?**
Chaque refresh token ne sert qu'une fois et en produit un nouveau. Si un token déjà consommé revient, il a été copié : on révoque toute la famille de la session.

**4. Pourquoi hacher les refresh tokens en base ?**
Pour qu'une fuite de la base (sauvegarde, injection SQL) ne donne aucune session exploitable, comme pour les mots de passe.

**5. Comment empêches-tu un utilisateur de devenir admin à l'inscription ?**
Le corps est désérialisé dans un DTO sans champ `roles` ; c'est le processor qui décide des rôles côté serveur. Même logique pour `PATCH /me` avec un groupe de dénormalisation restreint.

**6. Que se passe-t-il quand un utilisateur change son mot de passe ?**
L'ancien mot de passe est exigé, puis tous ses refresh tokens sont révoqués et ses JWT en cours mis en liste noire : toutes les sessions, y compris celle d'un éventuel attaquant, sont fermées.

**7. Comment protèges-tu la connexion contre le brute force ?**
`login_throttling` (5 essais/min par e-mail+IP et par IP), et le refus s'applique même au bon mot de passe pendant le blocage. Inscription et refresh ont leurs propres rate limiters.

**8. Pourquoi `/api/me` plutôt que `/api/users/{id}` ?**
L'identité vient du jeton, pas de l'URL : impossible de viser le compte d'un autre (pas d'IDOR).

## Résumé du module

- **Lexik** émet des JWT RS256 de **15 minutes**, avec tolérance d'horloge et **liste noire** à la déconnexion.
- **Gesdinet** gère des refresh tokens de **30 jours**, **à usage unique**, **hachés**, avec **détection de rejeu**, 10 appareils max et 90 jours de session max, transportés dans un cookie **HttpOnly Secure SameSite=Lax Path=/api/auth**, jamais dans le JSON.
- Deux firewalls sans état : **`login`** (`json_login` + `login_throttling`) avant **`api`** (`jwt`, `refresh_jwt`, `logout`). Les routes de `AuthController` n'existent que pour être interceptées.
- L'inscription passe par un **DTO** validé (force du mot de passe, fuite connue, contrainte conditionnelle), un **processor** qui choisit les rôles, un **rate limiter** (429 + `Retry-After`) et un filet **409** sur l'index unique.
- **`/api/me`** est résolu par un **provider** depuis l'utilisateur authentifié ; `PATCH` ne touche que le groupe `me:update`.
- Le **changement de mot de passe** exige l'ancien et **révoque toutes les sessions**.
- **JwtListener** ajoute `id`/`name` au JWT et un objet `user` à la réponse de login.
- **ApiTestCase** : base `https://localhost` (cookie `Secure`), cache vidé à chaque test, `clientAs()` par la vraie connexion.
- Piège à retenir : la **première** opération `Get` donne l'IRI d'une ressource (correctif `cced2cd`).
- Point de contrôle final : `OK (40 tests)`.

## Mémo des commandes

| Commande | Rôle |
|---|---|
| `docker compose exec php bin/console lexik:jwt:generate-keypair` | générer les clés RSA du JWT |
| `docker compose exec php bin/console debug:firewall` | lister les firewalls et leurs authentificateurs |
| `docker compose exec php bin/console debug:router` | vérifier les routes `api_auth_*` |
| `docker compose exec php bin/console debug:config gesdinet_jwt_refresh_token` | afficher la configuration effective de Gesdinet |
| `docker compose exec php bin/console gesdinet:jwt:clear` | supprimer les refresh tokens expirés (à planifier) |
| `docker compose exec php composer require --dev api-platform/test` | installer le client de test API Platform |
| `curl -k -X POST https://localhost/api/auth/login -H "Content-Type: application/json" -d "{...}"` | se connecter à la main |
| `docker compose exec php bin/phpunit --filter AuthenticationTest` | lancer une classe de tests |

## Exercices

Branche par exercice : `git switch -c exo/3-1` (puis `exo/3-2`…), à partir de `etape-03-auth`.

### Exercice 3.1 — Décoder un JWT ⭐

**Objectif** : voir ce que contient vraiment un jeton.

**Consignes** :
1. Connecte-toi avec `orga@fety.test` / `demo1234` via curl.
2. Copie la partie centrale du JWT (entre les deux points) et décode-la en base64url (par exemple avec une petite commande PHP dans le conteneur).
3. Note la durée de vie réelle (`exp - iat`) et les champs ajoutés par `JwtListener`.

**Vérification** : `exp - iat = 900`, et tu vois `id`, `name`, `roles` contenant `ROLE_ORGANIZER`.

### Exercice 3.2 — Un test de déconnexion du JWT ⭐

**Objectif** : prouver la liste noire.

**Consignes** :
1. Dans `AuthenticationTest`, écris `testLogoutBlocklistsTheJwt` : connecte-toi, récupère le JWT, appelle `/api/auth/logout` avec ce JWT en `auth_bearer`, puis appelle `GET /api/me` avec le **même** JWT.
2. Quel code attends-tu ? Pourquoi le JWT, pourtant correctement signé et non expiré, est-il refusé ?

**Vérification** : le test passe (401 sur `/api/me` après déconnexion).

### Exercice 3.3 — Connexion insensible à la casse ⭐⭐

**Objectif** : corriger un défaut d'ergonomie sans affaiblir la sécurité.

**Consignes** :
1. Écris un test : un utilisateur inscrit avec `lova@example.com` se connecte en tapant `Lova@Example.COM`. Constate le 401.
2. Corrige le problème **côté provider** : le firewall doit chercher l'utilisateur avec l'e-mail normalisé.
3. Le test passe, et les 40 autres aussi.

**Indice** : un provider `entity` sans `property` utilise le repository, s'il implémente `UserLoaderInterface` (`loadUserByIdentifier()`).

**Vérification** : `bin/phpunit` vert.

### Exercice 3.4 — Limiter la modification du profil ⭐⭐

**Objectif** : réutiliser le RateLimiter dans un nouveau contexte.

**Consignes** :
1. Déclare un limiteur `profile_update` : 10 modifications par heure, par **utilisateur** (pas par IP).
2. Applique-le au `PATCH /api/me` via un processor qui décore le processor Doctrine par défaut.
3. Écris le test qui obtient un 429 à la 11e modification.

**Indice** : le processor Doctrine de persistance s'injecte avec `#[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]`.

**Vérification** : le nouveau test passe ; `ProfileTest` reste vert.

### Exercice 3.5 — Réfléchir au CSRF ⭐⭐

**Objectif** : comprendre pourquoi notre architecture résiste au CSRF.

**Consignes** : réponds par écrit, en t'appuyant sur la configuration :
1. Un site malveillant `evil.example` contient un formulaire qui fait `POST https://fety.example/api/auth/refresh`. Le cookie part-il ? Que se passe-t-il si oui, et si non ?
2. Pourquoi un attaquant ne peut-il pas faire un `POST /api/events` au nom de la victime, même si elle est connectée ?
3. Que changerait `same_site: none` ?

**Vérification** : compare avec le corrigé.

### Exercice 3.6 — Accélérer les tests d'inscription ⭐

**Objectif** : maîtriser la configuration par environnement.

**Consignes** :
1. Mesure le temps de `bin/phpunit --filter RegistrationTest`.
2. Désactive l'appel réseau de `NotCompromisedPassword` **uniquement en test**, sans toucher au DTO.
3. Mesure à nouveau.

**Indice** : `framework.validation.not_compromised_password`.

**Vérification** : les tests passent toujours et sont plus rapides hors ligne.

### Exercice 3.7 — Mini-projet : « Déconnecter tous mes appareils » ⭐⭐⭐

**Objectif** : construire une opération complète de bout en bout.

**Consignes** :
1. Ajoute l'opération `POST /api/me/sessions/revoke` (204), réservée aux utilisateurs connectés, **sans** changement de mot de passe : elle révoque tous les refresh tokens et bloque les JWT en cours.
2. Elle ne prend pas de corps de requête.
3. Écris au moins deux tests : après l'appel, le refresh du client échoue et `GET /api/me` avec l'ancien JWT échoue ; un appel sans jeton donne 401.
4. Ajoute la ligne correspondante au tableau d'authentification de `api/README.md`.

**Indice** : regarde comment `ChangePasswordProcessor` révoque. Une opération sans entrée se déclare avec `input: false`.

**Vérification** : `bin/phpunit` vert ; la nouvelle route apparaît dans `/api/docs`.

### Exercice 3.8 — Mini-projet : vérifier l'e-mail à l'inscription ⭐⭐⭐

**Objectif** : concevoir une fonctionnalité de sécurité (conception + code partiel).

**Consignes** :
1. Ajoute à `User` un champ `emailVerifiedAt` (nullable) et la migration.
2. À l'inscription, génère un lien de vérification signé (composant `UriSigner`) valable 24 h ; pour l'instant, écris-le simplement dans les logs.
3. Crée la route `GET /api/auth/verify-email` qui vérifie la signature et l'expiration, puis remplit `emailVerifiedAt`.
4. Empêche la connexion d'un compte non vérifié avec un **user checker** (`UserCheckerInterface`) déclaré sur le firewall `login`.
5. Tests : lien valide, lien modifié, connexion refusée puis acceptée.

**Vérification** : tests verts. Attention : les tests existants créent des utilisateurs avec Foundry ; décide comment ils restent valides.
## Corrigés

### Corrigé 3.1

```bash
curl -k -s -X POST https://localhost/api/auth/login -H "Content-Type: application/json" -d "{\"email\":\"orga@fety.test\",\"password\":\"demo1234\"}"
```

Pour décoder la partie centrale (remplace `<PAYLOAD>`) :

```bash
docker compose exec php php -r "echo json_encode(json_decode(base64_decode(strtr('<PAYLOAD>', '-_', '+/'))), JSON_PRETTY_PRINT);"
```

Résultat attendu (valeurs différentes chez toi) :

```text
{
    "iat": 1795600000,
    "exp": 1795600900,
    "roles": ["ROLE_ORGANIZER", "ROLE_USER"],
    "username": "orga@fety.test",
    "id": "0193...",
    "name": "Hery Rakoto"
}
```

`exp - iat = 900` (le `token_ttl`). `id` et `name` viennent de `JwtListener::onJwtCreated()`. Leçon : n'importe qui peut lire ces informations sans clé ; seule la modification est impossible.

### Corrigé 3.2

```php
    public function testLogoutBlocklistsTheJwt(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com']);
        $client = static::client();
        $token = $client->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]])->toArray()['token'];

        $client->request('POST', '/api/auth/logout', ['auth_bearer' => $token]);
        self::assertResponseIsSuccessful();

        $client->request('GET', '/api/me', ['auth_bearer' => $token]);
        self::assertResponseStatusCodeSame(401);
    }
```

Le JWT est refusé parce que `blocklist_token` a enregistré son identifiant (`jti`) dans `cache.app` à la déconnexion ; l'authentificateur Lexik consulte cette liste après avoir vérifié la signature. Sans liste noire, le jeton resterait valable jusqu'à son `exp`. Le test fonctionne aussi grâce au cache **persistant** de `ApiTestCase` : avec un cache `array`, un redémarrage du noyau entre les deux requêtes effacerait la liste.

### Corrigé 3.3

Test :

```php
    public function testLoginIgnoresEmailCase(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com']);

        static::client()->request('POST', '/api/auth/login', ['json' => ['email' => 'Lova@Example.COM', 'password' => UserFactory::DEFAULT_PASSWORD]]);

        self::assertResponseIsSuccessful();
    }
```

Dans `UserRepository`, implémente `UserLoaderInterface` en réutilisant la normalisation existante :

```php
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\User\UserInterface;

class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface, UserLoaderInterface
{
    // ...

    public function loadUserByIdentifier(string $identifier): ?UserInterface
    {
        return $this->findOneByEmail($identifier);
    }
}
```

Puis retire `property: email` du provider dans `security.yaml` :

```yaml
    providers:
        app_user_provider:
            entity:
                class: App\Entity\User
```

Sans `property`, le provider Doctrine délègue au repository. La sécurité n'est pas affaiblie : la normalisation est la même qu'à l'inscription, et l'index unique garantit qu'il n'existe qu'un compte par e-mail normalisé. Le `login_throttling` utilise l'identifiant **tel que saisi** pour sa clé ; Symfony le normalise lui-même en minuscules dans ce composant, donc varier la casse ne permet pas de contourner la limite.

### Corrigé 3.4

`rate_limiter.yaml` :

```yaml
        profile_update:
            policy: sliding_window
            limit: 10
            interval: '1 hour'
```

`api/src/State/Auth/ThrottledProfileProcessor.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * @implements ProcessorInterface<User, User>
 */
final readonly class ThrottledProfileProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<User, User> $persist
     */
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persist,
        #[Target('profile_update')]
        private RateLimiterFactoryInterface $limiter,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): User
    {
        $limit = $this->limiter->create($data->getId()->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - time(), 'Trop de modifications du profil, réessayez plus tard.');
        }

        return $this->persist->process($data, $operation, $uriVariables, $context);
    }
}
```

Dans `User`, sur l'opération `Patch` : `processor: ThrottledProfileProcessor::class,`. La clé est l'UUID de l'utilisateur : la limite le suit quel que soit son réseau.

Test :

```php
    public function testProfileUpdatesAreRateLimited(): void
    {
        $client = static::clientAs(UserFactory::createOne());

        for ($i = 1; $i <= 10; ++$i) {
            $client->request('PATCH', '/api/me', ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => ['firstName' => "Nom{$i}"]]);
            self::assertResponseIsSuccessful();
        }
        $client->request('PATCH', '/api/me', ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => ['firstName' => 'Trop']]);

        self::assertResponseStatusCodeSame(429);
    }
```

Remarque : la limite est consommée **après** la validation (le processor n'est appelé qu'une fois les données valides). C'est un choix : les requêtes invalides ne comptent pas. Si tu veux les compter, il faut intervenir plus tôt (un listener sur `kernel.request`).

### Corrigé 3.5

1. Avec `SameSite=Lax`, un navigateur **n'envoie pas** le cookie sur une requête `POST` initiée par un autre site. La requête arrive sans cookie : 401. Même si le cookie partait (ancien navigateur), l'attaquant n'obtiendrait rien d'utile : la réponse contenant le nouveau JWT est lue par… la page d'`evil.example`, que la politique **same-origin** du navigateur empêche de lire la réponse d'un autre domaine (sans en-têtes CORS l'autorisant). Effet de bord possible : la rotation consommerait le token de la victime ; c'est pour ça que `SameSite` est important.
2. Les routes métier sont authentifiées par l'en-tête `Authorization: Bearer`, que le navigateur **n'ajoute jamais automatiquement**. Un formulaire ou une image sur `evil.example` ne peut pas le fournir, et le JavaScript d'un autre domaine ne connaît pas le JWT (gardé en mémoire de notre page). Pas de cookie d'authentification sur ces routes = pas de CSRF possible.
3. `same_site: none` (obligatoirement avec `Secure`) enverrait le cookie depuis n'importe quel site : utile si le front était sur un **autre** domaine que l'API, mais on perdrait la protection du point 1. C'est pour éviter ça que Fety sert front et API depuis la même origine (proxy Vite au Module 10, rewrites Vercel au Module 11).

### Corrigé 3.6

`api/config/packages/validator.yaml` (ou `framework.yaml`) :

```yaml
when@test:
    framework:
        validation:
            not_compromised_password:
                enabled: false
```

Avec `enabled: false`, la contrainte `NotCompromisedPassword` ne fait plus d'appel HTTP et considère tout mot de passe comme sûr, **uniquement** en environnement de test. Le DTO ne change pas, la production garde la protection. Mesure avant/après :

```bash
docker compose exec php bin/phpunit --filter RegistrationTest
```

Le gain dépend de ton réseau : de quelques secondes (timeouts hors ligne) à quelques centaines de millisecondes. Bonus : les tests ne dépendent plus d'un service externe, donc ne peuvent plus échouer à cause de lui. Effet de bord à connaître : tu ne testes plus la contrainte elle-même ; c'est acceptable, car c'est du code Symfony, déjà testé par Symfony.

### Corrigé 3.7

Le processor `api/src/State/Auth/RevokeSessionsProcessor.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\User;
use Gesdinet\JWTRefreshTokenBundle\Model\RevokeRefreshTokenManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * POST /api/me/sessions/revoke: signs the user out everywhere.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class RevokeSessionsProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private RevokeRefreshTokenManagerInterface $refreshTokens,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $user = $this->security->getUser();
        \assert($user instanceof User);

        $this->refreshTokens->revokeAllForUser($user);

        return null;
    }
}
```

L'opération, dans le tableau `operations` de `User` (après le `Post` de `/me/password`) :

```php
        new Post(
            uriTemplate: '/me/sessions/revoke',
            status: 204,
            description: 'Déconnecte tous les appareils de l\'utilisateur.',
            security: "is_granted('ROLE_USER')",
            input: false,
            output: false,
            read: false,
            processor: RevokeSessionsProcessor::class,
            name: 'me_sessions_revoke',
        ),
```

`input: false` : pas de corps à désérialiser ; `read: false` : pas de provider à appeler (l'utilisateur vient de `Security`). Comme ce n'est pas une opération `Get`, elle n'a aucune influence sur l'IRI des utilisateurs.

Tests, dans `ProfileTest` :

```php
    public function testRevokingSessionsSignsEverythingOut(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com']);
        $client = static::client();
        $token = $client->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]])->toArray()['token'];

        $client->request('POST', '/api/me/sessions/revoke', ['auth_bearer' => $token]);
        self::assertResponseStatusCodeSame(204);

        $client->request('POST', '/api/auth/refresh');
        self::assertResponseStatusCodeSame(401);

        $client->request('GET', '/api/me', ['auth_bearer' => $token]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testRevokingSessionsRequiresAToken(): void
    {
        static::client()->request('POST', '/api/me/sessions/revoke');

        self::assertResponseStatusCodeSame(401);
    }
```

Le second appel à `/api/me` échoue grâce à `block_jwts_on_revocation`. Ligne du README :

```text
| `POST /api/me/sessions/revoke` | Déconnecte tous les appareils (refresh tokens et JWT) |
```

### Corrigé 3.8

1. Dans `User` :

```php
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $emailVerifiedAt = null;

    public function isEmailVerified(): bool
    {
        return null !== $this->emailVerifiedAt;
    }

    public function markEmailVerified(\DateTimeImmutable $at): void
    {
        $this->emailVerifiedAt ??= $at;
    }
```

Puis `doctrine:migrations:diff` et `migrate` (dev et test). Les comptes existants ont `NULL` : dans la même migration, ajoute `UPDATE users SET email_verified_at = created_at` pour ne pas bloquer les comptes de démo.

2. Dans `RegisterUserProcessor`, injecte `UriSigner`, `UrlGeneratorInterface` et `LoggerInterface`, puis après le `flush()` :

```php
        $url = $this->urlGenerator->generate('api_auth_verify_email', ['id' => $user->getId()->toRfc4122()], UrlGeneratorInterface::ABSOLUTE_URL);
        $this->logger->info('E-mail verification link: {url}', ['url' => $this->uriSigner->sign($url, new \DateTimeImmutable('+24 hours'))]);
```

L'expiration intégrée à la signature (paramètre `_expiration`) est supportée par `UriSigner` depuis Symfony 7.1.

3. Le contrôleur, `api/src/Controller/VerifyEmailController.php` :

```php
#[Route('/api/auth/verify-email', name: 'api_auth_verify_email', methods: ['GET'])]
final class VerifyEmailController extends AbstractController
{
    public function __invoke(Request $request, UriSigner $uriSigner, UserRepository $users, EntityManagerInterface $em): JsonResponse
    {
        if (!$uriSigner->checkRequest($request)) {
            return $this->json(['message' => 'Lien invalide ou expiré.'], 400);
        }

        $user = $users->find($request->query->getString('id'));
        if (null === $user) {
            return $this->json(['message' => 'Lien invalide ou expiré.'], 400);
        }

        $user->markEmailVerified(new \DateTimeImmutable());
        $em->flush();

        return $this->json(null, 204);
    }
}
```

La route est sous `/api/auth/`, donc publique grâce à l'`access_control`. Le même message pour « signature fausse » et « utilisateur inconnu » évite de renseigner un attaquant.

4. Le user checker :

```php
final class VerifiedEmailChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof User && !$user->isEmailVerified()) {
            throw new CustomUserMessageAccountStatusException('Confirme ton adresse e-mail avant de te connecter.');
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
    }
}
```

Dans `security.yaml`, sur le firewall `login` : `user_checker: App\Security\VerifiedEmailChecker`. Lexik renvoie alors `401` avec ce message. Faut-il l'appliquer aussi au refresh ? Si on veut pouvoir bloquer un compte à tout moment, oui (firewall `api`) ; sinon, la vérification à la connexion suffit.

5. Tests existants : la façon la plus propre est de faire créer par défaut des utilisateurs **vérifiés** dans `UserFactory::defaults()` (`'emailVerifiedAt' => new \DateTimeImmutable()`), et d'ajouter un état `unverified()` qui remet `null`, utilisé seulement dans les nouveaux tests. Il faudra ajouter un setter (ou forcer la propriété avec Foundry). Les nouveaux tests :

- lien signé valide → 204, puis login → 200 ;
- lien dont on modifie l'`id` → 400 (signature invalide) ;
- utilisateur `unverified()` → login 401 avec le message du checker.

C'est un vrai mini-projet : il touche entité, migration, processor, contrôleur, sécurité, factories et tests. Le Module 7 te montrera comment envoyer ce lien par un **vrai** e-mail asynchrone au lieu des logs.
