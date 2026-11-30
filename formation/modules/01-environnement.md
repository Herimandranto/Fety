# Module 1 — Environnement pro

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - créer ton dépôt de travail `D:\Projects\fety-tuto` avec une structure de monorepo ;
> - écrire un `Dockerfile` **multi-étapes** FrankenPHP (base, dev, prod) et expliquer chaque ligne ;
> - configurer Caddy, PHP et le **mode worker** de FrankenPHP ;
> - écrire un **entrypoint** qui prépare le conteneur (dépendances, clés JWT, attente de la base, migrations, droits) ;
> - décrire la pile locale dans `compose.yaml` : API, worker, PostgreSQL 16, Mailpit, et comprendre pourquoi `vendor/` et `var/` vivent dans des **volumes nommés** ;
> - créer un projet Symfony 8.1 **dans le conteneur**, sans PHP installé sur Windows, puis installer API Platform 5 et les autres briques avec **Flex** ;
> - mettre en place les outils qualité : PHPStan niveau 8, PHP-CS-Fixer, PHPUnit ;
> - lire un `Makefile` et le traduire en commandes Docker Compose sous Windows ;
> - reconstruire exactement l'étape 1 du dépôt de référence et la comparer.
>
> **Prérequis** : Module 0 (+ Tome 1 Modules 1, 2 et 4). **Durée estimée** : 6 à 8 heures. **Commit de référence** : `e10a826`.

## 1. Pourquoi cette étape ?

Dans le Tome 1, tu as démarré Sakafo un peu comme tout le monde : installer PHP, lancer `symfony new`, ajouter une base, et avancer. Ça marche… jusqu'au jour où :

- un collègue a PHP 8.2 et toi 8.4, et le code qui marche chez toi plante chez lui ;
- la CI utilise une extension PHP que ta machine n'a pas (ou l'inverse) ;
- le serveur de production n'est pas configuré comme ton poste, et un bug n'apparaît qu'en production ;
- l'application met **cinq secondes** à répondre sous Windows, et tu crois que c'est ton code qui est lent.

L'étape 1 d'un projet professionnel n'écrit **aucune** ligne de métier. Elle construit l'**environnement** : un ensemble d'images, de conteneurs, de fichiers de configuration et d'outils qui garantit trois choses.

1. **Reproductibilité.** N'importe qui clone le dépôt, lance une commande, et obtient exactement la même pile que toi : même PHP, mêmes extensions, même PostgreSQL. La CI et la production utilisent la même image de base.
2. **Rapidité.** La boucle « je modifie, je recharge » doit prendre moins d'une seconde, même sous Windows.
3. **Qualité dès la première ligne.** L'analyse statique et le formatage sont installés **avant** le premier fichier métier. Ajouter PHPStan niveau 8 sur un projet de 20 000 lignes, c'est des jours de correction ; l'ajouter sur un projet vide, c'est gratuit.

> [!ANALOGIE]
> Avant de cuisiner pour un mariage de 300 personnes, un chef ne commence pas par éplucher les oignons. Il installe sa cuisine : plans de travail propres, couteaux aiguisés, frigos à la bonne température, chaque ustensile à sa place. Le jour du service, il ne cherche rien. L'étape 1, c'est installer la cuisine.

### 1.1 Ce qu'on va obtenir

À la fin du module, ton dossier `D:\Projects\fety-tuto\api` contiendra l'équivalent du commit `e10a826` du dépôt de référence. Regarde ce que ce commit contient :

```bash
cd D:\Projects\fety
git show e10a826 --stat
```

Résultat attendu (extrait) :

```text
 api/.dockerignore                                 |    18 +
 api/.editorconfig                                 |    17 +
 api/.env                                          |    64 +
 api/.env.dev                                      |     4 +
 api/.env.test                                     |     3 +
 api/.gitattributes                                |     4 +
 api/.gitignore                                    |    24 +
 api/.php-cs-fixer.dist.php                        |    23 +
 api/AGENTS.md                                     |   106 +
 api/Dockerfile                                    |    63 +
 api/Makefile                                      |    63 +
 api/README.md                                     |    46 +
 ...
 api/compose.yaml                                  |    83 +
 api/composer.json                                 |   117 +
 api/composer.lock                                 | 13880 ++++++++++++++++++++
 api/config/bundles.php                            |    18 +
 api/config/packages/api_platform.yaml             |    25 +
 ...
 api/frankenphp/Caddyfile                          |    30 +
 api/frankenphp/conf.d/10-app.ini                  |    17 +
 api/frankenphp/conf.d/20-app.dev.ini              |     2 +
 api/frankenphp/conf.d/20-app.prod.ini             |     3 +
 api/frankenphp/docker-entrypoint.sh               |    43 +
 api/frankenphp/worker.Caddyfile                   |     4 +
 ...
 api/phpstan.dist.neon                             |    15 +
 api/phpunit.dist.xml                              |    45 +
 ...
 68 files changed, 17655 insertions(+)
```

Sur ces 68 fichiers, tu vas en **écrire à la main une quinzaine** (tout ce qui concerne Docker, FrankenPHP, la qualité, le Makefile, le README). Les autres seront **générés** par Symfony Flex quand tu installeras les paquets, puis légèrement retouchés. C'est exactement ainsi qu'un développeur professionnel démarre un projet Symfony.

### 1.2 Les risques si on fait naïvement

| Approche naïve | Conséquence |
|---|---|
| Installer PHP sur Windows et lancer `symfony serve` | Versions différentes entre développeurs, CI et production |
| Monter tout le projet (avec `vendor/`) depuis Windows dans le conteneur | ~5 s par requête : le partage de fichiers Windows → Linux est lent sur des milliers de petits fichiers |
| Une seule image pour dev et prod | Xdebug et les dépendances de dev en production : plus lourd, plus lent, surface d'attaque plus grande |
| Lancer l'API avant que PostgreSQL soit prêt | Erreurs « connection refused » au démarrage, aléatoires |
| Ajouter les outils qualité « plus tard » | Des centaines d'erreurs à corriger d'un coup ; personne ne le fait jamais |
| Scripts shell avec fins de ligne Windows | `exec format error` ou `/bin/sh^M: bad interpreter` dans le conteneur |

Chacun de ces pièges a une réponse précise dans les fichiers que tu vas écrire.

## 2. Créer ton dépôt `fety-tuto`

### 2.1 Le dossier et Git

Ouvre un terminal (PowerShell ou Git Bash) :

```bash
cd D:\Projects
mkdir fety-tuto
cd fety-tuto
git init -b main
mkdir api
```

Résultat attendu :

```text
Initialized empty Git repository in D:/Projects/fety-tuto/.git/
```

`-b main` nomme la branche principale `main` dès le départ. Le dossier `api/` accueillera l'API ; le front viendra dans `front/` au Module 10. C'est la même structure de **monorepo** que le dépôt de référence (Module 0, section 3.1).

> [!NOTE]
> Dans le dépôt de référence, le commit `e10a826` ne contient **que** le dossier `api/`. Tu peux le vérifier avec `git ls-tree e10a826 --name-only` dans `D:\Projects\fety` : la seule entrée est `api`. Les fichiers de la racine (`.gitlab-ci.yml`, `render.yaml`, `DEPLOY.md`…) arrivent dans des étapes ultérieures.

### 2.2 Les fins de ligne : `.gitattributes` et `.editorconfig`

Avant d'écrire le moindre script, réglons le piège des fins de ligne. Sous Windows, un fichier texte se termine par `CRLF` (`\r\n`) ; sous Linux, par `LF` (`\n`). Le conteneur est un Linux. Si ton script `docker-entrypoint.sh` contient des `\r`, Linux essaie d'exécuter l'interpréteur `/bin/sh\r`, qui n'existe pas.

Crée `api/.gitattributes` :

```text
* text=auto eol=lf
*.sh text eol=lf
*.pdf binary
*.png binary
```

- `* text=auto eol=lf` : Git détecte les fichiers texte et les écrit toujours en `LF` dans ton dossier de travail, même sous Windows.
- `*.sh text eol=lf` : on le redit explicitement pour les scripts shell, les plus sensibles.
- `binary` : Git ne doit jamais toucher aux fins de ligne d'un PDF ou d'une image (il les corromprait).

Crée ensuite `api/.editorconfig`, qui dit à ton éditeur comment écrire les fichiers :

```ini
# editorconfig.org

root = true

[*]
charset = utf-8
end_of_line = lf
indent_size = 4
indent_style = space
insert_final_newline = true
trim_trailing_whitespace = true

[{compose.yaml,compose.*.yaml}]
indent_size = 2

[*.md]
trim_trailing_whitespace = false
```

VS Code a besoin de l'extension « EditorConfig for VS Code » pour lire ce fichier ; PhpStorm le lit nativement. Le **Markdown** garde les espaces de fin de ligne parce que deux espaces en fin de ligne y signifient un retour à la ligne.

> [!ATTENTION]
> `.gitattributes` agit au moment où Git écrit les fichiers dans ton dossier (checkout) et quand il les enregistre (commit). Si tu crées un fichier en `CRLF` **avant** d'avoir écrit `.gitattributes`, il restera en `CRLF` sur ton disque jusqu'au prochain checkout. D'où l'ordre : `.gitattributes` **en premier**.

## 3. Le Dockerfile multi-étapes

Rappel — Tome 1, Module 2 : un `Dockerfile` est la recette d'une image. Chaque instruction (`FROM`, `RUN`, `COPY`…) crée une **couche** ; Docker met les couches en cache et ne reconstruit que ce qui a changé.

Un Dockerfile **multi-étapes** (multi-stage) contient plusieurs `FROM ... AS nom`. Chaque étape est une image ; une étape peut partir d'une autre. On choisit ensuite l'étape à construire avec `target` (dans `compose.yaml`) ou `--target` (en ligne de commande). Sans `target`, Docker construit **la dernière** étape.

Fety a trois étapes :

```text
               dunglas/frankenphp:1-php8.4
                          │
                ┌─────────▼──────────┐
                │  frankenphp_base   │  outils, extensions PHP, ini commun,
                │                    │  entrypoint, Caddyfile, healthcheck
                └───┬────────────┬───┘
                    │            │
        ┌───────────▼──┐    ┌────▼──────────────┐
        │frankenphp_dev│    │ frankenphp_prod   │  (dernière étape = défaut)
        │ Xdebug,      │    │ code copié,       │
        │ php.ini dev, │    │ composer --no-dev,│
        │ code monté   │    │ mode worker,      │
        └──────────────┘    │ preload OPcache   │
                            └───────────────────┘
```

Crée `api/Dockerfile` en trois temps.

### 3.1 L'étape de base

```dockerfile
# syntax=docker/dockerfile:1

# ---------------------------------------------------------------------------
# Base image: FrankenPHP (Caddy + PHP 8.4 embedded)
# ---------------------------------------------------------------------------
FROM dunglas/frankenphp:1-php8.4 AS frankenphp_base

WORKDIR /app

RUN apt-get update \
    && apt-get install -y --no-install-recommends acl file git unzip \
    && rm -rf /var/lib/apt/lists/*

RUN set -eux; \
    install-php-extensions @composer apcu intl opcache zip pdo_pgsql gd

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV PHP_INI_SCAN_DIR=":$PHP_INI_DIR/app.conf.d"

COPY --link frankenphp/conf.d/10-app.ini $PHP_INI_DIR/app.conf.d/
COPY --link --chmod=755 frankenphp/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
COPY --link frankenphp/Caddyfile /etc/frankenphp/Caddyfile

ENTRYPOINT ["docker-entrypoint"]
HEALTHCHECK --start-period=60s CMD curl -f http://localhost:2019/metrics || exit 1
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
```

Ligne par ligne :

