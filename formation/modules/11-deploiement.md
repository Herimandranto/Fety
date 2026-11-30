# Module 11 — Déployer gratuitement : Render, Neon et Vercel

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - construire l'**image de production** FrankenPHP (worker mode, code embarqué, sans dépendances de dev) et expliquer chaque étage du `Dockerfile` ;
> - **mesurer** la mémoire de ton conteneur et régler le nombre de workers PHP pour tenir dans 512 Mo ;
> - faire tourner le **worker Messenger dans le même conteneur** que l'API quand l'hébergeur gratuit n'offre pas de service « worker » ;
> - décrire une infrastructure en code avec un **Blueprint Render** (`render.yaml`) ;
> - créer une base **Neon** et comprendre pourquoi il faut son URL **directe** et pas l'URL « pooler » ;
> - configurer les **trusted proxies** de Symfony derrière un répartiteur de charge ;
> - publier le front sur **Vercel** avec une règle de réécriture qui garde **une seule origine** (et donc le cookie de refresh) ;
> - charger les données de démo en production **depuis ton conteneur local** ;
> - garder l'API éveillée avec **UptimeRobot**, gérer les **secrets**, connaître les **limites du gratuit** et **diagnostiquer** une panne à partir des logs.
>
> **Prérequis** : Modules 1 (Docker, FrankenPHP), 3 (cookie de refresh), 5 (Messenger, Scheduler, Lock), 9 (CI, image prod), 10 (front, proxy). **Durée estimée** : 5 à 7 heures (dont du temps d'attente de build). **Commit de référence** : aucun au moment de la rédaction — l'étape 11 n'est pas encore commitée dans le dépôt de référence ; les fichiers concernés sont `render.yaml`, `DEPLOY.md`, `front/vercel.json`, `api/frankenphp/docker-entrypoint.sh`, `api/config/packages/framework.yaml`, `api/.env`, et, déjà présents depuis le Module 1, `api/Dockerfile`, `api/frankenphp/Caddyfile`, `api/frankenphp/worker.Caddyfile`.

## 1. Pourquoi cette étape ?

Un projet de portfolio qui ne tourne que sur ton PC n'existe pas pour un recruteur. Il ne va pas cloner ton dépôt, installer Docker, lancer les migrations et charger les fixtures. Il va cliquer sur un lien, et s'il voit une page blanche, il passe au candidat suivant. Le déploiement transforme dix modules de travail en **une URL**.

Mais déployer, ce n'est pas seulement « mettre en ligne ». C'est faire tourner le même code dans un environnement **hostile et contraint** :

- **la mémoire est comptée** : 512 Mo sur l'offre gratuite de Render, quand ton PC a 16 Go ;
- **il n'y a pas de deuxième conteneur** pour le worker Messenger ;
- **la base de données est ailleurs**, sur Internet, derrière TLS ;
- **les requêtes arrivent par des intermédiaires** (Vercel, puis le répartiteur de charge de Render) qui modifient l'adresse IP visible ;
- **les secrets** (clé JWT, mot de passe de la base) ne doivent jamais être dans Git ;
- **le service s'endort** quand personne ne l'utilise.

Que se passe-t-il si l'on déploie naïvement ?

1. On pousse l'image de **dev** : Xdebug, dépendances de dev, pas d'OPcache préchargé. Lente et lourde.
2. On laisse FrankenPHP choisir le nombre de workers : il en lance **un par CPU vu par le conteneur**. Sur une machine d'hébergeur, le conteneur peut voir beaucoup de CPU ; chaque worker garde Symfony en mémoire ; le conteneur dépasse 512 Mo et il est **tué** (*OOM kill*) en boucle.
3. On oublie le worker Messenger : les commandes restent `pending` pour toujours, aucun billet n'est émis, aucun e-mail ne part. Le site *a l'air* de marcher.
4. On prend l'URL de base de données « recommandée » par Neon, celle avec **pooling** : le transport Messenger et les verrous se comportent bizarrement.
5. On ne configure pas les **trusted proxies** : Symfony croit que toutes les requêtes viennent de la même adresse IP (celle du répartiteur de charge). Le **rate limiter** de connexion bloque alors **tout le monde** dès que cinq personnes se trompent de mot de passe.
6. On sert le front sur `fety.vercel.app` et l'API sur `fety-api.onrender.com` : deux origines. Le cookie de refresh devient un cookie **tiers**, que les navigateurs bloquent de plus en plus. La session ne survit pas au rechargement.

Ce module traite chacun de ces points. À la fin, tu auras :

```text
navigateur ──► Vercel (front React)
                 │  /api/*  (rewrite : même origine → cookie de refresh OK)
                 ▼
               Render, Francfort (conteneur FrankenPHP : API + worker Messenger)
                 │
                 ▼
               Neon (PostgreSQL 16)
```

Ce schéma est copié de `DEPLOY.md`, à la racine du dépôt de référence. Ce fichier est ta **procédure d'exploitation** : la version courte de ce module, à garder à jour. Tout est gratuit.

> [!ANALOGIE]
> Ton PC, c'est la cuisine de ta maison : grand frigo, tous les ustensiles, tu peux laisser traîner. La production, c'est un food-truck : une petite cuisine, un seul employé qui fait à la fois la caisse et les plats, l'eau arrive par un tuyau depuis la rue. Même recette, mais il faut tout ranger, tout mesurer, et prévoir ce qui se passe quand le tuyau se bouche.

### 1.1 Pourquoi ces trois services ?

| Besoin | Service | Pourquoi lui |
|---|---|---|
| Exécuter un conteneur Docker | **Render** (offre *free*) | Lit directement notre `Dockerfile`, région Francfort, déploiement à chaque `git push`, HTTPS automatique |
| PostgreSQL 16 | **Neon** (offre *free*) | Postgres « serverless » gratuit sans date d'expiration, région Francfort |
| Servir un site statique | **Vercel** (offre *Hobby*) | Spécialiste du front, CDN mondial, **rewrites** pour proxifier `/api` |

Pourquoi pas la base PostgreSQL de Render ? Le commentaire en tête de `render.yaml` répond :

```yaml
# Render blueprint — Fety API (Dashboard: New > Blueprint > this repository).
# The database is NOT on Render (its free Postgres is deleted after 30 days):
# create a Neon project and paste its DIRECT connection string in DATABASE_URL.
```

La base gratuite de Render **expire** au bout de 30 jours (au moment de la rédaction). Une démo de portfolio doit tenir des mois. Neon n'a pas cette limite.

Pourquoi Francfort ? Render et Neon proposent tous deux une région à Francfort (AWS `eu-central-1`). L'API et la base sont alors dans le **même centre de données** : chaque requête SQL prend environ une milliseconde au lieu de 100 ms si la base était aux États-Unis. Une page d'API qui fait 5 requêtes SQL gagne une demi-seconde. Depuis Madagascar, l'Europe est aussi plus proche que l'Amérique.

> [!ATTENTION]
> Les offres gratuites changent souvent (limites, durées, noms des boutons). Les valeurs de ce module sont celles constatées à la rédaction. Avant de t'y fier, vérifie la page de tarifs de chaque service. Ce qui ne change pas, ce sont les **raisons** des choix : ce sont elles que tu dois savoir expliquer.

## 2. L'image de production

### 2.1 Rappel — le `Dockerfile` multi-étages

> [!NOTE]
> **Rappel — Module 1.** Le fichier `api/Dockerfile` a trois **étages** (*stages*) : `frankenphp_base` (commun), `frankenphp_dev` (code monté depuis ton disque, Xdebug) et `frankenphp_prod` (code copié dans l'image, worker mode). `docker compose` construit l'étage `frankenphp_dev` (`target: frankenphp_dev` dans `compose.yaml`). Un `docker build` sans `--target` construit le **dernier** étage : `frankenphp_prod`.

Relisons l'étage de production en détail, puisque c'est lui qui va tourner chez Render (fichier `api/Dockerfile`) :

```dockerfile
# ---------------------------------------------------------------------------
# Prod image: code baked in, worker mode, no dev dependencies
# ---------------------------------------------------------------------------
FROM frankenphp_base AS frankenphp_prod

ENV APP_ENV=prod
ENV FRANKENPHP_CONFIG="import worker.Caddyfile"

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY --link frankenphp/conf.d/20-app.prod.ini $PHP_INI_DIR/app.conf.d/
COPY --link frankenphp/worker.Caddyfile /etc/frankenphp/worker.Caddyfile

# Dependencies first: this layer stays cached while only src/ changes
COPY --link composer.* symfony.* ./
RUN set -eux; \
    composer install --no-cache --prefer-dist --no-dev --no-autoloader --no-scripts --no-progress

COPY --link . ./
RUN rm -Rf frankenphp/

RUN set -eux; \
    mkdir -p var/cache var/log var/share; \
    composer dump-autoload --classmap-authoritative --no-dev; \
    composer dump-env prod; \
    composer run-script --no-dev post-install-cmd; \
    chmod +x bin/console; sync
```

Ligne par ligne :

1. **`APP_ENV=prod`** : Symfony en mode production (cache compilé, pas de barre de débogage, erreurs génériques).
2. **`FRANKENPHP_CONFIG="import worker.Caddyfile"`** : active le **worker mode** (section 2.2).
3. **`php.ini-production`** : les réglages PHP recommandés pour la production (erreurs non affichées, etc.).
4. **`20-app.prod.ini`** : nos réglages OPcache de production :

   ```ini
   opcache.preload_user = root
   opcache.preload = /app/config/preload.php
   opcache.validate_timestamps = 0
   ```

   Le **préchargement** (*preload*) charge les classes de Symfony en mémoire partagée au démarrage. `validate_timestamps = 0` : PHP ne vérifie plus si les fichiers ont changé sur le disque. En production, le code ne change jamais sans redéploiement : autant ne pas faire un appel système par fichier et par requête.
5. **Les dépendances d'abord.** On copie seulement `composer.json`/`composer.lock`/`symfony.lock` et on installe. Docker met chaque instruction en **cache de couches** : tant que ces trois fichiers ne changent pas, la couche `composer install` (la plus longue) est réutilisée. Quand tu modifies seulement `src/`, le build repart de `COPY --link . ./`. C'est la différence entre un build de 5 minutes et un build de 1 minute.
6. **`--no-dev`** : pas de PHPUnit, PHPStan, Foundry, DoctrineFixturesBundle dans l'image. Plus petite, et moins de code exposé.
7. **`rm -Rf frankenphp/`** : ces fichiers ont déjà été copiés où il faut (`/etc/frankenphp/...`) ; inutile de les garder dans `/app`.
8. **`--classmap-authoritative`** : l'autoloader de Composer construit une table complète « classe → fichier » et **ne cherche plus jamais sur le disque**. Plus rapide, mais une classe absente de la table n'existe pas.
9. **`composer dump-env prod`** : compile les fichiers `.env*` en un fichier PHP `.env.local.php`. Symfony ne parse plus les `.env` à chaque démarrage. Les **variables d'environnement réelles** (celles que Render injecte) restent prioritaires sur ce fichier.

> [!NOTE]
> Le `.dockerignore` (Module 1) exclut `vendor/`, `var/`, `.env.local`, `config/jwt/*.pem`… de `COPY . ./`. Sans lui, tu enverrais tes clés JWT locales et ton `vendor/` de dev dans l'image.

Remarque que **la CI construit déjà cette image** (Module 9) : le job de build de `.gitlab-ci.yml` et de `.github/workflows/ci.yml` vérifie à chaque push que l'étage prod se construit. Le déploiement ne devrait donc jamais échouer à cause du `Dockerfile` lui-même.

### 2.2 Le worker mode de FrankenPHP

Rappelle-toi le fonctionnement classique de PHP : pour **chaque** requête, PHP démarre, charge l'autoloader, construit le conteneur de services de Symfony, traite la requête, puis **oublie tout**. C'est simple et robuste, mais on refait 20 ms de démarrage à chaque requête.

Le **worker mode** de FrankenPHP garde l'application **démarrée** en mémoire. Un **worker** est un processus PHP qui a chargé Symfony une fois et qui traite les requêtes en boucle. Fichier `api/frankenphp/worker.Caddyfile` :

```text
worker {
	file ./public/index.php
	{$FRANKENPHP_WORKER_CONFIG}
}
```

Il est importé par le bloc global du `Caddyfile` principal (`api/frankenphp/Caddyfile`), grâce à la variable `FRANKENPHP_CONFIG` posée dans l'étage prod :

```text
{
	{$CADDY_GLOBAL_OPTIONS}

	frankenphp {
		{$FRANKENPHP_CONFIG}
	}
}

{$CADDY_EXTRA_CONFIG}

{$SERVER_NAME:localhost} {
	log {
		{$CADDY_SERVER_LOG_OPTIONS}
	}

	root /app/public
	encode zstd br gzip

	{$CADDY_SERVER_EXTRA_DIRECTIVES}

	# Security headers suited to a JSON API
	header {
		X-Content-Type-Options nosniff
		Referrer-Policy no-referrer
		-Server
		-X-Powered-By
	}

	php_server
}
```

Tout est **paramétré par des variables d'environnement** (`{$NOM}` dans la syntaxe Caddy). C'est le principe des **douze facteurs** (*twelve-factor app*) : la même image tourne partout, seule la configuration change, et la configuration vient de l'environnement. En dev, `FRANKENPHP_CONFIG` est vide (pas de worker). En prod, il vaut `import worker.Caddyfile`. Et `FRANKENPHP_WORKER_CONFIG` permet de régler le worker **sans reconstruire l'image**.

> [!ATTENTION]
> Le worker mode a une conséquence sur ton code : un service Symfony **survit d'une requête à l'autre**. Si un service garde un état (un tableau rempli pendant une requête), la requête suivante le voit. Symfony réinitialise les services marqués `kernel.reset` (l'EntityManager notamment), mais tes propres services doivent être **sans état**. Fety respecte cette règle depuis le Module 1 (services `final readonly`).

### 2.3 Mesurer la mémoire : pourquoi `num 2`

Voici un piège réel rencontré pendant la construction de Fety. Par défaut, FrankenPHP lance **un worker par CPU** que voit le conteneur (en réalité, deux fois le nombre de CPU pour le pool de threads, avec un worker par CPU pour le script). Chaque worker contient une application Symfony complète en mémoire. Sur la machine d'un hébergeur, le conteneur peut voir **beaucoup** de cœurs, même si son quota de CPU est minuscule (l'offre gratuite de Render donne une fraction de CPU, mais le processus voit les cœurs de la machine hôte).

Résultat : 8, 16 workers, chacun avec Symfony chargé, plus le worker Messenger. On dépasse 512 Mo, le noyau tue le conteneur (**OOM kill**, *Out Of Memory*), Render le redémarre, il est retué… Dans les logs, on voit le conteneur démarrer en boucle, sans erreur PHP.

La solution est dans `render.yaml` :

```yaml
      # FrankenPHP starts one PHP worker per CPU by default; 2 fit in the 512 MB plan (~200 MB used).
      - key: FRANKENPHP_WORKER_CONFIG
        value: num 2
```

`num 2` est injecté dans le bloc `worker { ... }` : **deux workers**, fixés. Deux requêtes PHP peuvent être traitées en parallèle ; une troisième attend quelques millisecondes. Pour une démo, c'est largement suffisant. Le conteneur complet (Caddy + 2 workers + worker Messenger) consomme environ **200 Mo** : on garde une marge confortable sous les 512 Mo.

Comment **mesurer** toi-même ? Construis et lance l'image de production en local, en simulant la limite de Render. Depuis `D:\Projects\fety-tuto\api` :

```bash
docker build -t fety-api-prod .
```

Résultat attendu (la fin, après quelques minutes) :

```text
 => exporting to image
 => => naming to docker.io/library/fety-api-prod
```

Puis lance-la en la branchant sur la base de ton `compose` (le réseau Docker du projet s'appelle en général `api_default` ; vérifie avec `docker network ls`) :

```bash
docker run --rm --name fety-prod-test --memory=512m --network api_default -p 8080:10000 -e SERVER_NAME=:10000 -e APP_SECRET=test -e JWT_PASSPHRASE=test -e FAKE_PAYMENT_SECRET=test -e FRANKENPHP_WORKER_CONFIG="num 2" -e RUN_WORKER=1 -e RUN_MIGRATIONS=0 -e LOCK_DSN=flock -e MAILER_DSN=null://null -e "DATABASE_URL=postgresql://app:app@database:5432/fety?serverVersion=16&charset=utf8" fety-api-prod
```

`--memory=512m` impose la même limite que Render. Dans un **second** terminal, appelle quelques fois `http://localhost:8080/api/events`, puis :

```bash
docker stats --no-stream fety-prod-test
```

Résultat attendu (l'ordre de grandeur) :

```text
CONTAINER ID   NAME             CPU %   MEM USAGE / LIMIT   MEM %   ...
a1b2c3d4e5f6   fety-prod-test   0.5%    2xxMiB / 512MiB     4x%     ...
```

Refais l'expérience **sans** `-e FRANKENPHP_WORKER_CONFIG="num 2"` : la mémoire monte avec le nombre de cœurs de ta machine. Sur un PC à 16 threads, tu peux dépasser la limite et voir le conteneur s'arrêter avec le code **137** (tué par signal 9, la signature d'un OOM kill).

> [!ASTUCE]
> `docker inspect fety-prod-test --format '{{.State.OOMKilled}}'` répond `true` si le dernier arrêt est dû à la mémoire. Sur Render, l'événement apparaît dans l'onglet **Events** du service (« Out of memory »).

> [!ATTENTION]
> `RUN_MIGRATIONS=0` dans la commande ci-dessus : sans lui, l'image de prod appliquerait les migrations à ta base de dev au démarrage. C'est sans danger si elle est à jour, mais prends l'habitude de réfléchir à ce qu'un conteneur fait **tout seul** au démarrage.

### 2.4 Le healthcheck de l'image

L'étage `frankenphp_base` déclare :

```dockerfile
HEALTHCHECK --start-period=60s CMD curl -f http://localhost:2019/metrics || exit 1
```

C'est un contrôle de santé **Docker** : il interroge l'interface d'administration de Caddy. Tu te souviens peut-être (Module 1) qu'il a dû être désactivé pour le service `worker` de `compose.yaml`, qui ne lance pas Caddy :

```yaml
    # The image's healthcheck probes Caddy (port 2019), which a consumer never starts.
    healthcheck:
      disable: true
```

Render, lui, **ignore** l'instruction `HEALTHCHECK` du Dockerfile. Il fait son propre contrôle, en HTTP, sur le chemin que tu lui donnes (`healthCheckPath`, section 4). Retiens la différence : le healthcheck Docker sert à `docker compose up --wait` en local ; le healthcheck Render décide si un nouveau déploiement peut recevoir du trafic.

## 3. Le worker Messenger dans le conteneur

### 3.1 Le problème

En local, le worker Messenger est un **service séparé** (`worker` dans `compose.yaml`, profil `worker`). En production « normale », ce serait aussi un service séparé : chez Render, un **Background Worker**. Mais les Background Workers sont **payants**. Et sans worker :

- les paiements ne sont jamais traités (`ProcessPaymentEvent`, Module 6) ;
- les billets et e-mails ne partent pas (`SendOrderConfirmation`, Module 7) ;
- les commandes impayées n'expirent jamais (le Scheduler, Module 5, passe aussi par `messenger:consume scheduler_default`) : les places restent bloquées.

Fety a donc besoin d'un worker, gratuitement. Solution : le lancer **dans le même conteneur** que le serveur web.

### 3.2 La solution : l'entrypoint

Fichier `api/frankenphp/docker-entrypoint.sh` (extrait, la partie ajoutée pour ce module) :

```bash
	# Single-container hosting (Render free plan: no separate worker service):
	# the Messenger consumer runs next to the web server and is restarted when
	# it stops (time limit, memory limit, crash).
	if [ "${RUN_WORKER:-0}" = '1' ] && [ "$1" = 'frankenphp' ]; then
		(
			while true; do
				php bin/console messenger:consume async scheduler_default --time-limit=3600 --memory-limit=128M --no-interaction || true
				sleep 2
			done
		) &
		echo 'Messenger worker started in background.'
	fi
```

Décortiquons :

- **`${RUN_WORKER:-0}`** : la variable vaut `0` si elle n'est pas définie. Le comportement est **désactivé par défaut** : en local, rien ne change ; seul `render.yaml` met `RUN_WORKER=1`.
- **`[ "$1" = 'frankenphp' ]`** : on ne lance le worker que si le conteneur démarre le **serveur web**. Si tu fais `docker compose exec php bin/console cache:clear` ou que tu lances un conteneur pour une commande ponctuelle, pas de worker parasite.
- **`( ... ) &`** : les parenthèses créent un **sous-shell**, et `&` l'envoie en **arrière-plan**. Le script continue immédiatement jusqu'au `exec docker-php-entrypoint "$@"` final, qui démarre FrankenPHP.
- **`while true; do ... done`** : une boucle de **supervision** minimaliste. `messenger:consume` s'arrête volontairement au bout d'une heure (`--time-limit=3600`) ou quand il dépasse 128 Mo (`--memory-limit=128M`), et parfois sur une erreur. Dans tous les cas, la boucle le relance après 2 secondes.
- **`|| true`** : un code de retour non nul ne doit pas faire sortir le script (il y a `set -e` en haut du fichier, qui arrête le script à la première erreur).

Pourquoi arrêter volontairement le worker toutes les heures ? Parce qu'un processus PHP qui tourne longtemps **accumule** : fuites de mémoire dans une bibliothèque, connexions qui vieillissent, cache de métadonnées. Le relancer régulièrement est la pratique recommandée par la documentation Symfony. En production classique, c'est **Supervisor** ou **systemd** qui relancent ; ici, c'est notre boucle de six lignes.

> [!NOTE]
> Le `--memory-limit=128M` est aussi un **budget**. Faisons le compte : Caddy + 2 workers web + worker Messenger ≈ 200 Mo mesurés. Le worker Messenger ne pourra jamais dépasser 128 Mo sans être relancé. On reste sous 512 Mo même dans le pire cas raisonnable.

### 3.3 Ce que ce choix coûte

Rien n'est gratuit, même quand c'est gratuit. Sois capable d'énoncer les limites de cette solution :

1. **Un seul processus de supervision très simple.** Si le sous-shell lui-même meurt (très improbable), plus de worker, et personne ne le saura. Supervisor saurait le relancer.
2. **Les logs sont mélangés.** Les sorties du worker et du serveur web arrivent dans le même flux. C'est en fait pratique pour une démo : tout est dans l'onglet Logs de Render.
3. **Pas de mise à l'échelle séparée.** On ne peut pas avoir 1 serveur web et 5 workers. Pour une démo, aucune importance.
4. **Arrêt brutal possible.** Au redéploiement, le conteneur reçoit un signal d'arrêt ; le worker en arrière-plan peut être tué au milieu d'un message. Ce n'est pas grave **grâce au travail des modules précédents** : le transport Doctrine ne supprime un message qu'après son traitement réussi (il sera redistribué), et nos handlers sont **idempotents** (Module 6 : la `PaymentInbox` ignore un événement déjà traité). C'est exactement pour ce genre de situation qu'on a construit l'idempotence.

> [!ANALOGIE]
> C'est le food-truck à un seul employé : il fait la caisse et la cuisine. Ça marche très bien pour 30 clients par jour. Pour 3 000, on embauche (Background Worker payant, ou un VPS). Ce qui compte, c'est que la recette (le code) n'a pas à changer le jour où l'on embauche.

### 3.4 Un seul conteneur : le verrou local

Dans `render.yaml` :

```yaml
      # One container: a local lock store is enough.
      - key: LOCK_DSN
        value: flock
```

En local, `api/.env` déclare `LOCK_DSN=postgresql+advisory://app:app@database:5432/fety` : les verrous du composant Lock (Module 5) sont des **verrous consultatifs PostgreSQL**, partagés par tous les processus connectés à la base. C'est nécessaire dès qu'il y a **plusieurs machines**.

En production, il n'y a **qu'un conteneur**. `flock` (verrou sur un fichier du disque local) suffit : tous les processus PHP du conteneur voient le même disque. Et cela évite un autre problème que l'on va voir avec Neon : les verrous consultatifs sont liés à une **session** PostgreSQL, ce qui se marie mal avec certains intermédiaires de connexion. Retiens la règle : **le magasin de verrous doit être partagé par tous ceux qui se disputent la ressource**. Un conteneur → `flock`. Plusieurs → base ou Redis.

## 4. Le Blueprint Render : l'infrastructure en code

### 4.1 Qu'est-ce qu'un Blueprint ?

Tu pourrais créer le service Render à la main, en remplissant un formulaire. Mais dans six mois, tu ne te souviendras plus des 14 variables d'environnement. Un **Blueprint** est un fichier `render.yaml` à la racine du dépôt qui **décrit** le service. Render le lit et crée (ou met à jour) l'infrastructure. C'est de l'**infrastructure en code** (*Infrastructure as Code*, IaC) : versionnée, relue, reproductible. Le même principe, à plus grande échelle, s'appelle Terraform ou Kubernetes.

Voici le fichier complet (`render.yaml`), commenté ensuite par blocs :

```yaml
services:
  - type: web
    name: fety-api
    runtime: docker
    region: frankfurt
    plan: free
    rootDir: api
    dockerfilePath: ./Dockerfile # last stage = frankenphp_prod (worker mode)
    dockerContext: .
    healthCheckPath: /api/events
    autoDeploy: true
    buildFilter:
      paths: [api/**]
    envVars:
      - key: APP_ENV
        value: prod
      - key: APP_SECRET
        generateValue: true
      # Caddy listens on plain HTTP: Render terminates TLS in front of it.
      - key: SERVER_NAME
        value: ':10000'
      - key: PORT
        value: '10000'
      # FrankenPHP starts one PHP worker per CPU by default; 2 fit in the 512 MB plan (~200 MB used).
      - key: FRANKENPHP_WORKER_CONFIG
        value: num 2
      # The Messenger consumer runs in the same container (no paid worker service).
      - key: RUN_WORKER
        value: '1'
      - key: TRUSTED_PROXIES
        value: REMOTE_ADDR
      # postgresql://USER:PASSWORD@ep-xxx.eu-central-1.aws.neon.tech/fety?serverVersion=16&charset=utf8&sslmode=require
      # Use the DIRECT endpoint, not "-pooler" (pgbouncer transaction mode breaks the Messenger transport).
      - key: DATABASE_URL
        sync: false
      # One container: a local lock store is enough.
      - key: LOCK_DSN
        value: flock
      # Key pair generated at boot with this passphrase (tokens are reset by a redeploy: fine for a demo).
      - key: JWT_PASSPHRASE
        generateValue: true
      - key: PAYMENT_PROVIDER
        value: fake
      - key: FAKE_PAYMENT_SECRET
        generateValue: true
      # The Vercel URL of the front, e.g. https://fety.vercel.app (payment redirects, e-mail links).
      - key: FRONT_URL
        sync: false
      # null://null = e-mails are built but not sent. For real mails: an SMTP DSN (Brevo, Resend...).
      - key: MAILER_DSN
        value: null://null
```

### 4.2 Le bloc « service »

- **`type: web`** : un service qui reçoit du trafic HTTP (par opposition à `worker` ou `cron`).
- **`runtime: docker`** : Render construit notre `Dockerfile` au lieu d'utiliser un environnement PHP tout prêt.
- **`region: frankfurt`** et **`plan: free`** : vus plus haut.
- **`rootDir: api`** : le dépôt est un **monorepo** (`api/` + `front/`). Render travaille dans `api/`. `dockerfilePath` et `dockerContext` sont relatifs à ce dossier.
- **`healthCheckPath: /api/events`** : après chaque déploiement, Render appelle cette URL. Tant qu'elle ne répond pas 2xx, l'ancienne version continue de servir le trafic : un déploiement cassé ne remplace pas une version qui marche. On a choisi `/api/events` parce que c'est une route **publique** (pas de JWT) qui touche **la base** : si elle répond, Symfony, Doctrine et Neon fonctionnent.
- **`autoDeploy: true`** + **`buildFilter.paths: [api/**]`** : chaque `git push` sur la branche suivie redéploie, **mais seulement** si un fichier sous `api/` a changé. Modifier le front ou le livre ne reconstruit pas l'image (5 minutes de build économisées, et pas de redémarrage inutile).

> [!ASTUCE]
> `/api/events` comme healthcheck a un défaut : c'est une requête relativement lourde (collection paginée). Une API à fort trafic exposerait un `/health` minimal (un `SELECT 1`). Pour une démo, réutiliser une vraie route a l'avantage de tester vraiment le chemin complet. C'est un compromis à savoir défendre.

### 4.3 Le réseau : `SERVER_NAME` et `PORT`

```yaml
      # Caddy listens on plain HTTP: Render terminates TLS in front of it.
      - key: SERVER_NAME
        value: ':10000'
      - key: PORT
        value: '10000'
```

En local, `SERVER_NAME=":80"`. Mais Caddy, si on lui donne un **nom de domaine**, essaie d'obtenir lui-même un certificat HTTPS (Let's Encrypt). Ce n'est pas son rôle ici : **Render termine le TLS**. Le répartiteur de charge de Render reçoit le HTTPS, le déchiffre, et transmet la requête **en HTTP** au conteneur, sur le port indiqué par `PORT`. `SERVER_NAME=':10000'` dit à Caddy : « écoute en HTTP simple sur le port 10000, quel que soit le nom d'hôte ».

**Terminer le TLS** veut dire : c'est à cet endroit que la connexion chiffrée s'arrête. Au-delà, dans le réseau privé de Render, la requête circule en clair.

### 4.4 Les variables : valeurs, générées, secrètes

Trois sortes de variables dans `envVars` :

| Forme | Exemple | Signification |
|---|---|---|
| `value: ...` | `APP_ENV: prod` | Valeur en clair, versionnée dans Git. **Jamais de secret.** |
| `generateValue: true` | `APP_SECRET`, `JWT_PASSPHRASE`, `FAKE_PAYMENT_SECRET` | Render génère une valeur aléatoire à la création, la garde, ne l'affiche pas dans Git |
| `sync: false` | `DATABASE_URL`, `FRONT_URL` | Render te **demande** la valeur dans le tableau de bord à la création |

C'est la gestion des **secrets** : aucun mot de passe, aucune clé n'apparaît dans le dépôt. Le mot de passe Neon n'existe que dans Neon et dans le tableau de bord Render. `APP_SECRET` (qui signe notamment les jetons CSRF et les URL signées de Symfony) est généré par Render et personne ne le connaît, pas même toi.

> [!ATTENTION]
> Une erreur classique : mettre la `DATABASE_URL` de production dans `api/.env` « pour tester », puis commiter. Ton mot de passe est alors dans l'historique Git **pour toujours** (même si tu le supprimes au commit suivant). Si cela t'arrive : **change le mot de passe** dans Neon immédiatement. Supprimer le commit ne suffit pas, les dépôts publics sont aspirés par des robots en quelques minutes.

### 4.5 Les clés JWT générées au démarrage

```yaml
      # Key pair generated at boot with this passphrase (tokens are reset by a redeploy: fine for a demo).
      - key: JWT_PASSPHRASE
        generateValue: true
```

Les clés JWT ne sont **pas** dans l'image (exclues par `.dockerignore`, jamais commitées). Le début de l'entrypoint (déjà présent depuis le Module 3) les génère si elles manquent :

```bash
	# JWT key pair: generated once, kept in config/jwt/, never committed
	if [ ! -f config/jwt/private.pem ]; then
		php bin/console lexik:jwt:generate-keypair --skip-if-exists
	fi
```

Sur Render (offre gratuite), le disque du conteneur est **éphémère** : à chaque redéploiement ou redémarrage, on repart de l'image, donc sans clés, donc on en génère de **nouvelles**. Conséquence : les JWT d'accès signés avec l'ancienne clé deviennent invalides. Pour une démo, c'est acceptable, et `DEPLOY.md` le signale.

> [!NOTE]
> Nuance intéressante : les **refresh tokens** ne sont pas signés par la clé JWT. Ce sont des chaînes aléatoires stockées (hachées) **en base** (Module 3), et la base est chez Neon, pas dans le conteneur. Après un redéploiement, le JWT d'accès d'un utilisateur est refusé (401), mais le client du Module 10 tente alors un refresh, qui peut réussir puisque le refresh token est toujours en base. L'utilisateur ne s'aperçoit de rien. L'exercice 11.4 te fait vérifier ce raisonnement.

Pour des clés **stables** (une vraie production), on les fournirait sous forme de variables d'environnement (`JWT_SECRET_KEY` et `JWT_PUBLIC_KEY` peuvent contenir le contenu PEM au lieu d'un chemin) ou de **fichiers secrets** Render.

### 4.6 Les autres variables

- **`PAYMENT_PROVIDER: fake`** : la passerelle de démo du Module 6. Pas de compte Stripe nécessaire, pas de vraie carte. `FAKE_PAYMENT_SECRET` signe les faux webhooks (HMAC), généré par Render.
- **`FRONT_URL`** : l'URL publique du front. L'API s'en sert pour construire l'URL de la page de paiement de démo (`FakeGateway`, Module 10 section 8.3) et les liens des e-mails.
- **`MAILER_DSN: null://null`** : le transport **null** de Symfony Mailer construit l'e-mail (Twig, PDF en pièce jointe : tout le code s'exécute) mais ne l'envoie pas. Pour envoyer de vrais e-mails, remplace par un DSN SMTP d'un service comme Brevo ou Resend (offres gratuites limitées). Attention alors : une démo publique qui envoie des e-mails à n'importe quelle adresse saisie peut servir à spammer.
- **`TRUSTED_PROXIES: REMOTE_ADDR`** : section 6.

## 5. La base de données : Neon

### 5.1 Créer le projet (clic par clic)

1. Va sur `https://neon.tech` et crée un compte (connexion GitHub possible).
2. **New project** :
   - *Project name* : `fety` ;
   - *Postgres version* : **16** (la même qu'en local : `postgres:16-alpine` dans `compose.yaml`) ;
   - *Region* : **AWS Europe Central 1 (Frankfurt)**.
3. **Create project**. Neon crée une base nommée `neondb` et un utilisateur propriétaire.
4. Sur le tableau de bord du projet, clique **Connect**. Une fenêtre affiche la chaîne de connexion.
5. **Décoche « Connection pooling »**. L'hôte change : il ne contient plus `-pooler`. Tu dois avoir quelque chose comme `ep-cool-name-123456.eu-central-1.aws.neon.tech`.
6. Copie l'URL et transforme-la au format Doctrine :

```text
postgresql://USER:PASSWORD@ep-xxx.eu-central-1.aws.neon.tech/neondb?serverVersion=16&charset=utf8&sslmode=require
```

- `serverVersion=16` évite à Doctrine d'interroger le serveur pour connaître sa version (et garantit le bon dialecte SQL) ;
- `sslmode=require` impose le chiffrement : la connexion traverse Internet entre Render et Neon (même s'ils sont dans la même région AWS, ce sont deux comptes différents).

> [!ASTUCE]
> Garde cette URL dans un gestionnaire de mots de passe, pas dans un fichier texte sur ton bureau. Tu en auras besoin deux fois : dans Render, et pour charger les fixtures (section 8).

### 5.2 Pourquoi l'URL directe et pas le pooler ?

C'est la question la plus technique du module, et une excellente question d'entretien.

Un **pooler** de connexions (Neon utilise **PgBouncer**) est un intermédiaire entre l'application et PostgreSQL. PostgreSQL supporte mal des milliers de connexions (chaque connexion est un processus). Le pooler maintient quelques vraies connexions et les **prête** aux clients. Neon le configure en **mode transaction** : une vraie connexion t'est prêtée **le temps d'une transaction**, puis rendue au pot commun. La transaction suivante du même client peut passer par une **autre** connexion physique.

Ce mode casse tout ce qui repose sur l'état d'une **session** PostgreSQL :

| Fonctionnalité | Utilisée par Fety ? | Pourquoi elle casse en mode transaction |
|---|---|---|
| `LISTEN` / `NOTIFY` | Transport Messenger Doctrine sur PostgreSQL (attente de messages) | L'abonnement `LISTEN` est fait sur une connexion qui est rendue au pot : les notifications n'arrivent pas au bon client |
| Verrous consultatifs de session (`pg_advisory_lock`) | `LOCK_DSN=postgresql+advisory://...` en local (Module 5) | Le verrou est pris sur une connexion et relâché... sur une autre, ou reste orphelin |
| Requêtes préparées nommées | PDO / Doctrine selon la configuration | La préparation est faite sur une connexion, l'exécution sur une autre |
| `SET` de session (fuseau, etc.) | Configuration de connexion | Le réglage est perdu à la transaction suivante |

Le commentaire de `render.yaml` le dit en une ligne : *pgbouncer transaction mode breaks the Messenger transport*. On a d'ailleurs déjà vu la conséquence pour les verrous : `LOCK_DSN=flock` en production.

Et le pooler, on en a besoin ? Non. Notre conteneur ouvre au maximum quelques connexions : 2 workers web (une connexion persistante chacun en worker mode) + le worker Messenger + quelques commandes. Les limites de connexions directes de Neon sont très au-dessus. Le pooler résout un problème que nous n'avons pas (des centaines d'instances *serverless* qui ouvrent chacune une connexion) et en crée un que nous ne voulons pas.

> [!ANALOGIE]
> Le pooler en mode transaction, c'est un parking de vélos partagés : tu prends un vélo pour un trajet, tu le rends, le trajet suivant tu en prends un autre. Parfait pour aller du point A au point B. Mais si tu as accroché ton sac au vélo (un `LISTEN`, un verrou), tu ne le retrouveras pas au trajet suivant.

### 5.3 Neon s'endort aussi

L'offre gratuite de Neon **suspend** la base après quelques minutes d'inactivité (*scale to zero*). La première requête suivante la réveille, ce qui prend de quelques centaines de millisecondes à quelques secondes. C'est invisible la plupart du temps, mais combiné au réveil de Render (section 9), la toute première visite peut être lente. Le moniteur UptimeRobot de la section 9 garde les deux éveillés, puisque `/api/events` touche la base.

Et le worker Messenger ? Il interroge la table `messenger_messages` régulièrement. Il empêche donc la base de s'endormir tant que le conteneur Render est éveillé. C'est un effet de bord à connaître : il consomme des heures de calcul Neon (le quota gratuit est exprimé en heures de calcul par mois). Pour une démo avec une petite base, le quota est largement suffisant au moment de la rédaction ; garde un œil sur la page **Usage** de Neon le premier mois.

## 6. Trusted proxies : retrouver la vraie adresse IP

### 6.1 Le problème

Quand un client appelle l'API en production, la requête traverse des intermédiaires :

```text
client (IP 102.16.x.x, Antananarivo)
   │ HTTPS
   ▼
Vercel (rewrite /api/*)            ── ajoute X-Forwarded-For: 102.16.x.x
   │ HTTPS
   ▼
répartiteur de charge Render       ── termine TLS, complète X-Forwarded-For
   │ HTTP
   ▼
conteneur FrankenPHP : REMOTE_ADDR = IP du répartiteur Render
```

Pour PHP, l'adresse IP de l'appelant (`REMOTE_ADDR`) est celle du **dernier intermédiaire**, le répartiteur de Render. Toutes les requêtes semblent venir de la même poignée d'adresses. Or Fety utilise l'adresse IP à plusieurs endroits :

- **le limiteur de tentatives de connexion** (*login throttling*, Module 3) ;
- **le rate limiter d'inscription** (Module 3) ;
- **le rate limiter du refresh** (`key: ip` dans `gesdinet_jwt_refresh_token.yaml`).

Sans correction, cinq mauvais mots de passe tapés par cinq personnes différentes bloquent la connexion **pour tout le monde**. Une attaque de déni de service à la portée d'un enfant.

### 6.2 Les en-têtes `X-Forwarded-*`

Les intermédiaires ajoutent des en-têtes pour transmettre l'information d'origine :

- **`X-Forwarded-For`** : la liste des adresses IP traversées, de la plus ancienne (le client) à la plus récente ;
- **`X-Forwarded-Proto`** : le schéma d'origine (`https`), puisque le conteneur reçoit du HTTP ;
- **`X-Forwarded-Host`** / **`X-Forwarded-Port`** : l'hôte et le port demandés par le client.

Mais **n'importe qui** peut envoyer ces en-têtes. Un attaquant qui appelle directement l'API avec `X-Forwarded-For: 1.2.3.4` changerait d'adresse IP à volonté et contournerait le limiteur. Symfony ne fait donc confiance à ces en-têtes **que** s'ils viennent d'un **proxy de confiance** (*trusted proxy*).

### 6.3 La configuration

Fichier `api/config/packages/framework.yaml` :

```yaml
framework:
    secret: '%env(APP_SECRET)%'

    # Behind a load balancer (Render) and a rewrite proxy (Vercel): trust the
    # X-Forwarded-* headers so rate limiters see the real client IP.
    # Prod: TRUSTED_PROXIES=REMOTE_ADDR (the platform's proxy is the only peer).
    trusted_proxies: '%env(TRUSTED_PROXIES)%'
    trusted_headers: ['x-forwarded-for', 'x-forwarded-proto', 'x-forwarded-port', 'x-forwarded-host']
```

Et dans `api/.env`, une valeur par défaut vide (aucun proxy de confiance en local) :

```ini
# Comma-separated proxy IPs/ranges whose X-Forwarded-* headers are trusted
# (prod on Render: REMOTE_ADDR). Empty locally.
TRUSTED_PROXIES=
```

En production, `TRUSTED_PROXIES=REMOTE_ADDR`. C'est une valeur spéciale de Symfony : « fais confiance à **l'adresse qui m'appelle directement**, quelle qu'elle soit ». Est-ce dangereux ? Seulement si quelqu'un peut appeler le conteneur sans passer par le répartiteur. Sur Render, c'est impossible : le conteneur n'est joignable **que** par le répartiteur de la plateforme. Le commentaire le dit : *the platform's proxy is the only peer*. On ne connaît pas les adresses IP du répartiteur de Render à l'avance (elles changent), d'où cette valeur dynamique.

`trusted_headers` liste les en-têtes acceptés. On n'inclut pas `forwarded` (la version normalisée RFC 7239), que les plateformes utilisent peu, pour ne pas ouvrir une porte inutile.

> [!ATTENTION]
> `TRUSTED_PROXIES=REMOTE_ADDR` sur un serveur **directement exposé** à Internet (un VPS sans reverse proxy devant) serait une faille : tout client deviendrait « proxy de confiance » et pourrait falsifier son adresse IP. Cette valeur n'est sûre que derrière une plateforme qui garantit le passage par son proxy.

### 6.4 Un effet bonus : `https` et les URL générées

Grâce à `x-forwarded-proto`, Symfony sait que le client parle en **HTTPS**, alors que le conteneur reçoit du HTTP. `$request->isSecure()` renvoie `true`, et les URL absolues générées par Symfony commencent par `https://`. Sans cela, les IRI absolues ou les liens générés pourraient sortir en `http://`.

### 6.5 Et Vercel au milieu ?

Avec la réécriture Vercel (section 7), il y a **deux** intermédiaires. Symfony parcourt `X-Forwarded-For` de **droite à gauche** en retirant les adresses de confiance ; la première adresse qui n'est pas de confiance est considérée comme le client. Avec `REMOTE_ADDR` seul comme proxy de confiance, cette adresse sera celle que le répartiteur Render a vue, c'est-à-dire **celle de Vercel** si Vercel n'est pas lui-même déclaré de confiance.

> [!ATTENTION]
> C'est un point à **vérifier** sur ton propre déploiement (exercice 11.5) : selon la façon dont Vercel et Render remplissent `X-Forwarded-For`, l'adresse vue par les rate limiters peut être celle du client ou celle d'un serveur de Vercel. Dans le second cas, les clients qui passent par le même serveur Vercel partagent le même compteur. Pour une démo, l'impact est faible ; pour une vraie production, on ajouterait les plages d'adresses de l'intermédiaire à `TRUSTED_PROXIES` ou on lirait un en-tête dédié de la plateforme. Savoir **poser la question** vaut déjà beaucoup en entretien.

## 7. Le front sur Vercel

### 7.1 La règle d'or : une seule origine

Au Module 10, tu as vu que le proxy Vite donne une seule origine au navigateur en développement. En production, on veut **la même chose**. Pourquoi ne pas simplement appeler `https://fety-api.onrender.com/api/...` depuis `https://fety.vercel.app` ?

- Il faudrait configurer **CORS** sur l'API.
- Le cookie de refresh serait posé par `onrender.com` alors que la page est sur `vercel.app` : c'est un **cookie tiers** (*third-party cookie*). Il faudrait `SameSite=None`, et les navigateurs bloquent de plus en plus les cookies tiers (Safari les bloque déjà par défaut). La session ne survivrait pas au rechargement chez une partie des visiteurs.
- Le code du front devrait connaître l'URL de l'API (variable de build).

La solution : faire passer `/api/*` **par Vercel**. Fichier `front/vercel.json` :

```json
{
  "$schema": "https://openapi.vercel.sh/vercel.json",
  "framework": "vite",
  "buildCommand": "npm run build",
  "outputDirectory": "dist",
  "rewrites": [
    { "source": "/api/:path*", "destination": "https://fety-api.onrender.com/api/:path*" },
    { "source": "/((?!assets/).*)", "destination": "/index.html" }
  ]
}
```

Une **réécriture** (*rewrite*) est différente d'une **redirection** (*redirect*) :

- une **redirection** répond au navigateur « va voir ailleurs » (code 301/302) ; le navigateur change d'URL et parle directement à l'autre serveur ;
- une **réécriture** est faite **côté serveur** : Vercel va chercher la réponse auprès de Render et la renvoie comme si elle venait de lui. Le navigateur **ne voit jamais** `onrender.com`.

Pour le navigateur, `https://fety.vercel.app/api/auth/refresh` est une URL de `fety.vercel.app`. Le cookie posé par la réponse (`path=/api/auth`) appartient à `fety.vercel.app`. C'est un cookie **interne** (*first-party*), `SameSite=Lax` suffit. **Le code du front n'a pas changé d'une ligne** entre le développement et la production.

```text
Dev  : navigateur ─► localhost:5173 ─(proxy Vite)───► localhost:8000
Prod : navigateur ─► fety.vercel.app ─(rewrite)─────► fety-api.onrender.com
       même origine dans les deux cas : URL relatives, cookie first-party, pas de CORS
```

### 7.2 La seconde règle : le routage côté client

```json
    { "source": "/((?!assets/).*)", "destination": "/index.html" }
```

Notre front est une **SPA** (*Single Page Application*) : il n'y a qu'un fichier HTML, et c'est React Router qui affiche la bonne page selon l'URL. Si un visiteur ouvre directement `https://fety.vercel.app/orders/123` (ou recharge cette page), Vercel cherche un fichier `orders/123`, ne le trouve pas, et répond 404. Cette règle renvoie `index.html` pour **toute** URL… sauf celles qui commencent par `assets/` (les fichiers JS et CSS produits par Vite, qui doivent être servis tels quels). `(?!assets/)` est une **assertion négative** d'expression régulière : « ne commence pas par `assets/` ».

L'ordre compte : la règle `/api/` est évaluée **avant** la règle générale. Sinon, les appels à l'API recevraient `index.html`.

> [!NOTE]
> Vercel sert d'abord les fichiers qui existent réellement dans `dist/` (par exemple `index.html` lui-même) avant d'appliquer les réécritures. La règle générale ne touche donc que les chemins qui n'existent pas.

### 7.3 Le coût de la réécriture

Chaque appel d'API fait un détour par un serveur de Vercel. Vercel sert depuis un serveur proche du visiteur, qui relaie vers Francfort. En pratique, l'ajout est de l'ordre de quelques dizaines de millisecondes, largement compensé par la simplicité gagnée. Et c'est une configuration très courante (*Backend For Frontend* léger).

Une limite : les réécritures vers une destination externe ont un **délai maximal** côté Vercel. Si Render dort et met 50 secondes à se réveiller, la toute première requête peut échouer avec une erreur de passerelle (502/504) côté Vercel. Le moniteur UptimeRobot (section 9) règle ce problème.

### 7.4 Déployer sur Vercel (clic par clic)

1. Va sur `https://vercel.com/new` et connecte ton compte GitHub (ou GitLab).
2. **Import** le dépôt `fety-tuto`.
3. **Root Directory** : clique **Edit** et choisis **`front`**. C'est le réglage important : Vercel doit travailler dans le sous-dossier du monorepo. Le reste (framework, commande de build, dossier de sortie, réécritures) est lu dans `front/vercel.json`.
4. **Deploy**. Le build lance `npm run build` : la vérification TypeScript du Module 10 s'exécute ; un front mal typé ne se déploie pas.
5. Dans **Settings → General**, renomme le projet en `fety` (ou un autre nom libre) pour obtenir `https://fety.vercel.app`. Si le nom est pris, Vercel te donne une URL avec un suffixe.

Deux URL doivent être cohérentes de part et d'autre :

| Où | Quoi | Valeur |
|---|---|---|
| `front/vercel.json` (Git) | destination de la réécriture | l'URL Render exacte (`https://fety-api.onrender.com`, ou avec suffixe) |
| Render → variables | `FRONT_URL` | l'URL Vercel exacte (`https://fety.vercel.app`) |

> [!ATTENTION]
> Si Render a ajouté un suffixe à ton service (le nom `fety-api` est déjà pris par quelqu'un d'autre : c'est très probable pour toi, puisque le dépôt de référence l'utilise), tu **dois** corriger la destination dans **ton** `front/vercel.json` et pousser. Sinon ton front appellera… l'API de quelqu'un d'autre, ou rien du tout.

Par défaut, Vercel déploie aussi chaque branche et chaque pull request sur une URL de **prévisualisation** (*preview*). Pratique pour tester le front. Ces URL appellent la même API de production via la réécriture : attention à ce que tu y fais.

## 8. Déployer l'API pas à pas

### 8.1 Créer le Blueprint (clic par clic)

1. Pousse ton dépôt `fety-tuto` sur GitHub ou GitLab, avec `render.yaml` à la racine, et `api/config/packages/framework.yaml`, `api/.env`, `api/frankenphp/docker-entrypoint.sh` modifiés comme dans les sections 3 et 6.
2. Va sur `https://dashboard.render.com`, crée un compte, connecte ton fournisseur Git.
3. **New → Blueprint**. Choisis le dépôt.
4. Render lit `render.yaml` et affiche le service `fety-api` à créer, avec **deux champs à remplir** (les `sync: false`) :
   - `DATABASE_URL` : l'URL Neon **directe** (section 5.1) ;
   - `FRONT_URL` : l'URL Vercel. Si tu ne l'as pas encore, mets `https://fety.vercel.app` et corrige plus tard.
5. **Apply**. Le premier build commence.

### 8.2 Suivre le premier déploiement

Le premier build prend environ 5 minutes (aucune couche en cache). Ouvre l'onglet **Logs** du service. Tu dois voir, dans l'ordre :

Résultat attendu (extrait, la partie démarrage) :

```text
==> Deploying...
Waiting for database to be ready...
[notice] Migrating up to DoctrineMigrations\Version2026...
[notice] finished in 1234ms, used 20M memory, 12 migrations executed, 45 sql queries
Messenger worker started in background.
{"level":"info","msg":"FrankenPHP started 🐘","php_version":"8.4.x","num_threads":...}
==> Your service is live 🎉
```

Que s'est-il passé ? L'entrypoint (`api/frankenphp/docker-entrypoint.sh`) a :

1. constaté que `vendor/` n'est pas vide (il est dans l'image) et sauté `composer install` ;
2. généré les clés JWT (absentes de l'image) ;
3. attendu que la base réponde (`SELECT 1`, jusqu'à 60 tentatives) ;
4. appliqué les **migrations** (`RUN_MIGRATIONS` vaut `1` par défaut) en mode `--all-or-nothing` : soit toutes passent, soit aucune ;
5. lancé le worker Messenger en arrière-plan ;
6. démarré FrankenPHP.

Les migrations appliquées **automatiquement au démarrage** sont pratiques pour un conteneur unique. Avec plusieurs instances, deux conteneurs pourraient lancer les migrations en même temps ; on les exécuterait alors dans une étape dédiée avant le déploiement (Render propose une *pre-deploy command* sur les offres payantes).

Vérifie dans un navigateur ou avec `curl` :

```bash
curl -s -o /dev/null -w "%{http_code}\n" https://fety-api.onrender.com/api/events
```

Résultat attendu :

```text
200
```

La collection est vide : la base est neuve. Prochaine étape, les données.

### 8.3 Charger les fixtures depuis ton conteneur local

Les fixtures (Module 2 : Foundry, stories, comptes de démo) sont des **outils de développement**. `DoctrineFixturesBundle` et Foundry sont dans `require-dev` : l'image de production, construite avec `--no-dev`, **ne les contient pas**. Impossible de lancer `doctrine:fixtures:load` sur Render.

L'astuce de `DEPLOY.md` : on lance la commande depuis **ton conteneur de développement local**, qui a tout le code de dev, mais en le faisant pointer sur la base **Neon** :

```bash
cd D:\Projects\fety-tuto\api
docker compose exec -e APP_ENV=dev -e DATABASE_URL='<URL Neon>' php bin/console doctrine:migrations:migrate -n
docker compose exec -e APP_ENV=dev -e DATABASE_URL='<URL Neon>' php bin/console doctrine:fixtures:load -n
```

- **`-e DATABASE_URL='...'`** remplace la variable **pour cette commande seulement**. Les guillemets simples sont importants : l'URL contient `&`, que le shell interpréterait sinon.
- **`-e APP_ENV=dev`** garantit que les bundles de dev (fixtures, Foundry) sont chargés.
- La première commande s'assure que le schéma est à jour (normalement, Render l'a déjà fait ; elle doit répondre qu'il n'y a rien à migrer).
- **`-n`** (*no interaction*) : `doctrine:fixtures:load` demande sinon confirmation avant de **vider** la base.

Résultat attendu (la seconde commande) :

```text
  > purging database
  > loading App\DataFixtures\AppFixtures
```

> [!ATTENTION]
> `doctrine:fixtures:load` **purge** la base avant de charger. Sur une vraie production, c'est une catastrophe. Ici, c'est voulu : c'est une démo, et tu peux même t'en servir pour remettre la démo à zéro. Mais **relis toujours** la `DATABASE_URL` avant d'appuyer sur Entrée. Une astuce : dans Neon, crée une **branche** de base (Neon permet de « brancher » une base comme Git) pour tester tes manipulations.

Pourquoi est-ce possible depuis ton PC ? Parce que Neon est joignable depuis Internet (avec TLS et mot de passe). C'est aussi pour cela que le mot de passe doit être solide et secret.

Comptes de démo créés par les fixtures (`DEPLOY.md`) : `client@fety.test`, `orga@fety.test`, `orga2@fety.test`, `admin@fety.test`, mot de passe `demo1234`.

> [!NOTE]
> Le cache taggé des statistiques (Module 8) est stocké en base. Les fixtures ont purgé la base, donc le cache aussi : pas de chiffres périmés. Si tu avais un cache dans le système de fichiers du conteneur, il faudrait penser à le vider après un rechargement de données.

### 8.4 Point de contrôle : le parcours complet en production

1. Ouvre `https://fety.vercel.app` (ton URL). Le catalogue s'affiche (la première visite peut être lente si Render dormait).
2. Ouvre les outils de développement, onglet Réseau : les appels vont vers `fety.vercel.app/api/...`, **jamais** vers `onrender.com`.
3. Bouton « Client », réserve deux billets, paie sur la page de démo.
4. La page affiche « Paiement reçu, confirmation en cours… » puis « Payée » en quelques secondes : **le worker du conteneur fonctionne**.
5. Télécharge le PDF.
6. Recharge la page : tu es toujours connecté. **Le cookie de refresh fonctionne à travers la réécriture.**
7. Dans l'onglet Application → Cookies de `fety.vercel.app`, tu vois le cookie de refresh, `HttpOnly`, `Secure`, chemin `/api/auth`.
8. Déconnecte-toi, connecte-toi en « Organisateur » : le tableau de bord affiche ta vente.

Si l'étape 4 bloque, le worker ne tourne pas : section 10.

## 9. Garder l'API éveillée : UptimeRobot

### 9.1 Le sommeil de Render

Le service web gratuit de Render **s'endort après 15 minutes sans trafic**. Le conteneur est arrêté. À la requête suivante, Render le redémarre : démarrage du conteneur, entrypoint (attente de la base, migrations déjà à jour, génération de nouvelles clés JWT !), démarrage de FrankenPHP. Environ **50 secondes** pendant lesquelles le visiteur voit un spinner… ou une erreur, si la réécriture Vercel abandonne avant.

Autre conséquence, plus sournoise : pendant que le conteneur dort, **le worker dort aussi**. Le Scheduler n'expire pas les commandes impayées. Ce n'est pas grave (il les rattrape au réveil, puisque la tâche cherche toutes les commandes dont la date d'expiration est passée), mais c'est bon à savoir.

### 9.2 Un moniteur gratuit

**UptimeRobot** est un service de **surveillance** (*monitoring*) : il appelle une URL à intervalles réguliers et t'alerte si elle ne répond pas. Effet secondaire utile : il génère du trafic, donc Render ne s'endort plus.

1. Crée un compte sur `https://uptimerobot.com`.
2. **Add New Monitor** :
   - *Monitor Type* : **HTTP(s)** ;
   - *Friendly Name* : `Fety API` ;
   - *URL* : `https://fety-api.onrender.com/api/events` (ton URL Render) ;
   - *Monitoring Interval* : **5 minutes**.
3. Active l'alerte par e-mail : tu seras prévenu si la démo tombe, **avant** le recruteur.

Pourquoi l'URL Render directe et pas `fety.vercel.app/api/events` ? Les deux marcheraient. L'URL directe surveille l'API seule (une panne Vercel ne déclencherait pas d'alerte API) et ne consomme pas le quota de réécritures de Vercel.

Est-ce « tricher » avec l'offre gratuite ? Le calcul est dans `DEPLOY.md` : *les 750 h/mois gratuites de Render couvrent un service actif en permanence*. Un mois fait au plus 744 heures. Un service actif en continu reste dans le quota. En revanche, si tu avais **deux** services gratuits éveillés en permanence, tu dépasserais.

> [!NOTE]
> Bonus : avec un moniteur toutes les 5 minutes, ton worker Messenger tourne en continu, le Scheduler expire les commandes à l'heure, et les clés JWT ne sont régénérées qu'aux redéploiements. La démo se comporte comme une vraie production.

## 10. Diagnostiquer une panne

Un jour, la démo ne marchera pas. Voici la méthode, puis les pannes typiques.

### 10.1 La méthode : remonter la chaîne

```text
1. Le front s'affiche-t-il ?                 non → Vercel (onglet Deployments, logs de build)
2. /api/events via Vercel répond-il ?       non → passer à 3
3. /api/events direct sur Render répond-il ? non → Render (Logs, Events)
                                             oui → la réécriture vercel.json est fausse
4. Les logs Render montrent-ils une erreur ? oui → la lire (SQLSTATE, OOM, clé JWT…)
5. Le worker tourne-t-il ?                  chercher « Messenger worker started » et ses messages
```

On teste **chaque maillon** séparément, du plus proche du visiteur au plus profond. Un 502 dans le navigateur ne dit pas où est le problème ; un `curl` direct sur Render, si.

### 10.2 Lire les logs Render

Dans le tableau de bord Render, service `fety-api` :

- **Logs** : la sortie du conteneur en direct (entrypoint, Caddy, PHP, worker). Il y a un champ de recherche : cherche `error`, `CRITICAL`, `SQLSTATE`, `Messenger`.
- **Events** : les déploiements, redémarrages, échecs de healthcheck, **Out of memory**.
- **Shell** : un terminal dans le conteneur (offres payantes seulement au moment de la rédaction). Sur l'offre gratuite, tout passe par les logs — raison de plus pour soigner ce que le conteneur écrit.

En `APP_ENV=prod`, Symfony écrit ses logs sur la **sortie d'erreur** (configuration Monolog par défaut de la recette Flex en production), donc ils apparaissent dans l'onglet Logs.

### 10.3 Les pannes typiques

| Symptôme | Où regarder | Cause probable | Correction |
|---|---|---|---|
| Le conteneur redémarre en boucle, pas d'erreur PHP | Events : *Out of memory* | Trop de workers FrankenPHP | `FRANKENPHP_WORKER_CONFIG=num 2` |
| `The database is not up or not reachable` puis arrêt | Logs | Mauvaise `DATABASE_URL`, mot de passe, `sslmode` absent | Recopier l'URL Neon, ajouter `sslmode=require` |
| `SQLSTATE[08006]` … `password authentication failed` | Logs | Mot de passe Neon changé ou mal copié | Mettre à jour la variable dans Render |
| Commande bloquée « en attente » | Logs : pas de `Messenger worker started` | `RUN_WORKER` absent ou ≠ `1` | Corriger la variable |
| Worker qui s'arrête/redémarre en boucle | Logs : erreur répétée toutes les 2 s | Erreur au démarrage du worker (souvent base injoignable ou pooler) | URL **directe** Neon |
| Le bouton « Payer » mène à une page 404 | URL dans la barre d'adresse | `FRONT_URL` faux | Corriger dans Render |
| Déconnecté à chaque rechargement | Onglet Réseau : appels vers `onrender.com` | Le front appelle l'API en direct | URL relatives + réécriture Vercel |
| 404 sur toutes les routes de l'API via Vercel | `curl` direct Render = 200 | Mauvaise destination dans `vercel.json` (suffixe) | Corriger, pousser |
| 404 en rechargeant `/orders/...` | Vercel | Règle SPA absente | Règle `/((?!assets/).*)` |
| Connexion bloquée pour tous après quelques échecs | Réponses 429 | Trusted proxies absents | `TRUSTED_PROXIES=REMOTE_ADDR` |
| Première visite : 502/504, puis ça marche | Vercel | Render dormait | UptimeRobot |
| Déploiement « failed », l'ancienne version sert encore | Events : healthcheck | `/api/events` ne répond pas 200 dans le délai | Lire les logs du nouveau conteneur |

> [!ASTUCE]
> Le **healthcheck qui protège** : si ton nouveau déploiement est cassé, Render garde l'ancien en ligne. Le site ne tombe pas, mais ton correctif n'est pas en ligne non plus. Pense à regarder l'état du déploiement après chaque `git push`, pas seulement le site.

### 10.4 Reproduire en local

La plupart des pannes de production se reproduisent avec l'image prod en local (section 2.3) : même image, mêmes variables. Si `docker run ... fety-api-prod` échoue chez toi, il échouera chez Render, et tu as un vrai terminal pour enquêter :

```bash
docker run --rm -it --network api_default -e "DATABASE_URL=postgresql://app:app@database:5432/fety?serverVersion=16&charset=utf8" -e APP_SECRET=test -e JWT_PASSPHRASE=test -e FAKE_PAYMENT_SECRET=test fety-api-prod php bin/console debug:container --env-vars
```

Cette commande liste les variables d'environnement utilisées par l'application et leur valeur : idéal pour repérer celle qui manque.

## 11. Secrets et mises à jour

### 11.1 Récapitulatif des secrets

| Secret | Où il vit | Qui le connaît | Rotation |
|---|---|---|---|
| Mot de passe Neon (dans `DATABASE_URL`) | Neon + variables Render + ton gestionnaire de mots de passe | Toi | Neon → *Reset password*, puis mettre à jour Render |
| `APP_SECRET` | Variables Render (généré) | Personne | Régénérer dans Render |
| `JWT_PASSPHRASE` + clés | Variables Render (généré) + disque éphémère | Personne | Chaque redéploiement régénère les clés |
| `FAKE_PAYMENT_SECRET` | Variables Render (généré) | Personne | Régénérer dans Render |
| Clés Stripe (si un jour `PAYMENT_PROVIDER=stripe`) | Variables Render (`sync: false`) | Toi | Tableau de bord Stripe |

Règles générales : un secret n'est **jamais** dans Git, jamais dans une image Docker, jamais dans un log. Il est **injecté** à l'exécution par la plateforme. Et chaque environnement a **ses propres** secrets : le `APP_SECRET` de prod n'est pas celui de ton PC.

> [!NOTE]
> Côté front, il n'y a **aucun** secret, et il ne peut pas y en avoir : tout ce qui est dans le JavaScript est lisible par le visiteur. Une variable `VITE_STRIPE_SECRET` serait publique dès le build. Seules des valeurs publiques (une clé publique Stripe, par exemple) peuvent aller dans le front.

### 11.2 Le cycle de mise à jour

D'après `DEPLOY.md` :

- `git push` → Render redéploie si `api/**` a changé (grâce à `buildFilter`), Vercel si `front/**` a changé (Vercel ignore aussi les commits qui ne touchent pas le *Root Directory*, selon les réglages du projet).
- Un redéploiement de l'API régénère les clés JWT.
- Les **migrations** s'appliquent au démarrage du nouveau conteneur. Une migration doit donc être **compatible** avec l'ancienne version du code pendant les quelques secondes où l'ancien conteneur sert encore : on ajoute une colonne (nullable) avant de l'utiliser, on ne la supprime qu'au déploiement suivant. C'est la base des déploiements **sans interruption** (*zero-downtime*).

Et la CI (Module 9) ? Elle tourne **en parallèle** du déploiement : Render ne l'attend pas. Pour une démo, c'est acceptable. En vrai, on désactiverait `autoDeploy` et on déclencherait le déploiement depuis la CI, **après** les tests (Render fournit un *deploy hook*, une URL à appeler).

## 12. Les limites du gratuit

Sois lucide sur ce que tu as déployé. C'est une **démo**, pas une production.

| Limite | Conséquence | Contournement gratuit |
|---|---|---|
| Render s'endort après 15 min | ~50 s au premier appel | UptimeRobot toutes les 5 min |
| 512 Mo de RAM, fraction de CPU | 2 workers PHP, réponses plus lentes sous charge | `num 2`, OPcache préchargé |
| Disque éphémère | Clés JWT régénérées, aucun fichier uploadé durable | Tout en base ; stockage objet (S3…) si besoin |
| Pas de worker séparé | Worker dans le conteneur | Boucle dans l'entrypoint |
| Pas de shell sur Render gratuit | Diagnostic par les logs seulement | Image prod en local |
| Neon : stockage et heures de calcul limités | Suffisant pour une démo | Surveiller *Usage* |
| Neon s'endort | Latence au réveil | Le moniteur garde la base active |
| Vercel Hobby : usage non commercial | Interdit pour un vrai client | Offre Pro |
| Pas d'e-mails réels | Les billets ne sont pas envoyés | PDF téléchargeable ; SMTP gratuit limité |
| Un seul conteneur | Aucune redondance : une panne = site tombé | Plusieurs instances (payant) |

Ce tableau est une excellente réponse à la question « Que changerais-tu pour une vraie production ? » : worker séparé et supervisé, au moins deux instances web, verrous et cache partagés (Redis ou base), clés JWT stables en secret, base avec sauvegardes et point de restauration, e-mails réels avec domaine authentifié (SPF, DKIM), migrations en étape de pré-déploiement, déploiement déclenché par la CI, surveillance des erreurs (Sentry) et des métriques.

> [!NOTE]
> **D'autres hébergeurs possibles.** Le principe (une image Docker + une base PostgreSQL + un front statique) est portable. Quelques alternatives, avec leurs compromis au moment de la rédaction :
> - **Fly.io** : exécute ton image Docker sur des micro-machines dans le monde entier (dont l'Europe et Johannesburg). Configuration par `fly.toml`, plusieurs **processus** par application (web + worker séparés, au même prix). Plus de contrôle, offre gratuite plus restreinte, carte bancaire souvent demandée.
> - **Railway** : très simple, détecte le `Dockerfile`, propose PostgreSQL et Redis en un clic, gère plusieurs services (web + worker). Facturation à l'usage avec un petit crédit d'essai plutôt qu'une offre gratuite permanente.
> - **Un VPS** (Hetzner, OVH, Scaleway, DigitalOcean… quelques euros par mois) : une vraie machine Linux. Tu y lances `docker compose` avec l'image prod, PostgreSQL, le worker supervisé, et FrankenPHP qui obtient lui-même son certificat HTTPS (`SERVER_NAME=api.ton-domaine.mg`). Aucune limite de sommeil, mais tu es responsable des mises à jour de sécurité, des sauvegardes et de la surveillance. Attention, dans ce cas, `TRUSTED_PROXIES` doit rester **vide** (aucun proxy devant) ou contenir l'adresse exacte de ton reverse proxy.
>
> Dans les trois cas, `render.yaml` ne sert plus, mais **tout le reste du module s'applique** : image prod, `num`, worker, URL directe, trusted proxies, réécriture même origine, secrets.

## 13. Tester ce qu'on a construit

Récapitulons les vérifications, de la plus locale à la plus globale.

| # | Vérification | Commande ou action | Attendu |
|---|---|---|---|
| 1 | L'image prod se construit | `docker build -t fety-api-prod .` (dans `api/`) | Pas d'erreur |
| 2 | Elle tient en mémoire | `docker run --memory=512m ...` + `docker stats` | ~200 Mo avec `num 2` |
| 3 | Le worker démarre | Logs du conteneur | `Messenger worker started in background.` |
| 4 | Le worker ne démarre pas en commande | `docker run ... fety-api-prod php bin/console about` | Pas de message de worker |
| 5 | Render est en ligne | `curl` sur `/api/events` (Render direct) | `200` |
| 6 | La réécriture fonctionne | `curl` sur `https://<front>/api/events` | `200`, même JSON |
| 7 | Le routage SPA fonctionne | Recharger `https://<front>/me/tickets` | Page de connexion, pas 404 Vercel |
| 8 | Le cookie est first-party | Onglet Application → Cookies | Cookie sur le domaine Vercel, path `/api/auth` |
| 9 | Paiement asynchrone | Parcours de démo | « Payée » en quelques secondes |
| 10 | Surveillance | UptimeRobot | Moniteur « Up » |

Pour le point 6 :

```bash
curl -s https://fety.vercel.app/api/events -H "Accept: application/json" | head -c 200
```

Résultat attendu (début, avec les fixtures chargées) :

```text
[{"id":"0193...","title":"...","slug":"...","category":"concert",...
```

## Ce qu'un recruteur peut te demander

1. **« Comment as-tu déployé ton projet, et pourquoi ces choix ? »** — Front statique sur Vercel, API en conteneur Docker (image FrankenPHP prod, worker mode) sur Render, PostgreSQL 16 sur Neon, tout à Francfort pour la latence API↔base. Gratuit, infrastructure décrite dans `render.yaml`, déploiement à chaque push.
2. **« Ton conteneur a été tué pour manque de mémoire. Comment l'as-tu diagnostiqué ? »** — Redémarrages en boucle sans erreur PHP, événement *Out of memory*. FrankenPHP lance un worker par CPU visible ; chaque worker garde Symfony en mémoire. J'ai mesuré l'image prod en local avec `--memory=512m` et `docker stats`, et fixé `num 2` : ~200 Mo.
3. **« Où tourne ton worker Messenger ? »** — Dans le même conteneur, lancé par l'entrypoint en arrière-plan dans une boucle qui le relance (limites de temps et de mémoire). Acceptable parce que le transport Doctrine redistribue les messages non acquittés et que les handlers sont idempotents. En vraie production : service séparé et supervisé.
4. **« Pourquoi pas l'URL avec pooling de Neon ? »** — PgBouncer en mode transaction prête une connexion par transaction : `LISTEN/NOTIFY` du transport Messenger, les verrous consultatifs de session et les requêtes préparées ne survivent pas. Et je n'en ai pas besoin : un conteneur, quelques connexions.
5. **« Qu'est-ce que `trusted_proxies` et pourquoi `REMOTE_ADDR` ? »** — Sans lui, Symfony voit l'IP du répartiteur de charge pour toutes les requêtes : les rate limiters bloqueraient tout le monde, et `isSecure()` serait faux. `REMOTE_ADDR` fait confiance au pair direct, ce qui n'est sûr que parce que la plateforme garantit que seul son proxy joint le conteneur.
6. **« Comment gères-tu le cookie de refresh avec un front et une API sur deux domaines ? »** — Je ne les laisse pas sur deux domaines du point de vue du navigateur : Vercel réécrit `/api/*` vers Render. Même origine, cookie first-party `SameSite=Lax`, pas de CORS, et le code du front est identique en dev (proxy Vite) et en prod.
7. **« Comment charges-tu les données de démo en prod sans fixtures dans l'image ? »** — Depuis mon conteneur de dev local, en surchargeant `DATABASE_URL` vers Neon pour la commande : `docker compose exec -e APP_ENV=dev -e DATABASE_URL=... php bin/console doctrine:fixtures:load -n`.
8. **« Quelles sont les limites de ce déploiement ? »** — Sommeil (contourné par UptimeRobot), 512 Mo, disque éphémère (clés JWT régénérées), une seule instance sans redondance, worker non supervisé, pas d'e-mails réels. Je sais ce que je changerais pour une vraie production.

## Résumé du module

- L'**image prod** (`frankenphp_prod`) embarque le code, sans dépendances de dev, avec OPcache préchargé, autoloader autoritaire et `.env` compilé ; le cache de couches accélère les builds.
- Le **worker mode** garde Symfony en mémoire ; tout est paramétré par variables (`FRANKENPHP_CONFIG`, `FRANKENPHP_WORKER_CONFIG`).
- FrankenPHP lance **un worker par CPU** : on **mesure** (`--memory=512m`, `docker stats`) et on fixe **`num 2`** (~200 Mo).
- Le **worker Messenger** tourne dans le conteneur grâce à l'entrypoint (`RUN_WORKER=1`), relancé en boucle ; l'idempotence des modules précédents rend cela sûr.
- **`render.yaml`** décrit le service : Docker, Francfort, healthcheck `/api/events`, `buildFilter`, variables en clair, générées ou demandées.
- **Neon** en URL **directe** : le pooler en mode transaction casse `LISTEN/NOTIFY`, les verrous de session et les requêtes préparées ; `LOCK_DSN=flock` pour un conteneur unique.
- **Trusted proxies** : `TRUSTED_PROXIES=REMOTE_ADDR` derrière la plateforme, pour que rate limiters et HTTPS voient juste ; à vérifier avec l'intermédiaire Vercel.
- **Vercel** sert le front et **réécrit `/api/*`** vers Render : même origine, cookie first-party ; une seconde règle sert `index.html` pour le routage SPA.
- **Fixtures** chargées depuis le conteneur local pointé sur Neon.
- **UptimeRobot** garde l'API éveillée et t'alerte ; **secrets** jamais dans Git ; **diagnostic** en remontant la chaîne Vercel → Render → logs.

## Mémo des commandes

| Commande | Rôle |
|---|---|
| `docker build -t fety-api-prod .` | Construire l'image prod (dans `api/`) |
| `docker run --rm --memory=512m --network api_default -p 8080:10000 -e ... fety-api-prod` | Lancer l'image prod en local avec la limite de Render |
| `docker stats --no-stream fety-prod-test` | Mesurer la mémoire du conteneur |
| `docker inspect fety-prod-test --format '{{.State.OOMKilled}}'` | Savoir si le conteneur a été tué faute de mémoire |
| `docker compose exec -e APP_ENV=dev -e DATABASE_URL='<URL Neon>' php bin/console doctrine:migrations:migrate -n` | Migrer la base Neon depuis le conteneur local |
| `docker compose exec -e APP_ENV=dev -e DATABASE_URL='<URL Neon>' php bin/console doctrine:fixtures:load -n` | Charger (et purger !) les données de démo sur Neon |
| `curl -s -o /dev/null -w "%{http_code}\n" https://<api>/api/events` | Vérifier que l'API répond |
| `php bin/console debug:container --env-vars` | Lister les variables d'environnement utilisées |

## Exercices

### Exercice 11.1 — Mesurer l'effet de `num` ⭐

**Objectif** : constater toi-même le piège mémoire.

**Consignes** :
1. Branche `git switch -c exo/11-1`. Construis l'image prod.
2. Lance-la trois fois avec `--memory=512m` : sans `FRANKENPHP_WORKER_CONFIG`, avec `num 1`, avec `num 2`. À chaque fois, appelle 20 fois `/api/events` puis relève `docker stats`.
3. Note le nombre de CPU vus par le conteneur (`docker run --rm fety-api-prod nproc`).

**Vérification** : un petit tableau « configuration → mémoire » et une phrase qui relie le nombre de CPU à la consommation sans `num`.

### Exercice 11.2 — Vérifier que le worker ne démarre qu'avec le serveur ⭐

**Objectif** : lire et comprendre la condition de l'entrypoint.

**Consignes** :
1. Lance `docker run --rm -e RUN_WORKER=1 ... fety-api-prod php bin/console about` (avec les variables nécessaires).
2. Lance ensuite le conteneur normalement avec `RUN_WORKER=1`.
3. Compare les sorties.

**Vérification** : tu sais expliquer quelle partie de la condition `if` empêche le worker de démarrer dans le premier cas, et pourquoi c'est souhaitable.

### Exercice 11.3 — Diagnostiquer une `FRONT_URL` fausse ⭐

**Objectif** : suivre la méthode de diagnostic.

**Consignes** :
1. Dans Render, mets temporairement `FRONT_URL=https://exemple.invalid` (le service redémarre).
2. Joue le parcours de paiement. Observe.
3. Retrouve, dans le code de l'API, l'endroit qui utilise cette variable. Remets la bonne valeur.

**Vérification** : tu cites le fichier (`api/src/Payment/Gateway/FakeGateway.php`) et la méthode concernés, et le parcours refonctionne.

### Exercice 11.4 — Que devient la session après un redéploiement ? ⭐⭐

**Objectif** : vérifier un raisonnement plutôt que le croire.

**Consignes** :
1. Connecte-toi sur le front de production, ouvre l'onglet Réseau.
2. Dans Render, déclenche **Manual Deploy → Restart service** (ou redéploie). Attends qu'il soit en ligne.
3. Navigue vers « Mes billets ». Observe les requêtes.
4. Explique ce que tu vois en t'appuyant sur la section 4.5 et sur le client API du Module 10.

**Vérification** : tu sais dire si l'utilisateur a dû se reconnecter, et pourquoi (en citant où vivent les clés JWT et où vivent les refresh tokens).

### Exercice 11.5 — Quelle adresse IP voit Symfony ? ⭐⭐

**Objectif** : vérifier la configuration des trusted proxies.

**Consignes** :
1. Dans ton `fety-tuto`, ajoute temporairement un contrôleur `GET /api/debug/ip` qui renvoie `$request->getClientIp()`, `$request->isSecure()` et l'en-tête `X-Forwarded-For` brut.
2. Déploie. Appelle-le via Render direct, puis via Vercel. Compare avec ton adresse IP publique (affichée par n'importe quel site « what is my IP »).
3. Refais l'appel direct avec un en-tête falsifié : `curl -H "X-Forwarded-For: 1.2.3.4" ...`.
4. **Supprime le contrôleur** et redéploie (il divulgue des informations).

**Vérification** : un paragraphe qui conclut : l'IP vue est-elle la tienne dans les deux cas ? L'en-tête falsifié est-il pris en compte ? Que faudrait-il changer si les rate limiters voient l'IP de Vercel ?

### Exercice 11.6 — Remettre la démo à zéro chaque nuit ⭐⭐

**Objectif** : automatiser une tâche d'exploitation.

**Consignes** :
1. Une démo publique se salit (faux comptes, commandes de test). Propose une façon de recharger les fixtures **chaque nuit**, sans fixtures dans l'image prod.
2. Compare au moins deux approches (par exemple : un job planifié de la CI qui lance la commande avec l'URL Neon en secret de CI ; une branche Neon de référence restaurée chaque nuit ; une commande Symfony de production dédiée).
3. Implémente la plus simple.

**Indice** : GitLab CI et GitHub Actions savent exécuter un pipeline selon un planning (*schedules* / `on: schedule`).

**Vérification** : le lendemain, les commandes de test de la veille ont disparu et les comptes de démo fonctionnent.

### Exercice 11.7 — Déployer sans attendre la CI ? ⭐⭐

**Objectif** : chaîner CI et déploiement.

**Consignes** :
1. Explique le risque actuel : `autoDeploy: true` déploie même si les tests échouent.
2. Modifie ton `render.yaml` (`autoDeploy: false`) et ajoute à ta CI (Module 9) un job final qui appelle le **deploy hook** Render, uniquement sur la branche principale et uniquement si les jobs précédents ont réussi.
3. Où ranges-tu l'URL du deploy hook ?

**Vérification** : un push avec un test cassé ne déploie pas ; un push vert déploie.

### Exercice 11.8 — Mini-projet : migrer vers un VPS ⭐⭐⭐

**Objectif** : prouver que tu as compris les principes, pas seulement les boutons.

**Consignes** :
1. Écris un fichier `compose.prod.yaml` (dans ton `fety-tuto/api`) qui lance sur un serveur Linux : l'image prod (avec un vrai nom de domaine dans `SERVER_NAME` pour que Caddy obtienne le certificat), un service **worker séparé** (même image, commande `messenger:consume`), PostgreSQL 16 avec volume persistant.
2. Décide, pour chaque variable de `render.yaml`, si elle change sur un VPS et pourquoi : `TRUSTED_PROXIES`, `LOCK_DSN`, `RUN_WORKER`, `FRANKENPHP_WORKER_CONFIG`, `SERVER_NAME`, `PORT`, `JWT_PASSPHRASE` et les clés.
3. Le front reste sur Vercel : que modifies-tu dans `front/vercel.json` ?
4. Liste les tâches d'exploitation qui deviennent **les tiennes** (au moins cinq).
5. Bonus : teste ton `compose.prod.yaml` en local (avec `SERVER_NAME=localhost`).

**Vérification** : le fichier démarre en local, le paiement de démo fonctionne avec le worker séparé, et ton tableau de variables est justifié ligne par ligne.

## Corrigés

### Corrigé 11.1

Exemple de résultats sur un PC à 16 threads (tes chiffres varieront) :

| Configuration | Workers | Mémoire après 20 requêtes |
|---|---|---|
| sans `num` | 16 (un par CPU vu) | 400 à 500 Mo, voire arrêt avec code 137 |
| `num 1` | 1 | ~150 Mo |
| `num 2` | 2 | ~200 Mo |

`nproc` dans le conteneur affiche le nombre de CPU que voit le processus. `--memory` limite la **mémoire** mais pas le nombre de CPU visibles : FrankenPHP se base sur ce dernier. Chaque worker ayant chargé Symfony coûte plusieurs dizaines de mégaoctets ; multiplié par 16, on sort de l'enveloppe de 512 Mo. Sur la machine d'un hébergeur, qui peut avoir des dizaines de cœurs, c'est pire. Conclusion : **ne jamais laisser une valeur par défaut dépendre du matériel quand le budget mémoire est fixe**.

Note : la mémoire augmente surtout **après** les premières requêtes, quand chaque worker a réellement chargé les classes et rempli ses caches ; c'est pour cela qu'on appelle `/api/events` 20 fois avant de mesurer.

### Corrigé 11.2

Avec `php bin/console about`, `$1` vaut `php`. La condition externe (`[ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || ...`) est vraie : les clés JWT sont générées, la base est attendue, les migrations éventuellement appliquées. Mais la condition du worker exige `[ "$1" = 'frankenphp' ]` : elle est fausse, donc **pas** de `Messenger worker started in background.`

Avec le démarrage normal, la commande par défaut de l'image (`CMD ["frankenphp", "run", ...]`) donne `$1 = frankenphp` : le worker démarre.

Pourquoi c'est souhaitable : une commande ponctuelle (`about`, `cache:clear`, une migration) ne doit pas lancer un consommateur en arrière-plan qui traiterait des messages pendant quelques secondes puis serait tué brutalement à la fin de la commande, ni créer un **second** worker à côté de celui du serveur.

### Corrigé 11.3

Symptôme : après « Payer » sur la page de commande, le navigateur part vers `https://exemple.invalid/fake-checkout/fake_cs_...?order=...` et affiche une erreur de nom de domaine.

Code : `api/src/Payment/Gateway/FakeGateway.php`, méthode `startCheckout()`, qui construit l'URL avec `rtrim($this->frontUrl, '/')` ; `$frontUrl` est injectée par `#[Autowire('%env(FRONT_URL)%')]`. `api/src/State/Order/StartCheckoutProcessor.php` utilise aussi `FRONT_URL` (URL de retour après paiement).

Méthode : le symptôme apparaît dans la **barre d'adresse**, pas dans les logs (l'API a répondu 200, elle a juste fourni une mauvaise URL). C'est un exemple de panne de **configuration** : le code est correct, l'environnement ne l'est pas. Remets `FRONT_URL` à ton URL Vercel ; Render redémarre le service.

### Corrigé 11.4

Ce que tu observes, typiquement : la première requête protégée (`/api/me/tickets`) reçoit **401** (le JWT d'accès a été signé avec l'ancienne clé privée, disparue avec l'ancien conteneur ; la nouvelle clé publique ne le reconnaît pas). Puis le client du Module 10 appelle `POST /api/auth/refresh`, qui répond **200** : le refresh token est une chaîne aléatoire stockée **en base Neon** (entité `RefreshToken`, Module 3), indépendante des clés JWT, et la base a survécu au redéploiement. Un nouveau JWT, signé avec la **nouvelle** clé, est renvoyé ; la requête est rejouée et réussit.

Conclusion : l'utilisateur **n'a pas** à se reconnecter, tant que son refresh token est valide. La phrase de `DEPLOY.md` (« les utilisateurs connectés doivent se reconnecter ») est donc prudente : elle décrit le pire cas (par exemple, un client qui n'implémenterait pas le refresh). C'est exactement l'intérêt de vérifier par l'expérience plutôt que de croire une documentation, même la tienne.

Si tu observes au contraire une déconnexion, vérifie : le cookie de refresh existe-t-il encore (onglet Application) ? Le rate limiter du refresh a-t-il répondu 429 ? Un second refresh concurrent a-t-il déclenché la détection de réutilisation ?

### Corrigé 11.5

Contrôleur de test (à supprimer ensuite) :

```php
#[Route('/api/debug/ip', methods: ['GET'])]
public function __invoke(Request $request): JsonResponse
{
    return new JsonResponse([
        'clientIp' => $request->getClientIp(),
        'secure' => $request->isSecure(),
        'xff' => $request->headers->get('x-forwarded-for'),
    ]);
}
```

Attendus :

- **Appel direct Render** : `xff` contient ton IP (ajoutée par le répartiteur Render) ; `clientIp` = ton IP ; `secure` = `true` (grâce à `x-forwarded-proto`). La configuration fonctionne.
- **En-tête falsifié** (`X-Forwarded-For: 1.2.3.4`) : le répartiteur **ajoute** ton IP réelle à droite : `1.2.3.4, <ton IP>`. Symfony part de la droite, ne fait confiance qu'à `REMOTE_ADDR` (le répartiteur), et retient `<ton IP>`. La falsification est **ignorée**. C'est la preuve que la configuration est sûre.
- **Via Vercel** : deux cas possibles selon ce que transmet Vercel. Si `xff` vaut `<ton IP>, <IP de Vercel>`, `clientIp` sera l'IP de **Vercel** : les clients passant par le même nœud Vercel partagent un compteur de rate limiting. Si `clientIp` est bien la tienne, Vercel a transmis l'en-tête de façon que la dernière entrée non fiable soit la tienne.

Si les rate limiters voient l'IP de Vercel, les solutions sont : ajouter les plages d'adresses de Vercel à `TRUSTED_PROXIES` (Symfony accepte une liste de plages CIDR séparées par des virgules), au prix de les maintenir à jour ; ou, côté limiteurs, utiliser une clé plus fine (l'e-mail pour le login throttling — ce que fait déjà la limitation de connexion de Symfony, qui combine e-mail et IP). Pour une démo, on accepte et on **documente**.

### Corrigé 11.6

Trois approches :

1. **Pipeline planifié de la CI** (le plus simple) : un job qui ne s'exécute que sur planning, dans l'image de **dev** (qui contient les fixtures), avec `DATABASE_URL` fourni par une **variable secrète** de la CI (masquée et protégée). Exemple GitHub Actions :

   ```yaml
   on:
     schedule:
       - cron: '0 3 * * *'   # 3 h UTC chaque nuit
   jobs:
     reset-demo:
       runs-on: ubuntu-latest
       steps:
         - uses: actions/checkout@v4
         - uses: shivammathur/setup-php@v2
           with: { php-version: '8.4', extensions: 'intl, pdo_pgsql' }
         - run: composer install --no-progress
           working-directory: api
         - run: php bin/console doctrine:fixtures:load -n
           working-directory: api
           env:
             APP_ENV: dev
             DATABASE_URL: ${{ secrets.NEON_DATABASE_URL }}
   ```

   Avantage : aucun code en production, réutilise la CI. Inconvénient : le secret de la base de prod est aussi dans la CI.
2. **Branche Neon de référence** : charger les fixtures une fois dans une branche `demo-seed`, puis chaque nuit « réinitialiser » la branche principale depuis elle (API Neon). Avantage : très rapide, aucune dépendance PHP. Inconvénient : spécifique à Neon.
3. **Commande Symfony de prod** `app:demo:reset` sans Foundry, déclenchée par le Scheduler. Inconvénient : il faut réécrire les données de démo sans les outils de dev, et une commande qui **purge la base** dans l'image de prod est dangereuse.

L'approche 1 est la bonne pour ce projet. Après le reset, le cache des statistiques est vide (il est en base) : aucun nettoyage supplémentaire.

### Corrigé 11.7

Risque : Render construit et déploie dès le push, en parallèle de la CI. Un test cassé, une faille signalée par `composer audit` (Module 9), un PHPStan rouge… et la version part quand même en ligne.

Solution :

1. `render.yaml` : `autoDeploy: false` (garde `buildFilter`, inutile mais inoffensif).
2. Dans Render, **Settings → Deploy Hook** : copie l'URL secrète.
3. Range-la en **variable secrète** de la CI (`RENDER_DEPLOY_HOOK`), masquée, protégée (accessible seulement aux branches protégées). Jamais dans le dépôt : quiconque connaît l'URL peut déclencher un déploiement.
4. Job final, GitLab CI :

   ```yaml
   deploy:
     stage: deploy
     image: curlimages/curl:8.10.1
     rules:
       - if: $CI_COMMIT_BRANCH == $CI_DEFAULT_BRANCH
     script:
       - curl -fsS -X POST "$RENDER_DEPLOY_HOOK"
   ```

   Avec un stage `deploy` déclaré **après** les stages de tests, GitLab n'exécute ce job que si tous les précédents ont réussi. Sur GitHub Actions : `needs: [tests, phpstan, ...]` et `if: github.ref == 'refs/heads/main'`.

Pense à adapter le nom de la branche et la liste des stages à ton `.gitlab-ci.yml` du Module 9.

### Corrigé 11.8

Squelette de `compose.prod.yaml` :

```yaml
services:
  php:
    image: fety-api-prod
    build: { context: ., target: frankenphp_prod }
    restart: unless-stopped
    environment:
      SERVER_NAME: ${SERVER_NAME:-api.example.mg}
      APP_SECRET: ${APP_SECRET}
      DATABASE_URL: postgresql://app:${POSTGRES_PASSWORD}@database:5432/fety?serverVersion=16&charset=utf8
      FRANKENPHP_WORKER_CONFIG: num 2
      RUN_WORKER: '0'
      LOCK_DSN: postgresql+advisory://app:${POSTGRES_PASSWORD}@database:5432/fety
      JWT_PASSPHRASE: ${JWT_PASSPHRASE}
      PAYMENT_PROVIDER: fake
      FAKE_PAYMENT_SECRET: ${FAKE_PAYMENT_SECRET}
      FRONT_URL: https://fety.vercel.app
      MAILER_DSN: null://null
      TRUSTED_PROXIES: ''
    volumes:
      - jwt_keys:/app/config/jwt
      - caddy_data:/data
      - caddy_config:/config
    ports: ['80:80', '443:443', '443:443/udp']
    depends_on:
      database: { condition: service_healthy }

  worker:
    image: fety-api-prod
    restart: unless-stopped
    command: ['php', 'bin/console', 'messenger:consume', 'async', 'scheduler_default', '--time-limit=3600', '--memory-limit=128M']
    environment:
      # mêmes variables que php, sauf SERVER_NAME ; RUN_MIGRATIONS=0
      RUN_MIGRATIONS: '0'
    volumes:
      - jwt_keys:/app/config/jwt
    healthcheck: { disable: true }
    depends_on: [php]

  database:
    image: postgres:16-alpine
    restart: unless-stopped
    environment: { POSTGRES_DB: fety, POSTGRES_USER: app, POSTGRES_PASSWORD: '${POSTGRES_PASSWORD}' }
    volumes: [database_data:/var/lib/postgresql/data]
    healthcheck:
      test: ['CMD', 'pg_isready', '-d', 'fety', '-U', 'app']

volumes: { jwt_keys: {}, caddy_data: {}, caddy_config: {}, database_data: {} }
```

(Dans un vrai fichier, factorise les variables communes avec une ancre YAML `x-env: &env` ou un `env_file`, et ne publie **pas** le port de PostgreSQL.)

Variables, ligne par ligne :

| Variable | Render | VPS | Pourquoi |
|---|---|---|---|
| `SERVER_NAME` | `:10000` | `api.ton-domaine.mg` | Caddy termine lui-même le TLS et obtient le certificat Let's Encrypt |
| `PORT` | `10000` | inutile | Pas de plateforme qui impose un port ; 80/443 publiés |
| `TRUSTED_PROXIES` | `REMOTE_ADDR` | **vide** | Aucun proxy devant : `REMOTE_ADDR` permettrait à tout client de falsifier son IP |
| `LOCK_DSN` | `flock` | `postgresql+advisory://...` | Deux conteneurs (php + worker) : le verrou doit être partagé ; connexion directe, pas de pooler |
| `RUN_WORKER` | `1` | `0` | Le worker est un service séparé, relancé par `restart: unless-stopped` |
| `FRANKENPHP_WORKER_CONFIG` | `num 2` | selon la RAM du VPS | Mesurer, comme en 11.1 |
| Clés JWT | régénérées | **volume `jwt_keys`** partagé | Stables entre redémarrages ; le worker doit pouvoir les lire s'il génère des URL ou jetons |

Front : dans `front/vercel.json`, la destination devient `https://api.ton-domaine.mg/api/:path*`. Rien d'autre ne change — c'est tout l'intérêt de la réécriture.

Tâches d'exploitation qui deviennent les tiennes : mises à jour de sécurité du système (`unattended-upgrades`), pare-feu (seuls 22, 80, 443 ouverts ; SSH par clé uniquement), **sauvegardes** de PostgreSQL (`pg_dump` planifié, copiées **hors** du serveur, et restauration testée), surveillance (UptimeRobot reste utile, plus l'espace disque), rotation des logs Docker, renouvellement des certificats (automatique avec Caddy, mais à surveiller), mise à jour de l'image (`docker compose pull`/`build` puis `up -d`), et le plan de reprise si la machine meurt.

Test local : `SERVER_NAME=localhost docker compose -f compose.prod.yaml up -d --build`, puis `https://localhost/api/events` (certificat local de Caddy à accepter). Joue le paiement de démo en pointant le proxy Vite dessus (`API_URL=https://localhost npm run dev`, en acceptant le certificat) : la commande doit passer à « Payée » grâce au service `worker` séparé.