- `# syntax=docker/dockerfile:1` : demande la syntaxe récente de BuildKit (le moteur de construction de Docker). Elle est nécessaire pour `COPY --link` et `COPY --chmod`.
- `FROM dunglas/frankenphp:1-php8.4 AS frankenphp_base` : l'image officielle de FrankenPHP, version majeure 1, avec PHP 8.4. Le tag `1-php8.4` suit les correctifs de la v1 sans sauter à une v2 incompatible. `AS frankenphp_base` nomme l'étape.
- `WORKDIR /app` : le dossier de travail. Tout le code vivra dans `/app`.
- `apt-get install ... acl file git unzip` : des outils système. `git` et `unzip` servent à Composer pour télécharger les paquets ; `acl` fournit `setfacl` (droits sur `var/`, voir l'entrypoint) ; `file` sert à certaines bibliothèques pour détecter un type de fichier. `--no-install-recommends` évite les paquets « suggérés » ; `rm -rf /var/lib/apt/lists/*` supprime l'index téléchargé : l'image est plus légère.
- `install-php-extensions` : un script fourni par l'image qui compile et active des extensions PHP. Chacune a une raison :

| Extension | Pourquoi |
|---|---|
| `@composer` | Installe Composer lui-même |
| `apcu` | Cache en mémoire (utilisé par Symfony pour certains caches internes) |
| `intl` | Internationalisation : dates, monnaies, fuseaux (Module 8) |
| `opcache` | Garde le code PHP compilé en mémoire : indispensable aux performances |
| `zip` | Composer décompresse les paquets plus vite |
| `pdo_pgsql` | Pilote PostgreSQL pour Doctrine |
| `gd` | Manipulation d'images : QR codes et PDF des billets (Module 7) |

- `set -eux` : `-e` arrête au premier échec, `-u` refuse une variable non définie, `-x` affiche chaque commande. Réflexe à prendre dans tous tes `RUN` multi-lignes.
- `ENV COMPOSER_ALLOW_SUPERUSER=1` : dans le conteneur on est `root` ; sans cette variable, Composer affiche un avertissement à chaque commande.
- `ENV PHP_INI_SCAN_DIR=":$PHP_INI_DIR/app.conf.d"` : PHP lit ses fichiers `.ini` supplémentaires dans les dossiers listés ici. Le `:` en tête signifie « garde aussi le dossier par défaut » ; on ajoute `app.conf.d`, où l'on dépose **nos** réglages. Ainsi on ne modifie jamais les fichiers de l'image.
- `COPY --link` : copie un fichier dans une couche indépendante. Si la couche précédente change, Docker n'a pas besoin de recopier celle-ci : reconstructions plus rapides.
- `COPY --chmod=755 ... /usr/local/bin/docker-entrypoint` : copie le script **en le rendant exécutable**. Sous Windows, les fichiers n'ont pas de bit « exécutable » : sans `--chmod`, tu aurais `permission denied` au démarrage du conteneur.
- `ENTRYPOINT ["docker-entrypoint"]` : le programme lancé à chaque démarrage, qui reçoit la commande (`CMD`) en arguments. On l'écrit à la section 4.4.
- `HEALTHCHECK` : Docker interroge régulièrement `http://localhost:2019/metrics` (l'interface d'administration de Caddy). Si la réponse échoue, le conteneur est marqué `unhealthy`. `--start-period=60s` laisse une minute au démarrage (installation des dépendances, migrations) avant de compter les échecs. C'est ce healthcheck que `docker compose up --wait` attend.
- `CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]` : la commande par défaut, le serveur web.

> [!NOTE]
> La forme `["a", "b"]` (dite **exec form**) lance directement le programme, sans shell intermédiaire. Le programme reçoit alors les signaux d'arrêt (`SIGTERM`) de Docker et peut s'arrêter proprement. Avec la forme `CMD frankenphp run` (shell form), c'est `/bin/sh` qui reçoit le signal, et Docker finit par tuer le conteneur brutalement au bout de 10 secondes.

### 3.2 L'étape de développement

Ajoute à la suite :

```dockerfile
# ---------------------------------------------------------------------------
# Dev image: code is bind-mounted, Xdebug available on demand
# ---------------------------------------------------------------------------
FROM frankenphp_base AS frankenphp_dev

ENV APP_ENV=dev
RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"
RUN set -eux; install-php-extensions xdebug
COPY --link frankenphp/conf.d/20-app.dev.ini $PHP_INI_DIR/app.conf.d/
```

- `FROM frankenphp_base` : on part de l'étape précédente, rien n'est refait.
- `APP_ENV=dev` : Symfony démarre en environnement de développement (barre de debug, messages d'erreur détaillés, cache recompilé à chaque modification).
- `php.ini-development` : l'image fournit deux modèles de `php.ini`. Celui de développement affiche toutes les erreurs.
- `xdebug` : le **débogueur** pas à pas de PHP (points d'arrêt dans l'éditeur) et l'outil de couverture de code. Il est installé mais **désactivé** par défaut (on verra comment l'allumer), car il ralentit beaucoup PHP.
- **Aucun `COPY` du code** : en dev, le code est **monté** depuis ton disque (bind mount, section 5). Tu modifies un fichier dans ton éditeur, le conteneur le voit immédiatement.

### 3.3 L'étape de production

Ajoute la dernière étape :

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

C'est l'étape la plus riche. Prenons-la morceau par morceau.

**Le mode worker.** `ENV FRANKENPHP_CONFIG="import worker.Caddyfile"` injecte une ligne dans le bloc `frankenphp { ... }` du Caddyfile (section 4.1). Cette ligne importe `worker.Caddyfile`, qui déclare `public/index.php` comme **worker** : FrankenPHP démarre Symfony une fois et réutilise le même processus pour des milliers de requêtes. En dev, on ne l'active pas : on veut que chaque modification de code soit prise en compte immédiatement.

**L'ordre des `COPY` et le cache des couches.** Docker reconstruit une couche si ses fichiers d'entrée ont changé, **et toutes les couches suivantes**. On copie donc d'abord **seulement** `composer.json`, `composer.lock`, `symfony.lock`, puis on lance `composer install`. Tant que tu ne changes pas tes dépendances, cette couche (la plus longue, plusieurs minutes) reste en cache. Quand tu modifies `src/`, seul le `COPY --link . ./` et la suite sont refaits : quelques secondes.

```text
Couches de l'image prod          Reconstruite si…
─────────────────────────────    ────────────────────────────────
COPY composer.* symfony.*        composer.json / .lock changent
RUN composer install --no-dev    (idem)            ← la plus longue
COPY . ./                        n'importe quel fichier change
RUN dump-autoload, dump-env...   (idem)            ← quelques secondes
```

**Les options de `composer install`** :

| Option | Effet |
|---|---|
| `--no-dev` | N'installe pas `require-dev` (PHPUnit, PHPStan, Maker…) : image plus petite, moins de surface d'attaque |
| `--no-autoloader` | Ne génère pas encore l'autoload : le code n'est pas là, ce serait inutile |
| `--no-scripts` | Ne lance pas les scripts (`cache:clear`…), impossibles sans le code |
| `--prefer-dist` | Télécharge des archives (rapide) plutôt que de cloner des dépôts Git |
| `--no-cache` | Ne garde pas le cache de Composer dans l'image |

**`RUN rm -Rf frankenphp/`** : ce dossier a déjà été copié aux bons endroits ; inutile de le garder dans `/app`.

**La finalisation** :

- `composer dump-autoload --classmap-authoritative` : génère une **carte complète** classe → fichier. PHP ne cherche plus jamais un fichier sur le disque : il consulte la carte. « Authoritative » signifie « si la classe n'est pas dans la carte, elle n'existe pas » : plus rapide, mais impossible d'ajouter une classe sans régénérer (ce qui est le cas en production).
- `composer dump-env prod` : lit les fichiers `.env*` et les compile dans `.env.local.php`, un tableau PHP chargé instantanément. Symfony ne parse plus de fichiers `.env` à chaque démarrage.
- `composer run-script --no-dev post-install-cmd` : lance enfin les scripts différés (vidage et préchauffage du cache Symfony, installation des assets publics).
- `chmod +x bin/console` : même problème qu'avec l'entrypoint, la console doit être exécutable.
- `sync` : force l'écriture des fichiers sur le disque avant de figer la couche.

> [!ATTENTION]
> Puisque l'étape prod copie **tout** le dossier (`COPY . ./`), il faut dire à Docker ce qu'il ne doit **pas** envoyer : `vendor/` de ta machine, `var/`, les clés JWT, les tests… C'est le rôle de `.dockerignore` (section 8.2). Sans lui, tu risques d'embarquer des secrets dans l'image, ou de remplacer le `vendor/` de production par celui de ta machine.

> [!DANS-LE-CODE]
> L'étape `frankenphp_prod` est la **dernière** du fichier. C'est voulu : Render (Module 11) construit le Dockerfile sans préciser de cible, donc il obtient l'image de production. `render.yaml` le rappelle dans un commentaire : `dockerfilePath: ./Dockerfile # last stage = frankenphp_prod (worker mode)`.


## 4. Configurer FrankenPHP : `api/frankenphp/`

Le Dockerfile copie cinq fichiers depuis `api/frankenphp/`. Crée le dossier et ses sous-dossiers :

```bash
cd D:\Projects\fety-tuto\api
mkdir frankenphp
mkdir frankenphp\conf.d
```

(Sous Git Bash : `mkdir -p frankenphp/conf.d`.)

### 4.1 Le Caddyfile

**Caddy** est le serveur web au cœur de FrankenPHP. Sa configuration s'écrit dans un **Caddyfile**. Crée `api/frankenphp/Caddyfile` :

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

> [!ATTENTION]
> Le Caddyfile s'indente avec des **tabulations**, comme dans le fichier de référence. Caddy accepte les espaces, mais son outil de formatage (`caddy fmt`) remet des tabulations ; garde-les pour que ton fichier soit identique à la référence.

Comprendre la syntaxe :

- `{$NOM}` : remplacé par la variable d'environnement `NOM` au démarrage. Si elle n'existe pas, par une chaîne vide. `{$SERVER_NAME:localhost}` : valeur par défaut `localhost`.
- Le premier bloc `{ ... }` sans nom contient les **options globales**. Dedans, le bloc `frankenphp { ... }` configure PHP. On y injecte `{$FRANKENPHP_CONFIG}` : vide en dev, `import worker.Caddyfile` en prod (on l'a vu dans le Dockerfile). **Un seul Caddyfile, deux comportements**, pilotés par l'environnement.
- `{$SERVER_NAME:localhost} { ... }` : le **site**. Son adresse vient de `SERVER_NAME`. Dans `compose.yaml`, on mettra `SERVER_NAME: ":80"` : « écoute en HTTP simple sur le port 80, pour n'importe quel nom ». Avec la valeur par défaut `localhost`, Caddy activerait HTTPS automatiquement avec un certificat local.
- `root /app/public` : la racine web. Seul `public/` est exposé ; `src/`, `config/`, `.env` restent inaccessibles depuis le navigateur.
- `encode zstd br gzip` : compression des réponses. Une collection JSON de 20 événements passe de dizaines de kilo-octets à quelques-uns.
- `header { ... }` : en-têtes de sécurité adaptés à une API JSON. `X-Content-Type-Options nosniff` interdit au navigateur de « deviner » le type d'un contenu (protection contre certaines attaques XSS) ; `Referrer-Policy no-referrer` évite de divulguer l'URL d'origine ; `-Server` et `-X-Powered-By` **suppriment** les en-têtes qui annoncent le logiciel et sa version (inutile d'aider un attaquant).
- `php_server` : la directive magique de FrankenPHP. Elle sert les fichiers statiques s'ils existent, et sinon envoie tout à `public/index.php` (le **front controller** de Symfony).
- Les autres variables (`CADDY_GLOBAL_OPTIONS`, `CADDY_EXTRA_CONFIG`, `CADDY_SERVER_LOG_OPTIONS`, `CADDY_SERVER_EXTRA_DIRECTIVES`) sont des **points d'extension** : vides par défaut, elles permettent d'ajouter de la configuration sans modifier le fichier. C'est le modèle officiel de FrankenPHP pour Symfony.

### 4.2 Le worker

Crée `api/frankenphp/worker.Caddyfile` :

```text
worker {
	file ./public/index.php
	{$FRANKENPHP_WORKER_CONFIG}
}
```

`file ./public/index.php` déclare le script à garder en mémoire. `{$FRANKENPHP_WORKER_CONFIG}` permet d'ajouter des options, par exemple `num 2` pour limiter le nombre de workers. Retiens ce point : par défaut, FrankenPHP lance **un worker PHP par cœur de processeur**. Sur un serveur gratuit à 512 Mo, c'était trop : il a fallu `FRANKENPHP_WORKER_CONFIG=num 2` (on le voit dans `render.yaml` du dépôt de référence ; Module 11).

Comment Symfony sait-il qu'il tourne en worker ? Grâce au composant **Runtime** (`symfony/runtime`, installé avec le squelette) : `public/index.php` ne démarre pas l'application lui-même, il **renvoie une fonction** que le runtime appelle. Voici le fichier de référence, `api/public/index.php` :

```php
<?php

declare(strict_types=1);

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
```

Le runtime détecte FrankenPHP en mode worker et boucle : il crée le Kernel une fois, puis lui passe chaque requête. Tu n'as rien à écrire : ce fichier est créé par le squelette Symfony.

### 4.3 Les réglages PHP

Crée `api/frankenphp/conf.d/10-app.ini`, commun à tous les environnements :

```ini
expose_php = 0
date.timezone = UTC
apc.enable_cli = 1
session.use_strict_mode = 1
zend.detect_unicode = 0

; https://symfony.com/doc/current/performance.html
realpath_cache_size = 4096K
realpath_cache_ttl = 600
opcache.interned_strings_buffer = 16
opcache.max_accelerated_files = 20000
opcache.memory_consumption = 256
opcache.enable_file_override = 1

memory_limit = 256M
upload_max_filesize = 8M
post_max_size = 10M
```

| Réglage | Pourquoi |
|---|---|
| `expose_php = 0` | Ne pas annoncer la version de PHP (en-tête `X-Powered-By`) |
| `date.timezone = UTC` | Le serveur raisonne **toujours** en UTC ; les fuseaux des événements sont gérés explicitement (Modules 2 et 8). Règle d'or : stocker en UTC, afficher en local |
| `apc.enable_cli = 1` | APCu disponible aussi en ligne de commande (tests, worker) |
| `session.use_strict_mode = 1` | Refuser un identifiant de session inventé par le client |
| `realpath_cache_*` | Mémoriser la résolution des chemins de fichiers : moins d'accès disque |
| `opcache.*` | Taille du cache de code compilé ; Symfony + API Platform chargent beaucoup de fichiers, d'où 20 000 fichiers et 256 Mo |
| `memory_limit = 256M` | Plafond par requête ; assez pour un PDF, pas assez pour qu'une fuite tue le serveur |
| `upload_max_filesize`, `post_max_size` | Taille maximale des envois (une image d'événement, par exemple) |

Le préfixe `10-` règle l'ordre de lecture : PHP lit les fichiers par ordre alphabétique, donc `20-app.dev.ini` (lu après) peut surcharger `10-app.ini`.

Crée `api/frankenphp/conf.d/20-app.dev.ini` :

```ini
; Xdebug is installed but off by default. Enable with: XDEBUG_MODE=debug docker compose up -d
xdebug.client_host = host.docker.internal
```

`host.docker.internal` est le nom, vu depuis le conteneur, de **ta machine** Windows. C'est là qu'écoute ton éditeur quand tu débogues. Le mode d'Xdebug est piloté par la variable `XDEBUG_MODE` (dans `compose.yaml`), `off` par défaut.

Crée `api/frankenphp/conf.d/20-app.prod.ini` :

```ini
opcache.preload_user = root
opcache.preload = /app/config/preload.php
opcache.validate_timestamps = 0
```

- `opcache.preload` : au démarrage, PHP charge en mémoire les classes listées par `config/preload.php` (fichier généré par Symfony). Elles sont alors disponibles pour toutes les requêtes sans même consulter OPcache.
- `opcache.validate_timestamps = 0` : OPcache ne vérifie plus si les fichiers ont changé. En production, le code ne change jamais sans nouveau déploiement (nouvelle image) : autant économiser ces vérifications. **Jamais en dev**, sinon tes modifications ne seraient pas prises en compte.

### 4.4 L'entrypoint

L'**entrypoint** est le script lancé à chaque démarrage du conteneur, avant la commande principale. C'est lui qui transforme « un conteneur qui démarre » en « une API prête à répondre ». Crée `api/frankenphp/docker-entrypoint.sh` :

```bash
#!/bin/sh
set -e

# Setup only for the web server or console commands, not for arbitrary commands
if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ]; then
	if [ -z "$(ls -A 'vendor/' 2>/dev/null)" ]; then
		composer install --prefer-dist --no-progress --no-interaction
	fi

	# JWT key pair: generated once, kept in config/jwt/, never committed
	if [ ! -f config/jwt/private.pem ]; then
		php bin/console lexik:jwt:generate-keypair --skip-if-exists
	fi

	if [ -n "$DATABASE_URL" ] || grep -q ^DATABASE_URL= .env; then
		echo 'Waiting for database to be ready...'
		ATTEMPTS_LEFT=60
		until [ $ATTEMPTS_LEFT -eq 0 ] || DATABASE_ERROR=$(php bin/console dbal:run-sql -q "SELECT 1" 2>&1); do
			if [ $? -eq 255 ]; then
				ATTEMPTS_LEFT=0
				break
			fi
			sleep 1
			ATTEMPTS_LEFT=$((ATTEMPTS_LEFT - 1))
			echo "Still waiting for database... $ATTEMPTS_LEFT attempts left."
		done

		if [ $ATTEMPTS_LEFT -eq 0 ]; then
			echo 'The database is not up or not reachable:'
			echo "$DATABASE_ERROR"
			exit 1
		fi

		if [ "${RUN_MIGRATIONS:-1}" = '1' ] && [ -n "$(find ./migrations -iname '*.php' -print -quit)" ]; then
			php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing
		fi
	fi

	setfacl -R -m u:www-data:rwX -m u:"$(whoami)":rwX var 2>/dev/null || true
	setfacl -dR -m u:www-data:rwX -m u:"$(whoami)":rwX var 2>/dev/null || true
fi

exec docker-php-entrypoint "$@"
```

Lisons-le bloc par bloc. `"$1"` est le premier mot de la commande reçue (le `CMD` ou la commande donnée à `docker compose run`), `"$@"` la commande entière.

1. **Le filtre.** La préparation ne se fait que si l'on démarre le serveur (`frankenphp`), PHP (`php`, c'est le cas du worker Messenger) ou la console. Pour une commande quelconque, par exemple `composer` ou `bash`, on saute tout. C'est important : on pourra lancer `composer` dans un conteneur neuf même si l'application n'est pas encore installée. On s'en servira à la section 6.
2. **Les dépendances.** Si `vendor/` est vide (premier démarrage, volume neuf), on lance `composer install`. Personne n'a besoin de se souvenir de cette étape.
3. **Les clés JWT.** L'API signe ses jetons avec une paire de clés RSA (Module 3). Elles sont générées au premier démarrage, rangées dans `config/jwt/`, et **jamais commitées** (`.gitignore`). Chaque environnement (ton poste, la CI, la production) a donc ses propres clés.
4. **L'attente de la base.** Le conteneur PostgreSQL peut mettre plusieurs secondes à accepter les connexions. La boucle `until` essaie `SELECT 1` toutes les secondes, 60 fois au maximum. Code de sortie `255` : erreur qui ne se réglera pas en attendant (configuration invalide), on abandonne tout de suite. Au bout de 60 échecs, on affiche la dernière erreur et on quitte avec le code 1 : le conteneur s'arrête, et `docker compose logs php` te dit pourquoi.
5. **Les migrations.** Si `RUN_MIGRATIONS` vaut `1` (valeur par défaut) et qu'il existe au moins un fichier de migration, on les applique. `--all-or-nothing` les exécute dans **une seule transaction** : si la troisième échoue, les deux premières sont annulées, la base n'est jamais à moitié migrée. Le worker mettra `RUN_MIGRATIONS: "0"` : un seul conteneur doit migrer, sinon deux conteneurs pourraient lancer les mêmes migrations en même temps.
6. **Les droits sur `var/`.** `setfacl` donne les droits de lecture/écriture sur `var/` à l'utilisateur du serveur web (`www-data`) et à l'utilisateur courant, y compris pour les fichiers créés plus tard (`-d` : droits par défaut). `|| true` : si le système de fichiers ne supporte pas les ACL, on ignore l'erreur.
7. **`exec docker-php-entrypoint "$@"`.** On passe la main à l'entrypoint d'origine de l'image PHP, qui lance la commande. `exec` **remplace** le processus du script par celui de la commande : FrankenPHP devient le processus principal (PID 1) et reçoit directement les signaux d'arrêt.

> [!ATTENTION]
> Si au premier `docker compose up` tu vois `exec /usr/local/bin/docker-entrypoint: no such file or directory` alors que le fichier existe, c'est presque toujours une fin de ligne `CRLF` : Linux cherche l'interpréteur `/bin/sh\r`. Vérifie en bas à droite de VS Code que le fichier est en `LF`, corrige, puis reconstruis l'image (`docker compose build`). C'est pour cela qu'on a écrit `.gitattributes` en premier.

> [!NOTE]
> `set -e` arrête le script à la première commande qui échoue. Conséquence : si `lexik:jwt:generate-keypair` échoue (par exemple parce que le bundle Lexik n'est pas encore installé), le conteneur s'arrête. C'est pourquoi, à la section 6, on installera **toutes** les dépendances avant le premier `docker compose up`.

## 5. La pile locale : `api/compose.yaml`

Rappel — Tome 1, Module 2 : `compose.yaml` décrit des **services** (conteneurs), leurs **volumes**, leurs **ports** et leurs **dépendances**. Docker Compose v2 lit `compose.yaml` (le nom recommandé aujourd'hui ; `docker-compose.yml` reste accepté).

Voici le fichier de l'étape 1, tel qu'il est dans le commit `e10a826` (tu peux l'afficher avec `git show e10a826:api/compose.yaml`). Crée `api/compose.yaml` :

```yaml
# Fety API — local stack
#   docker compose up -d --wait                 # API + Postgres + Mailpit
#   docker compose --profile worker up -d       # + Messenger consumer
services:
  php:
    build:
      context: .
      target: frankenphp_dev
    image: fety-api-dev
    restart: unless-stopped
    environment:
      SERVER_NAME: ":80"
      DATABASE_URL: postgresql://${POSTGRES_USER:-app}:${POSTGRES_PASSWORD:-app}@database:5432/${POSTGRES_DB:-fety}?serverVersion=16&charset=utf8
      MAILER_DSN: smtp://mailer:1025
      XDEBUG_MODE: "${XDEBUG_MODE:-off}"
    volumes:
      - ./:/app
      # var/ (cache, logs) lives in a named volume: Windows/macOS bind mounts are slow
      - app_var:/app/var
      - app_vendor:/app/vendor
      - caddy_data:/data
      - caddy_config:/config
    ports:
      - "8000:80"
    depends_on:
      database:
        condition: service_healthy
    extra_hosts:
      - host.docker.internal:host-gateway

  # Messenger consumer: async e-mails, PDF tickets, scheduled tasks
  worker:
    image: fety-api-dev
    restart: unless-stopped
    command: ["php", "bin/console", "messenger:consume", "async", "scheduler_default", "--time-limit=3600", "--memory-limit=128M", "-vv"]
    environment:
      RUN_MIGRATIONS: "0"
      DATABASE_URL: postgresql://${POSTGRES_USER:-app}:${POSTGRES_PASSWORD:-app}@database:5432/${POSTGRES_DB:-fety}?serverVersion=16&charset=utf8
      MAILER_DSN: smtp://mailer:1025
    volumes:
      - ./:/app
      - app_var:/app/var
      - app_vendor:/app/vendor
    depends_on:
      - php
    profiles: [worker]

###> doctrine/doctrine-bundle ###
  database:
    image: postgres:${POSTGRES_VERSION:-16}-alpine
    environment:
      POSTGRES_DB: ${POSTGRES_DB:-fety}
      POSTGRES_PASSWORD: ${POSTGRES_PASSWORD:-app}
      POSTGRES_USER: ${POSTGRES_USER:-app}
    healthcheck:
      test: ["CMD", "pg_isready", "-d", "${POSTGRES_DB:-fety}", "-U", "${POSTGRES_USER:-app}"]
      timeout: 5s
      retries: 5
      start_period: 60s
    volumes:
      - database_data:/var/lib/postgresql/data:rw
    ports:
      - "55432:5432"
###< doctrine/doctrine-bundle ###

###> symfony/mailer ###
  mailer:
    image: axllent/mailpit
    ports:
      - "8025:8025"
    environment:
      MP_SMTP_AUTH_ACCEPT_ANY: 1
      MP_SMTP_AUTH_ALLOW_INSECURE: 1
###< symfony/mailer ###

volumes:
  app_var:
  app_vendor:
  caddy_data:
  caddy_config:
###> doctrine/doctrine-bundle ###
  database_data:
###< doctrine/doctrine-bundle ###
```

Rappelle-toi : l'indentation YAML est de **2 espaces** ici (c'est ce que dit `.editorconfig` pour `compose.yaml`).

### 5.1 Le service `php`

- `build.target: frankenphp_dev` : on construit l'étape **dev** du Dockerfile, pas la dernière.
- `image: fety-api-dev` : nom de l'image construite. Le service `worker` réutilisera **la même image** sans la reconstruire.
- `restart: unless-stopped` : si le conteneur plante, Docker le relance (sauf si tu l'as arrêté toi-même).
- `environment` :
  - `SERVER_NAME: ":80"` : Caddy écoute en HTTP sur le port 80 du conteneur (section 4.1). Pas de HTTPS local : plus simple pour `curl` et pour le proxy du front.
  - `DATABASE_URL` : l'adresse de PostgreSQL. L'hôte est `database`, **le nom du service** : dans le réseau Compose, chaque service est joignable par son nom. La syntaxe `${POSTGRES_USER:-app}` signifie « la variable `POSTGRES_USER` si elle existe, sinon `app` ». `serverVersion=16` dit à Doctrine quelle version de PostgreSQL il pilote, sans avoir à se connecter pour la demander.
  - `MAILER_DSN: smtp://mailer:1025` : les e-mails partent vers le service `mailer` (Mailpit), port SMTP 1025.
  - `XDEBUG_MODE` : `off` par défaut. Pour déboguer : `XDEBUG_MODE=debug docker compose up -d` (Git Bash) ou `$env:XDEBUG_MODE="debug"; docker compose up -d` (PowerShell).
- `ports: "8000:80"` : le port 80 du conteneur est publié sur le port 8000 de ta machine. L'API est sur `http://localhost:8000`.
- `depends_on.database.condition: service_healthy` : Compose ne démarre `php` qu'une fois le **healthcheck** de PostgreSQL au vert. Combiné à la boucle d'attente de l'entrypoint, c'est une double sécurité.
- `extra_hosts: host.docker.internal:host-gateway` : rend `host.docker.internal` disponible même là où Docker ne le définit pas automatiquement (Linux). Utile pour Xdebug.

### 5.2 Les volumes : le piège de la lenteur sous Windows

Regarde la section `volumes` du service `php` :

```yaml
    volumes:
      - ./:/app
      # var/ (cache, logs) lives in a named volume: Windows/macOS bind mounts are slow
      - app_var:/app/var
      - app_vendor:/app/vendor
      - caddy_data:/data
      - caddy_config:/config
```

La première ligne est un **bind mount** : ton dossier `api/` (sur le disque Windows) apparaît dans le conteneur sous `/app`. Tu modifies un fichier dans ton éditeur, PHP voit la modification. Indispensable en développement.

Mais un bind mount Windows → conteneur Linux traverse une couche de traduction (Docker Desktop fait le pont entre le système de fichiers Windows et la machine virtuelle WSL 2). Chaque accès à un fichier coûte cher. Or une requête Symfony touche **des milliers** de fichiers : les classes de `vendor/` (des dizaines de milliers de fichiers PHP) et le cache compilé dans `var/cache/`.

Pendant la construction de Fety, avec tout le projet en bind mount, chaque requête prenait environ **5 secondes**. La solution : les lignes 2 et 3. Elles montent des **volumes nommés** (`app_var`, `app_vendor`) **par-dessus** les sous-dossiers `/app/var` et `/app/vendor`. Un volume nommé vit **dans** la machine virtuelle Linux de Docker, sans traduction : accès natif. Résultat mesuré : environ **0,2 seconde** par requête. Vingt-cinq fois plus rapide, en deux lignes.

```text
Ton disque Windows (D:\...\api)          Conteneur php (/app)
──────────────────────────────           ─────────────────────────────
src/, config/, public/, ...   ──bind──►  /app/src, /app/config, ...  (lent, mais
                                                                       peu de fichiers)
(vendor/ absent ou ignoré)               /app/vendor ◄── volume app_vendor (rapide)
(var/ absent ou ignoré)                  /app/var    ◄── volume app_var    (rapide)
```

Le prix à payer : `vendor/` n'est **pas** sur ton disque Windows. Deux conséquences :

1. Toutes les commandes PHP (Composer, console, PHPUnit, PHPStan) s'exécutent **dans le conteneur** : `docker compose exec php ...`. C'est la règle du livre.
2. Ton éditeur ne voit pas les classes de `vendor/` pour l'autocomplétion. Solution documentée dans `api/README.md` : copier `vendor/` du conteneur vers ta machine de temps en temps, uniquement pour l'éditeur :

```bash
docker compose cp php:/app/vendor ./
```

Ce `vendor/` local est ignoré par Git (`.gitignore`) et par Docker (`.dockerignore`), et masqué dans le conteneur par le volume : il ne sert qu'à l'éditeur.

> [!ATTENTION]
> Si tu supprimes les volumes (`docker compose down -v`), `vendor/` est perdu **et la base aussi** (`database_data`). L'entrypoint réinstallera les dépendances au prochain démarrage (section 4.4, bloc 2), mais tes données PostgreSQL seront effacées. N'utilise `-v` que si tu veux vraiment repartir de zéro.

`caddy_data` et `caddy_config` gardent les données de Caddy (certificats, configuration automatique) entre deux redémarrages.

### 5.3 Le service `worker`

- Même image (`fety-api-dev`), mêmes volumes : c'est la même application, lancée avec une autre commande.
- `command` : `messenger:consume async scheduler_default` lit deux files : `async` (les messages que l'API envoie en arrière-plan) et `scheduler_default` (les tâches planifiées du composant Scheduler). Ces transports n'existent pas encore à l'étape 1 : ils seront configurés aux Modules 5 et 7. C'est pourquoi le worker est derrière un **profil**.
- `--time-limit=3600 --memory-limit=128M` : le worker s'arrête de lui-même au bout d'une heure ou s'il dépasse 128 Mo, et `restart: unless-stopped` le relance tout neuf. Un processus PHP qui tourne des jours finit par accumuler de la mémoire ; le redémarrer régulièrement est la pratique recommandée.
- `-vv` : journal détaillé, pratique en dev pour voir chaque message traité.
- `RUN_MIGRATIONS: "0"` : seul `php` migre (section 4.4).
- `profiles: [worker]` : le service ne démarre **que** si on active le profil (`docker compose --profile worker up -d`). Sans profil, `docker compose up` ignore le worker.

> [!NOTE]
> Plus tard (après l'étape 1), le dépôt de référence a ajouté au worker :
>
> ```yaml
>     # The image's healthcheck probes Caddy (port 2019), which a consumer never starts.
>     healthcheck:
>       disable: true
> ```
>
> Le worker hérite du `HEALTHCHECK` du Dockerfile, qui interroge Caddy. Mais le worker ne lance pas Caddy : il était donc marqué `unhealthy` en permanence, et `docker compose --profile worker up -d --wait` échouait. Tu peux ajouter ces lignes dès maintenant ; l'exercice 1.5 te fait observer le problème.

### 5.4 Les services `database` et `mailer`

- `postgres:${POSTGRES_VERSION:-16}-alpine` : PostgreSQL 16 sur Alpine Linux (image légère).
- Le **healthcheck** utilise `pg_isready`, l'outil officiel qui répond « oui » quand le serveur accepte des connexions. `start_period: 60s` laisse le temps à l'initialisation de la base au premier démarrage.
- `database_data` : volume nommé où PostgreSQL range ses fichiers. Tes données survivent à un `docker compose down`.
- `ports: "55432:5432"` : PostgreSQL est joignable depuis ta machine sur le port **55432** (pour un client graphique comme DBeaver ou pgAdmin : hôte `localhost`, port 55432, utilisateur `app`, mot de passe `app`, base `fety`). Le port inhabituel évite le conflit avec un PostgreSQL déjà installé sur Windows (port 5432). Les autres conteneurs, eux, utilisent `database:5432` dans le réseau interne.
- `mailer` : **Mailpit** attrape tous les e-mails envoyés en SMTP sur le port 1025 et les affiche dans une interface web sur `http://localhost:8025`. Aucun e-mail ne part réellement : tu peux tester sans spammer personne. `MP_SMTP_AUTH_ACCEPT_ANY` et `MP_SMTP_AUTH_ALLOW_INSECURE` acceptent n'importe quel identifiant sans chiffrement : parfait en local, impensable en production.

Les commentaires `###> doctrine/doctrine-bundle ###` … `###< doctrine/doctrine-bundle ###` sont des **marqueurs de recette Flex**. Quand une recette Symfony veut ajouter un service Docker, elle écrit entre ces marqueurs ; si tu désinstalles le paquet, Flex retire le bloc. Ces blocs ont été générés par les recettes de Doctrine et de Mailer, puis adaptés à la main (nom de la base, port, healthcheck).

> [!NOTE]
> Plus tard, le port de Mailpit est devenu `"${MAILPIT_PORT:-8025}:8025"` dans le dépôt de référence, parce que le port 8025 était déjà pris par le Mailpit d'un autre projet. Si tu as le même problème (« Bind for 0.0.0.0:8025 failed: port is already allocated »), fais cette modification dès maintenant.

## 6. Créer le projet Symfony dans le conteneur

Tu as maintenant `Dockerfile`, `frankenphp/` et `compose.yaml`, mais pas d'application Symfony. Et tu n'as pas PHP sur Windows. Comment lancer `composer create-project` ? **Dans un conteneur jetable**, grâce au filtre de l'entrypoint (section 4.4) qui laisse passer la commande `composer` sans rien préparer.

### 6.1 Construire l'image de développement

Depuis `D:\Projects\fety-tuto\api` :

```bash
docker compose build
```

La première construction télécharge l'image FrankenPHP et compile les extensions : compte 3 à 10 minutes selon ta connexion. Résultat attendu (fin) :

```text
 => exporting to image
 => => naming to docker.io/library/fety-api-dev
 ✔ php  Built
```

> [!ATTENTION]
> Si tu vois `failed to read dockerfile` ou `"/frankenphp/docker-entrypoint.sh": not found`, vérifie que tu es bien dans le dossier `api/` et que les fichiers de la section 4 existent avec les bons noms. Si la construction échoue sur `install-php-extensions` avec une erreur réseau, relance simplement : les couches déjà construites sont en cache.

### 6.2 Créer le squelette

Le squelette Symfony (`symfony/skeleton`) ne peut pas être créé dans un dossier non vide. On le crée donc dans un sous-dossier temporaire `tmp/`, puis on déplace son contenu :

```bash
docker compose run --rm --no-deps php composer create-project symfony/skeleton:"8.1.*" tmp --prefer-dist --no-progress --no-interaction
docker compose run --rm --no-deps php sh -c "cp -Rp tmp/. . && rm -Rf tmp/"
```

- `docker compose run --rm` : lance un conteneur **jetable** du service `php`, exécute la commande, puis le supprime.
- `--no-deps` : ne démarre pas PostgreSQL (inutile pour l'instant).
- `symfony/skeleton:"8.1.*"` : la version 8.1 de Symfony, dernier correctif.
- `cp -Rp tmp/. .` copie **tout**, fichiers cachés compris, dans `/app`. Comme `/app/vendor` et `/app/var` sont des volumes nommés, `vendor/` et `var/` atterrissent directement dans les volumes : rapides dès le départ.

Point de contrôle : ton dossier `api/` contient maintenant `bin/`, `config/`, `public/`, `src/`, `composer.json`, `composer.lock`, `symfony.lock`, `.env`, `.gitignore`… mais **pas** de `vendor/` visible sous Windows (il est dans le volume).

```bash
docker compose run --rm --no-deps php php bin/console --version
```

Résultat attendu :

```text
Symfony 8.1.x (env: dev, debug: true)
```

> [!NOTE]
> Ici, l'entrypoint détecte la commande `php` : il essaie donc de préparer l'application (clés JWT, base…). Avec `--no-deps`, la base n'est pas lancée… mais le squelette n'a pas encore de `DATABASE_URL` dans `.env` ni Doctrine, donc le bloc « base » est sauté. Le bloc JWT, en revanche, appellerait `lexik:jwt:generate-keypair`, qui n'existe pas encore : si ta commande échoue sur ce point, utilise `sh -c "php bin/console --version"` (le premier mot devient `sh`, l'entrypoint ne prépare rien). On va justement installer Lexik dans un instant.

Vérifie aussi que le squelette n'a pas remplacé ton `.editorconfig` ou ton `.gitattributes` : compare-les avec la section 2.2 et remets ta version si besoin.

### 6.3 Les réglages de `composer.json`

Deux réglages avant d'installer quoi que ce soit :

```bash
docker compose run --rm --no-deps php composer config platform.php 8.4.15
docker compose run --rm --no-deps php composer config bump-after-update true
```

- `platform.php` : Composer choisit les versions des paquets **comme si** PHP valait 8.4.15, quelle que soit la version réelle du conteneur ou de la CI. Le `composer.lock` est ainsi stable pour toute l'équipe.
- `bump-after-update` : après chaque `composer update` ou `require`, Composer remonte les contraintes de `composer.json` à la version effectivement installée (par exemple `^3.4` au lieu de `^3.0`). Le fichier reflète la réalité, et l'on ne risque pas de redescendre par accident.

Vérifie dans `composer.json` :

```json
    "config": {
        "allow-plugins": {
            "php-http/discovery": true,
            "symfony/flex": true,
            "symfony/runtime": true
        },
        "bump-after-update": true,
        "sort-packages": true,
        "platform": {
            "php": "8.4.15"
        }
    },
```

(`php-http/discovery` apparaîtra quand une bibliothèque qui l'utilise sera installée ; Composer te demandera alors de l'autoriser.)


## 7. Installer les briques avec Flex

Rappel — Tome 1, Module 4 : **Symfony Flex** est un plugin Composer. Quand tu fais `composer require un/paquet`, Flex cherche sa **recette** et l'applique : il enregistre le bundle dans `config/bundles.php`, crée son fichier de configuration dans `config/packages/`, ajoute ses variables dans `.env` entre des marqueurs `###> paquet ###`, et note tout dans `symfony.lock`. On ne câble pas un bundle à la main (le fichier `api/AGENTS.md` du dépôt de référence le dit aussi : « Flex, not hand-wiring »).

L'étape 1 installe **d'un coup** toutes les briques dont Fety aura besoin, même celles qu'on ne configurera qu'aux modules suivants. Pourquoi ? Pour que l'image, le `composer.lock` et l'analyse statique soient stables dès le départ, et que chaque module suivant se concentre sur le code métier.

### 7.1 Les dépendances de production

Lance ces commandes l'une après l'autre (toujours depuis `api/`). On utilise encore `run --rm` : la pile n'est pas démarrée.

```bash
docker compose run --rm --no-deps php composer require api-platform/symfony api-platform/doctrine-orm doctrine/orm doctrine/doctrine-bundle doctrine/doctrine-migrations-bundle nelmio/cors-bundle phpdocumentor/reflection-docblock symfony/asset symfony/expression-language symfony/property-access symfony/property-info symfony/serializer symfony/validator symfony/twig-bundle
```

API Platform et sa couche Doctrine, l'ORM, les migrations, CORS, et les composants dont API Platform se sert (sérialiseur, validation, lecture des types et des docblocks, Twig pour la page Swagger).

```bash
docker compose run --rm --no-deps php composer require lexik/jwt-authentication-bundle gesdinet/jwt-refresh-token-bundle
```

L'authentification (Module 3). Lexik tire `symfony/security-bundle` comme dépendance ; Flex applique sa recette (`config/packages/security.yaml`).

```bash
docker compose run --rm --no-deps php composer require symfony/messenger symfony/doctrine-messenger symfony/scheduler symfony/workflow symfony/lock symfony/rate-limiter symfony/mailer symfony/uid symfony/string symfony/monolog-bundle
```

Les composants « pro » vus au Module 0, section 4.4.

```bash
docker compose run --rm --no-deps php composer require stripe/stripe-php dompdf/dompdf endroid/qr-code
```

Paiement (Module 6), PDF et QR codes (Module 7).

> [!ATTENTION]
> Pendant ces installations, Flex peut te poser une question du type « The recipe for this package contains some Docker configuration. Do you want to include Docker configuration from recipes? ». Ton `compose.yaml` contient déjà les blocs voulus : réponds **`n`** (non). Si tu as répondu oui par erreur, Flex a peut-être créé un `compose.override.yaml` ou modifié les blocs entre marqueurs : compare avec la section 5 et supprime le surplus. Autre question possible : autoriser le plugin `php-http/discovery` ; réponds **`y`**.

### 7.2 Les dépendances de développement

```bash
docker compose run --rm --no-deps php composer require --dev phpunit/phpunit symfony/browser-kit symfony/css-selector symfony/http-client symfony/debug-bundle symfony/web-profiler-bundle symfony/maker-bundle doctrine/doctrine-fixtures-bundle zenstruck/foundry dama/doctrine-test-bundle
docker compose run --rm --no-deps php composer require --dev phpstan/phpstan phpstan/phpstan-symfony phpstan/phpstan-doctrine friendsofphp/php-cs-fixer
```

| Paquet | Rôle |
|---|---|
| `phpunit/phpunit` | Les tests (crée `bin/phpunit`, `phpunit.dist.xml`, `tests/bootstrap.php`) |
| `symfony/browser-kit`, `css-selector`, `http-client` | Client HTTP de test (utilisé par `ApiTestCase` d'API Platform) |
| `symfony/debug-bundle`, `web-profiler-bundle` | Barre de debug et profileur en dev |
| `symfony/maker-bundle` | Générateurs `make:entity`, `make:migration`… |
| `doctrine/doctrine-fixtures-bundle`, `zenstruck/foundry` | Données de démo et de test (crée `src/DataFixtures/AppFixtures.php`, `src/Story/AppStory.php`) |
| `dama/doctrine-test-bundle` | Isolation des tests par transaction (branché au Module 9) |
| `phpstan/*`, `friendsofphp/php-cs-fixer` | Qualité (section 8) |

Point de contrôle : `composer.json` de ton dépôt doit maintenant ressembler à `git show e10a826:api/composer.json` (dans le dépôt de référence). Les contraintes de version peuvent différer d'un correctif si des versions plus récentes sont sorties depuis : ce n'est pas grave.

> [!NOTE]
> Tu remarqueras que `config/bundles.php` à l'étape `e10a826` ne contient ni le bundle Gesdinet ni le bundle DAMA, alors que les paquets sont installés. Leurs recettes sont des recettes « contrib » ou demandent une activation explicite ; leur branchement arrive dans les modules qui s'en servent (Module 3 pour Gesdinet, Module 9 pour DAMA). Fie-toi à `git show e10a826:api/config/bundles.php` pour vérifier ton état.

### 7.3 Ce que les recettes ont créé

Fais le tour. Les dossiers vides `src/Entity/`, `src/Repository/`, `src/ApiResource/`, `src/Controller/` contiennent un `.gitignore` vide pour que Git les garde. `src/Schedule.php` vient de la recette du Scheduler :

```php
#[AsSchedule]
class Schedule implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            ->stateful($this->cache) // ensure missed tasks are executed
            ->processOnlyLastMissedRun(true) // ensure only last missed task is run

            // add your own tasks here
            // see https://symfony.com/doc/current/scheduler.html#attaching-recurring-messages-to-a-schedule
        ;
    }
}
```

Le planning est vide ; tu y ajouteras l'expiration des commandes au Module 5. `stateful($this->cache)` mémorise la dernière exécution : si le worker était arrêté, la tâche manquée est rattrapée au redémarrage (une seule fois grâce à `processOnlyLastMissedRun(true)`).

## 8. Retoucher la configuration

Les recettes donnent une configuration par défaut. Quatre fichiers doivent être adaptés à Fety.

### 8.1 `.env`

Ouvre `api/.env`. Les recettes y ont ajouté des blocs. Adapte trois valeurs pour qu'elles correspondent à la pile Docker :

```ini
###> symfony/lock ###
# Choose one of the stores below
# postgresql+advisory://db_user:db_password@localhost/db_name
LOCK_DSN=flock
###< symfony/lock ###

###> symfony/mailer ###
MAILER_DSN=smtp://mailer:1025
###< symfony/mailer ###

###> doctrine/doctrine-bundle ###
# ...
DATABASE_URL="postgresql://app:app@database:5432/fety?serverVersion=16&charset=utf8"
###< doctrine/doctrine-bundle ###
```

Rappel des règles de chargement (elles sont écrites en tête du fichier) : `.env` contient les valeurs par défaut **commitées** ; `.env.local` (non commité) les surcharge sur ta machine ; `.env.dev`, `.env.test` donnent des valeurs par environnement ; et **les vraies variables d'environnement gagnent toujours**. C'est ce qui permet à `compose.yaml` d'imposer `DATABASE_URL` sans toucher au fichier.

> [!ATTENTION]
> Le fichier `.env` est commité : **aucun secret de production** dedans. `APP_SECRET` y est vide ; la valeur de dev est dans `.env.dev`, celle de test dans `.env.test`, celle de production est fournie par l'hébergeur (Render la génère, Module 11). La passphrase JWT de `.env` ne protège que des clés de développement générées localement.

`LOCK_DSN=flock` : les verrous du composant Lock utilisent des fichiers locaux. Suffisant tant qu'il n'y a qu'un conteneur (Module 5).

Vérifie aussi `.env.test` :

```ini
# define your env variables for the test env here
KERNEL_CLASS='App\Kernel'
APP_SECRET='$ecretf0rt3st'
```

### 8.2 `config/packages/api_platform.yaml`

Remplace le contenu généré par celui de Fety :

```yaml
api_platform:
    title: 'Fety — API de billetterie événementielle'
    description: |
        API REST de billetterie : événements, types de billets, commandes,
        paiement, billets PDF avec QR code et contrôle d'accès.
    version: 1.0.0
    formats:
        jsonld: ['application/ld+json']
        json: ['application/json']
    docs_formats:
        jsonld: ['application/ld+json']
        jsonopenapi: ['application/vnd.openapi+json']
        html: ['text/html']
    defaults:
        stateless: true
        pagination_items_per_page: 20
        pagination_maximum_items_per_page: 100
        pagination_client_items_per_page: true
        cache_headers:
            vary: ['Content-Type', 'Authorization', 'Origin']
    swagger:
        api_keys:
            JWT:
                name: Authorization
                type: header
```

- `formats` : l'API parle **JSON-LD** (format riche, avec `@id`, `@type`, pagination hypermédia) et JSON simple.
- `stateless: true` : aucune session PHP. L'identité vient du JWT à chaque requête : indispensable pour une API, et pour le mode worker.
- Pagination : 20 éléments par page par défaut, le client peut demander `itemsPerPage`, mais jamais plus de 100 (sinon un client pourrait demander un million de lignes d'un coup).
- `cache_headers.vary` : indique aux caches HTTP que la réponse dépend de ces en-têtes (deux utilisateurs différents ne doivent pas recevoir la même réponse en cache).
- `swagger.api_keys.JWT` : ajoute un bouton « Authorize » dans Swagger pour coller un jeton.

### 8.3 `config/packages/doctrine.yaml`

La recette convient presque telle quelle. Vérifie ces points (extrait de la référence) :

```yaml
doctrine:
    dbal:
        url: '%env(resolve:DATABASE_URL)%'
        # ...
    orm:
        validate_xml_mapping: true
        naming_strategy: doctrine.orm.naming_strategy.underscore
        identity_generation_preferences:
            Doctrine\DBAL\Platforms\PostgreSQLPlatform: identity
        auto_mapping: true
        mappings:
            App:
                type: attribute
                is_bundle: false
                dir: '%kernel.project_dir%/src/Entity'
                prefix: 'App\Entity'

when@test:
    doctrine:
        dbal:
            # "TEST_TOKEN" is typically set by ParaTest
            dbname_suffix: '_test%env(default::TEST_TOKEN)%'
```

`naming_strategy: underscore` : la propriété `startsAt` devient la colonne `starts_at`. `dbname_suffix` : en test, la base s'appelle `fety_test` ; tes tests ne détruiront jamais tes données de dev.

### 8.4 `src/` et `tests/` : la touche finale

Crée `api/tests/object-manager.php`, dont PHPStan aura besoin (section 9.1) :

```php
<?php

declare(strict_types=1);

// Lets PHPStan's Doctrine extension read the real entity mapping.
use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();

return $kernel->getContainer()->get('doctrine')->getManager();
```

Il démarre le Kernel et renvoie l'EntityManager : ainsi PHPStan connaît le **vrai** mapping de tes entités (types des colonnes, relations) et peut te signaler, par exemple, qu'une colonne `nullable` est déclarée non nullable en PHP.

## 9. Les outils qualité

### 9.1 PHPStan niveau 8

Crée `api/phpstan.dist.neon` :

```yaml
includes:
    - vendor/phpstan/phpstan-symfony/extension.neon
    - vendor/phpstan/phpstan-symfony/rules.neon
    - vendor/phpstan/phpstan-doctrine/extension.neon
    - vendor/phpstan/phpstan-doctrine/rules.neon

parameters:
    level: 8
    paths:
        - src
        - tests
    symfony:
        containerXmlPath: var/cache/dev/App_KernelDevDebugContainer.xml
    doctrine:
        objectManagerLoader: tests/object-manager.php
```

(Le format NEON ressemble à du YAML.)

- `level: 8` : PHPStan a des niveaux de 0 à 10. Le niveau 8 vérifie notamment que tu ne passes jamais une valeur possiblement `null` là où un objet est attendu : c'est la cause numéro un des erreurs « Call to a member function on null » en production.
- Les extensions Symfony et Doctrine apprennent à PHPStan à comprendre le framework : `containerXmlPath` lui donne le conteneur compilé (pour connaître le type exact de chaque service), `objectManagerLoader` le mapping Doctrine.
- Le suffixe `.dist` signifie « version distribuée » : commitée, partagée par tous. Un développeur peut créer `phpstan.neon` (non commité) pour ses réglages perso.

> [!ATTENTION]
> `var/cache/dev/App_KernelDevDebugContainer.xml` n'existe qu'une fois le cache de dev construit. Si PHPStan se plaint que ce fichier est introuvable, lance d'abord `docker compose exec php php bin/console cache:warmup`.

### 9.2 PHP-CS-Fixer

Crée `api/.php-cs-fixer.dist.php` :

```php
<?php

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude(['var', 'vendor'])
    ->notPath([
        'config/bundles.php',
        'config/reference.php',
    ])
;

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'declare_strict_types' => true,
        'strict_comparison' => true,
        'ordered_imports' => ['imports_order' => ['class', 'function', 'const']],
        'phpdoc_to_comment' => false,
    ])
    ->setFinder($finder)
;
```

- `@Symfony` : le style officiel de Symfony. `@Symfony:risky` : des règles qui **peuvent** changer le comportement (d'où `setRiskyAllowed(true)`), par exemple remplacer une fonction par une variante plus stricte.
- `declare_strict_types` : ajoute `declare(strict_types=1);` en tête de chaque fichier PHP. Avec ce mode, PHP refuse de convertir silencieusement `"12"` en `12` lors d'un appel typé.
- `strict_comparison` : remplace `==` par `===`. Fini les surprises du type `0 == "a"`.
- `ordered_imports` : trie les `use` (classes, puis fonctions, puis constantes).
- `phpdoc_to_comment => false` : ne transforme pas les `/** ... */` en commentaires simples ; on en a besoin pour les annotations de types lues par PHPStan (`/** @var list<Ticket> */`).
- `config/bundles.php` et `config/reference.php` sont exclus : ce sont des fichiers gérés par Symfony.

Lance-le une première fois pour mettre **tout** le code généré au bon format :

```bash
docker compose run --rm --no-deps php vendor/bin/php-cs-fixer fix
```

Résultat attendu : une liste de fichiers corrigés (`src/Kernel.php`, `src/Schedule.php`, `public/index.php`, `src/DataFixtures/AppFixtures.php`…). C'est ce qui explique que tous ces fichiers commencent par `declare(strict_types=1);` dans le commit de référence, alors que les recettes ne l'écrivent pas toujours.

### 9.3 PHPUnit

La recette a créé `phpunit.dist.xml`. Compare-le avec `git show e10a826:api/phpunit.dist.xml`. Les points importants :

```xml
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         colors="true"
         failOnDeprecation="true"
         failOnNotice="true"
         failOnWarning="true"
         bootstrap="tests/bootstrap.php"
         cacheDirectory=".phpunit.cache"
>
    <php>
        <ini name="display_errors" value="1" />
        <ini name="error_reporting" value="-1" />
        <server name="APP_ENV" value="test" force="true" />
        <server name="SHELL_VERBOSITY" value="-1" />
    </php>
    <!-- ... -->
    <extensions>
        <bootstrap class="Zenstruck\Foundry\PHPUnit\FoundryExtension" />
    </extensions>
</phpunit>
```

`failOnDeprecation`, `failOnNotice`, `failOnWarning` : un test qui déclenche une **dépréciation** (fonction qui disparaîtra dans la prochaine version) **échoue**. C'est sévère, mais c'est ce qui permet de passer d'une version de Symfony à la suivante sans mauvaise surprise. `APP_ENV=test` forcé : les tests ne tournent jamais sur la base de dev. L'extension Foundry prépare les fabriques de données (Module 2).

## 10. Les fichiers d'accompagnement

### 10.1 `.gitignore` et `.dockerignore`

Les recettes ont rempli `api/.gitignore` (blocs `###> ... ###`). Vérifie qu'il contient bien, entre autres :

```text
/.env.local
/.env.local.php
/.env.*.local
/var/
/vendor/
/config/jwt/*.pem
/.php-cs-fixer.php
/.php-cs-fixer.cache
/phpunit.xml
/.phpunit.cache/
```

Les clés JWT (`*.pem`) ne doivent **jamais** être commitées : quelqu'un qui possède la clé privée peut fabriquer un jeton administrateur.

Crée `api/.dockerignore` (ce que `docker build` ne doit pas envoyer) :

```text
**/*.log
**/*.md
**/._*
**/.DS_Store
**/.git/
**/.gitattributes
**/.gitignore
**/compose.*.yaml
**/compose.yaml
**/Dockerfile
**/Thumbs.db
.env.local
.env.*.local
.php-cs-fixer.cache
config/jwt/*.pem
var/
vendor/
tests/
```

Trois raisons : **sécurité** (pas de `.env.local` ni de clés dans l'image), **justesse** (pas de `vendor/` de ta machine qui écraserait celui de l'image prod), **vitesse** (moins de fichiers envoyés au moteur de build). Les tests ne servent à rien en production.

### 10.2 Le Makefile

Crée `api/Makefile`. Il ne marchera pas sous Windows sans `make`, mais il sert à tes collègues sous Linux/WSL et à la CI, et c'est une **documentation exécutable** des commandes du projet :

```text
# Fety API — developer shortcuts (run `make` to list them)
DC      = docker compose
PHP     = $(DC) exec php
CONSOLE = $(PHP) php bin/console

.DEFAULT_GOAL := help
.PHONY: help up down build sh logs composer console db-reset migration migrate fixtures test cs cs-fix stan qa

help: ## List available commands
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-14s\033[0m %s\n", $$1, $$2}'

## —— Docker ————————————————————————————————————————————
up: ## Start the stack (API + Postgres + Mailpit + worker)
	$(DC) --profile worker up -d --wait

down: ## Stop the stack
	$(DC) --profile worker down --remove-orphans

build: ## Rebuild images
	$(DC) build --pull

sh: ## Shell inside the PHP container
	$(PHP) bash

logs: ## Follow logs
	$(DC) logs -f --tail=50

## —— Symfony ———————————————————————————————————————————
composer: ## Run composer, e.g. make composer c="require foo/bar"
	$(PHP) composer $(c)

console: ## Run bin/console, e.g. make console c="debug:router"
	$(CONSOLE) $(c)

migration: ## Generate a migration from entity changes
	$(CONSOLE) make:migration --no-interaction

migrate: ## Apply migrations
	$(CONSOLE) doctrine:migrations:migrate --no-interaction

fixtures: ## Load demo data (purges the database!)
	$(CONSOLE) doctrine:fixtures:load --no-interaction

db-reset: ## Drop, recreate, migrate and load fixtures
	$(CONSOLE) doctrine:database:drop --force --if-exists
	$(CONSOLE) doctrine:database:create
	$(CONSOLE) doctrine:migrations:migrate --no-interaction
	$(CONSOLE) doctrine:fixtures:load --no-interaction

## —— Quality ———————————————————————————————————————————
test: ## Run PHPUnit (creates the test database if needed)
	$(PHP) sh -c 'APP_ENV=test php bin/console doctrine:database:create --if-not-exists -q && APP_ENV=test php bin/console doctrine:migrations:migrate -n -q && php bin/phpunit $(c)'

cs: ## Check code style
	$(PHP) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Fix code style
	$(PHP) vendor/bin/php-cs-fixer fix

stan: ## Static analysis (PHPStan level 8)
	$(PHP) vendor/bin/phpstan analyse --memory-limit=1G

qa: cs stan test ## Everything CI runs
```

> [!ATTENTION]
> Dans un Makefile, les lignes de commande sous une cible commencent **obligatoirement par une tabulation**, pas par des espaces. Sinon : `Makefile:15: *** missing separator. Stop.` Pense à régler ton éditeur.

Comment le lire : `$(DC)` vaut `docker compose`, `$(PHP)` vaut `docker compose exec php`, `$(CONSOLE)` vaut `docker compose exec php php bin/console`. Donc `make migrate` = `docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction`. La cible `help` lit les commentaires `## ...` de chaque cible et les affiche joliment : le Makefile se documente lui-même.

La cible `test` mérite qu'on s'y arrête : avant PHPUnit, elle crée la base de test si besoin et applique les migrations, **en environnement test**. Sous Windows, la commande équivalente est :

```bash
docker compose exec php sh -c "APP_ENV=test php bin/console doctrine:database:create --if-not-exists -q && APP_ENV=test php bin/console doctrine:migrations:migrate -n -q && php bin/phpunit"
```

### 10.3 Le README

Crée `api/README.md` : c'est la première chose qu'un recruteur ou un collègue ouvre. Reprends celui de l'étape 1 (`git show e10a826:api/README.md` dans le dépôt de référence) : comment démarrer, les URL des services, les commandes utiles, la stack. Tu l'enrichiras à chaque module.

## 11. Démarrer et tester ce qu'on a construit

### 11.1 Premier démarrage

```bash
docker compose up -d --wait
```

`-d` : en arrière-plan. `--wait` : la commande ne rend la main que lorsque les services sont **healthy** (healthchecks au vert). Résultat attendu (fin) :

```text
 ✔ Container api-database-1  Healthy
 ✔ Container api-mailer-1    Healthy
 ✔ Container api-php-1       Healthy
```

(Le préfixe `api-` vient du nom du dossier ; Mailpit peut s'afficher « Started » au lieu de « Healthy » selon la version de l'image.)

Que s'est-il passé dans le conteneur `php` ? Regarde :

```bash
docker compose logs php
```

Tu dois voir la génération des clés JWT puis `Waiting for database to be ready...` et le démarrage de FrankenPHP. Pas de migration : le dossier `migrations/` est vide.

> [!ATTENTION]
> Erreurs fréquentes au premier démarrage :
> - `port is already allocated` sur 8000, 8025 ou 55432 : un autre programme occupe le port. Arrête-le, ou change le port de gauche dans `compose.yaml` (par exemple `"8001:80"`).
> - `dependency failed to start: container api-php-1 is unhealthy` : lis `docker compose logs php`. Le plus souvent : base injoignable (vérifie `DATABASE_URL`) ou entrypoint en `CRLF`.
> - `SQLSTATE[08006] ... password authentication failed` : le volume `database_data` a été créé avec un autre mot de passe lors d'un essai précédent. PostgreSQL ne lit `POSTGRES_PASSWORD` qu'à la création du volume. Solution radicale en dev : `docker compose down -v` puis `up` à nouveau.

### 11.2 Les points de contrôle

**L'API répond :**

```bash
curl -i http://localhost:8000/api
```

Résultat attendu : `HTTP/1.1 200 OK`, `Content-Type: text/html`, la page Swagger (HTML). Ouvre aussi `http://localhost:8000/api` dans ton navigateur : la documentation « Fety — API de billetterie événementielle » s'affiche, sans aucune opération (normal, il n'y a pas encore de ressource). Vérifie dans les en-têtes l'absence de `Server` et de `X-Powered-By` (section 4.1).

**Symfony voit la base :**

```bash
docker compose exec php php bin/console dbal:run-sql "SELECT version()"
```

Résultat attendu : une ligne contenant `PostgreSQL 16.x`.

**Mailpit :** ouvre `http://localhost:8025`. Boîte vide.

**La qualité passe :**

```bash
docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff
docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G
docker compose exec php php bin/phpunit
```

Résultats attendus :

```text
Found 0 of N files that can be fixed ...
 [OK] No errors
No tests executed!
```

PHPUnit n'a pas encore de test : « No tests executed! » est normal à cette étape. Le premier test arrive au Module 2.

**La vitesse :** recharge `http://localhost:8000/api` plusieurs fois. Après le premier appel (construction du cache), chaque réponse doit prendre bien moins d'une seconde. Si tu es à plusieurs secondes, vérifie que les volumes `app_var` et `app_vendor` sont bien montés (`docker compose exec php df -h /app/vendor` doit montrer un autre système de fichiers que `/app`).

**L'image de production se construit :**

```bash
docker build --target frankenphp_prod -t fety-api-prod .
```

Résultat attendu : la construction se termine sans erreur. Tu ne la lances pas maintenant (il lui faudrait une base et des secrets) ; on le fera au Module 11.

### 11.3 Comparer avec la référence et commiter

Depuis `D:\Projects\fety-tuto` :

```bash
git status
```

Vérifie qu'il n'y a **ni** `vendor/`, **ni** `var/`, **ni** `config/jwt/*.pem` dans la liste. Compare quelques fichiers avec la référence, par exemple :

```bash
git -C D:\Projects\fety show e10a826:api/Dockerfile > %TEMP%\ref-Dockerfile
```

(ou plus simplement, ouvre les deux fichiers côte à côte dans ton éditeur). Puis commite :

```bash
git add .
git commit -m "chore(api): bootstrap Symfony 8.1 + API Platform 5, FrankenPHP Docker, quality tools"
```

Ton premier commit correspond à l'étape `e10a826`. Bravo : ta cuisine est installée.

## Ce qu'un recruteur peut te demander

**1. « Pourquoi un Dockerfile multi-étapes ? »**
Pour partager une base commune (PHP, extensions, configuration) entre dev et prod, tout en ayant une image de dev outillée (Xdebug, code monté) et une image de prod légère (code copié, pas de dépendances de dev, OPcache figé, mode worker). La CI et la production partent de la même base que le poste du développeur.

**2. « Pourquoi copier `composer.json` avant le reste du code ? »**
Pour le cache des couches Docker : l'installation des dépendances est la couche la plus longue et ne dépend que de `composer.json`/`.lock`. Quand on change seulement `src/`, Docker réutilise cette couche et la construction prend quelques secondes.

**3. « Ton API était lente sous Windows, pourquoi et qu'as-tu fait ? »**
Le bind mount Windows → Linux est lent sur des milliers de petits fichiers ; Symfony lit `vendor/` et `var/cache` à chaque requête. J'ai mis `vendor/` et `var/` dans des volumes nommés, natifs côté Linux : on est passé d'environ 5 s à 0,2 s par requête. En contrepartie, toutes les commandes PHP passent par le conteneur.

**4. « Que fait ton entrypoint ? »**
Il installe les dépendances si `vendor/` est vide, génère les clés JWT au premier démarrage, attend que PostgreSQL réponde, applique les migrations en une seule transaction (sauf pour le worker), règle les droits sur `var/`, puis fait `exec` de la commande pour qu'elle reçoive les signaux d'arrêt.

**5. « Qu'est-ce que le mode worker de FrankenPHP, et quel est le risque ? »**
L'application Symfony est démarrée une fois et sert de nombreuses requêtes, ce qui évite de reconstruire le Kernel à chaque fois. Les risques : un état qui fuit d'une requête à l'autre dans un service mal conçu, et la consommation mémoire (un worker par CPU par défaut, réglable avec `num`).

**6. « Pourquoi PHPStan niveau 8 dès le début ? »**
Parce qu'il est gratuit à l'installation sur un projet vide et très coûteux à ajouter plus tard. Le niveau 8 attrape notamment les `null` non gérés, première cause d'erreurs en production. Les extensions Symfony et Doctrine lui donnent le vrai conteneur et le vrai mapping.

**7. « Comment gères-tu les secrets ? »**
`.env` est commité mais ne contient que des valeurs de dev ; les surcharges locales sont dans `.env.local` (ignoré) ; en production, les vraies variables d'environnement de l'hébergeur priment et `composer dump-env prod` compile la configuration. Les clés JWT sont générées par environnement et exclues de Git et de l'image.

## Résumé du module

- Un environnement pro garantit **reproductibilité**, **rapidité** et **qualité dès la première ligne**.
- `.gitattributes` (`eol=lf`) en premier : un script shell en `CRLF` casse dans le conteneur.
- `api/Dockerfile` : trois étapes, `frankenphp_base` → `frankenphp_dev` (Xdebug, code monté) et `frankenphp_prod` (dernière, code copié, `--no-dev`, autoload authoritative, `dump-env`, preload, worker).
- `api/frankenphp/Caddyfile` est piloté par des variables : `SERVER_NAME`, `FRANKENPHP_CONFIG` (`import worker.Caddyfile` en prod), en-têtes de sécurité, `php_server`.
- `api/frankenphp/docker-entrypoint.sh` prépare l'application puis fait `exec`.
- `api/compose.yaml` : `php`, `worker` (profil), `database` (PostgreSQL 16, healthcheck, port 55432), `mailer` (Mailpit 8025) ; `vendor/` et `var/` en **volumes nommés** (5 s → 0,2 s).
- Le projet Symfony est créé **dans** un conteneur jetable, puis les briques sont installées avec Flex.
- Qualité : PHPStan 8 (avec conteneur et mapping réels), PHP-CS-Fixer `@Symfony:risky` + `declare_strict_types`, PHPUnit qui échoue sur les dépréciations.
- Sous Windows : pas de `make`, la commande Docker Compose complète à la place.

## Mémo des commandes

| Commande | Effet |
|---|---|
| `docker compose build` | Construire l'image de dev |
| `docker compose up -d --wait` | Démarrer API + base + Mailpit et attendre qu'ils soient prêts |
| `docker compose --profile worker up -d` | Démarrer aussi le worker |
| `docker compose down` / `down -v` | Arrêter / arrêter et **effacer** les volumes |
| `docker compose logs -f php` | Suivre les journaux de l'API |
| `docker compose exec php bash` | Shell dans le conteneur |
| `docker compose run --rm --no-deps php <cmd>` | Commande dans un conteneur jetable |
| `docker compose exec php composer require <paquet>` | Installer un paquet |
| `docker compose exec php php bin/console <commande>` | Console Symfony |
| `docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G` | Analyse statique |
| `docker compose exec php vendor/bin/php-cs-fixer fix [--dry-run --diff]` | Formatage |
| `docker compose exec php php bin/phpunit` | Tests |
| `docker compose cp php:/app/vendor ./` | Copier `vendor/` pour l'autocomplétion de l'éditeur |
| `docker build --target frankenphp_prod -t fety-api-prod .` | Construire l'image de production |

## Exercices

### Exercice 1.1 — La table de traduction du Makefile ⭐

**Objectif** : savoir traduire n'importe quelle cible du Makefile en commande Windows.

**Consignes** : sur la branche `exo/1-1`, crée un fichier `api/docs/commandes.md` qui donne, pour les cibles `up`, `down`, `sh`, `migrate`, `fixtures`, `db-reset`, `cs`, `stan`, la commande Docker Compose complète équivalente.

**Vérification** : chaque commande, collée dans PowerShell, fonctionne (sauf `migrate`, `fixtures` et `db-reset` qui n'ont encore rien à faire ou échouent faute de fixtures : vérifie seulement qu'elles se lancent).

### Exercice 1.2 — Mesurer le gain des volumes nommés ⭐⭐

**Objectif** : constater toi-même le piège des bind mounts sous Windows.

**Consignes** :
1. Mesure le temps de `curl -s -o NUL -w "%{time_total}" http://localhost:8000/api` (PowerShell : `curl.exe`) cinq fois.
2. Sur la branche `exo/1-2`, commente les lignes `app_var:/app/var` et `app_vendor:/app/vendor` du service `php`, puis `docker compose up -d --wait` (les dépendances doivent alors être présentes dans `api/vendor` côté Windows : lance `docker compose exec php composer install`).
3. Remesure cinq fois et compare.
4. Remets les volumes.

**Vérification** : tu obtiens un facteur de ralentissement net (plusieurs secondes contre une fraction de seconde) et tu sais l'expliquer.

### Exercice 1.3 — Activer Xdebug ⭐

**Objectif** : utiliser la variable `XDEBUG_MODE`.

**Consignes** :
1. Démarre la pile avec `XDEBUG_MODE=debug`.
2. Vérifie avec `docker compose exec php php -v` que Xdebug est actif.
3. Mesure à nouveau le temps de réponse de `/api`, puis reviens à `off`.

**Vérification** : `php -v` affiche « with Xdebug » ; la réponse est plus lente en mode `debug`.

### Exercice 1.4 — Lire les couches de l'image prod ⭐⭐

**Objectif** : comprendre le cache des couches.

**Consignes** :
1. Construis l'image prod deux fois de suite (`docker build --target frankenphp_prod -t fety-api-prod .`) et note le temps.
2. Modifie un commentaire dans `src/Kernel.php` et reconstruis. Quelles étapes sont `CACHED` ?
3. Ajoute un paquet léger (`composer require symfony/stopwatch`), reconstruis, observe, puis annule (`git checkout -- composer.json composer.lock` et `composer install`).

**Vérification** : tu sais dire quelle modification invalide la couche `composer install`.

### Exercice 1.5 — Le worker « unhealthy » ⭐⭐

**Objectif** : reproduire et corriger un piège réel.

**Consignes** :
1. Avec le `compose.yaml` de l'étape 1, lance `docker compose --profile worker up -d --wait`.
2. Observe l'état du worker (`docker compose ps`) au bout d'une ou deux minutes. Lis ses journaux.
3. Explique ce qui se passe et corrige.

**Indice** : regarde la ligne `HEALTHCHECK` du Dockerfile. Est-ce que le worker lance Caddy ?

**Vérification** : après correction, `--wait` rend la main sans erreur liée au healthcheck.

### Exercice 1.6 — Mailpit sur un autre port ⭐

**Objectif** : rendre un port configurable.

**Consignes** : modifie le service `mailer` pour que le port publié soit lu dans `MAILPIT_PORT` (8025 par défaut), démarre avec `MAILPIT_PORT=8026`, et vérifie `http://localhost:8026`. Documente-le dans `api/README.md`.

**Vérification** : Mailpit répond sur 8026 ; sans la variable, sur 8025.

### Exercice 1.7 — Casser PHPStan exprès ⭐⭐

**Objectif** : voir le niveau 8 à l'œuvre.

**Consignes** : sur la branche `exo/1-7`, crée `src/Demo/Greeter.php` avec une méthode `greet(?string $name): string` qui renvoie `'Salut '.strtoupper($name)`. Lance PHPStan. Corrige l'erreur de deux façons différentes. Lance PHP-CS-Fixer en `--dry-run --diff` : que te propose-t-il si tu as oublié `declare(strict_types=1);` ?

**Vérification** : PHPStan signale le `null` possible ; après correction, `[OK] No errors`.

### Exercice 1.8 — Un script de vérification de la pile ⭐⭐⭐

**Objectif** : automatiser tous les points de contrôle de la section 11.2.

**Consignes** : sur la branche `exo/1-8`, écris `api/bin/check-stack.sh` (exécuté **dans** le conteneur) qui :
1. vérifie que la base répond (`SELECT 1`) ;
2. vérifie que `http://localhost/api` (depuis le conteneur, port 80) renvoie 200 et **pas** d'en-tête `X-Powered-By` ;
3. lance PHP-CS-Fixer en mode vérification, PHPStan et PHPUnit ;
4. affiche « PILE OK » ou le nom de l'étape en échec, et sort avec le code 0 ou 1.

Lance-le avec `docker compose exec php sh bin/check-stack.sh`.

**Vérification** : « PILE OK » sur une pile saine ; arrête PostgreSQL (`docker compose stop database`) et relance : le script doit échouer sur l'étape base.

## Corrigés

### Corrigé 1.1

| Cible | Commande |
|---|---|
| `up` | `docker compose --profile worker up -d --wait` |
| `down` | `docker compose --profile worker down --remove-orphans` |
| `sh` | `docker compose exec php bash` |
| `migrate` | `docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction` |
| `fixtures` | `docker compose exec php php bin/console doctrine:fixtures:load --no-interaction` |
| `db-reset` | les quatre commandes `doctrine:database:drop --force --if-exists`, `doctrine:database:create`, `doctrine:migrations:migrate --no-interaction`, `doctrine:fixtures:load --no-interaction`, chacune préfixée de `docker compose exec php php bin/console` |
| `cs` | `docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff` |
| `stan` | `docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G` |

Attention : `db-reset` échoue sur `drop` si l'API tient une connexion ouverte ; c'est normal avec PostgreSQL (« database is being accessed by other users »). Note que `up` lance le worker, qui à l'étape 1 ne trouve pas encore les transports `async` et `scheduler_default` : il redémarrera en boucle jusqu'au Module 5. Pour l'instant, préfère `docker compose up -d --wait`.

### Corrigé 1.2

Avec les volumes : de l'ordre de 0,1 à 0,3 s par requête après la première. Sans : plusieurs secondes (environ 5 s pendant la construction de Fety). Explication : chaque requête lit des milliers de fichiers de `vendor/` et du cache `var/cache/dev` ; à travers le bind mount, chaque accès traverse la passerelle Windows ↔ WSL 2. Les volumes nommés vivent dans le système de fichiers Linux de la VM Docker, d'où un accès natif. Pense à remettre les volumes, puis à supprimer le `api/vendor` créé côté Windows si tu ne veux pas le garder (il est ignoré par Git de toute façon).

### Corrigé 1.3

Git Bash :

```bash
XDEBUG_MODE=debug docker compose up -d --wait
docker compose exec php php -v
```

PowerShell :

```bash
$env:XDEBUG_MODE="debug"; docker compose up -d --wait
docker compose exec php php -v
```

Résultat attendu : une ligne `with Xdebug v3.x.x`. Compose recrée le conteneur `php` car son environnement a changé. Pour revenir : `XDEBUG_MODE=off docker compose up -d --wait` (ou `Remove-Item Env:XDEBUG_MODE` puis `docker compose up -d --wait` en PowerShell). Xdebug installé mais en mode `off` ne coûte presque rien ; en mode `debug`, chaque requête est plus lente, d'où le choix `off` par défaut.

### Corrigé 1.4

Deuxième construction sans changement : tout est `CACHED`, quelques secondes. Après modification de `src/Kernel.php` : les couches jusqu'à `RUN composer install ...` sont `CACHED` ; `COPY --link . ./` et les `RUN` suivants sont refaits. Après `composer require` : `composer.json` et `composer.lock` ont changé, donc `COPY --link composer.* symfony.* ./` est invalidé, et `composer install` est rejoué en entier. Conclusion : seule une modification des fichiers Composer (ou de ce qui précède dans le Dockerfile) invalide la couche la plus coûteuse.

### Corrigé 1.5

Le worker utilise l'image `fety-api-dev`, qui hérite du `HEALTHCHECK` de `frankenphp_base` : `curl -f http://localhost:2019/metrics`. Le worker exécute `messenger:consume`, pas `frankenphp` : Caddy n'écoute pas sur 2019, le healthcheck échoue, le conteneur passe `unhealthy` après la période de démarrage et `--wait` échoue. (À l'étape 1, le worker plante aussi parce que les transports `async` et `scheduler_default` n'existent pas encore : ses journaux le disent.) Correction, comme dans le dépôt de référence :

```yaml
    depends_on:
      - php
    # The image's healthcheck probes Caddy (port 2019), which a consumer never starts.
    healthcheck:
      disable: true
    profiles: [worker]
```

### Corrigé 1.6

```yaml
  mailer:
    image: axllent/mailpit
    ports:
      - "${MAILPIT_PORT:-8025}:8025"
```

Démarrage : `MAILPIT_PORT=8026 docker compose up -d --wait` (Git Bash) ou `$env:MAILPIT_PORT="8026"; docker compose up -d --wait` (PowerShell). Seul le port publié change : à l'intérieur du conteneur, Mailpit écoute toujours sur 8025, et l'API envoie toujours en SMTP sur `mailer:1025`. Ligne de README, comme dans la référence : « Port 8025 déjà pris (autre projet) : `MAILPIT_PORT=8026 docker compose up -d --wait`. »

### Corrigé 1.7

`src/Demo/Greeter.php` :

```php
<?php

declare(strict_types=1);

namespace App\Demo;

final class Greeter
{
    public function greet(?string $name): string
    {
        return 'Salut '.strtoupper($name);
    }
}
```

PHPStan (niveau 8) : « Parameter #1 $string of function strtoupper expects string, string|null given. » Corrections possibles : (1) rendre le paramètre non nullable, `greet(string $name)` ; (2) gérer le `null`, `return 'Salut '.strtoupper($name ?? 'inconnu');`. Sans `declare(strict_types=1);`, PHP-CS-Fixer propose de l'ajouter (règle `declare_strict_types`). Supprime ensuite la branche : ce fichier n'a rien à faire dans Fety.

### Corrigé 1.8

`api/bin/check-stack.sh` :

```bash
#!/bin/sh
# Vérifie la pile locale (à lancer DANS le conteneur php).
set -u

fail() {
	echo "ÉCHEC : $1"
	exit 1
}

php bin/console dbal:run-sql -q "SELECT 1" >/dev/null 2>&1 || fail "base de données"

HEADERS=$(curl -s -D - -o /dev/null http://localhost/api) || fail "API injoignable"
echo "$HEADERS" | head -n 1 | grep -q " 200" || fail "API : statut différent de 200"
echo "$HEADERS" | grep -qi "^x-powered-by" && fail "API : en-tête X-Powered-By présent"

vendor/bin/php-cs-fixer fix --dry-run --diff >/dev/null 2>&1 || fail "style (php-cs-fixer)"
vendor/bin/phpstan analyse --memory-limit=1G --no-progress >/dev/null 2>&1 || fail "PHPStan"

php bin/phpunit >/dev/null 2>&1
CODE=$?
# PHPUnit sort avec un code non nul quand il n'y a encore aucun test : on le tolère à l'étape 1.
if [ $CODE -ne 0 ] && [ -n "$(find tests -name '*Test.php' -print -quit)" ]; then
	fail "PHPUnit"
fi

echo "PILE OK"
```

Points clés : le script tourne dans le conteneur, donc l'API est sur `http://localhost` (port 80 du conteneur), pas 8000. `curl` est disponible dans l'image FrankenPHP (le healthcheck l'utilise). On n'utilise pas `set -e`, pour contrôler soi-même chaque échec et afficher l'étape fautive. Avec `docker compose stop database`, la première vérification échoue : « ÉCHEC : base de données », code de sortie 1. Relance ensuite `docker compose up -d --wait`. Ce script est une première ébauche de ce que fera la CI au Module 9.
