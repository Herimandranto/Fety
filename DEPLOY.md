# Déploiement de la démo

```
navigateur ──► Vercel (front React)
                 │  /api/*  (rewrite : même origine → cookie de refresh OK)
                 ▼
               Render, Francfort (conteneur FrankenPHP : API + worker Messenger)
                 │
                 ▼
               Neon (PostgreSQL 16)
```

Tout est gratuit. Limite connue : Render endort le service après 15 min sans
trafic, le premier appel prend ~50 s (voir « Garder l'API éveillée »).

## 1. Base de données — Neon

1. https://neon.tech → New project `fety`, PostgreSQL 16, région **AWS Europe Central (Frankfurt)**.
2. Dashboard → Connect → décocher **Connection pooling** → copier l'URL directe
   (hôte `ep-xxx.eu-central-1.aws.neon.tech`, **sans** `-pooler`).
3. La transformer au format Doctrine :
   ```
   postgresql://USER:PASSWORD@ep-xxx.eu-central-1.aws.neon.tech/neondb?serverVersion=16&charset=utf8&sslmode=require
   ```

## 2. API — Render

1. https://dashboard.render.com → **New → Blueprint** → choisir le dépôt GitHub `Fety`.
   Render lit `render.yaml` et crée le service `fety-api`.
2. Renseigner les deux variables demandées :
   - `DATABASE_URL` : l'URL Neon ci-dessus
   - `FRONT_URL` : l'URL Vercel (étape 3 ; mettre `https://fety.vercel.app` puis corriger si besoin)
3. Premier déploiement : build de l'image (~5 min). Au démarrage le conteneur
   génère les clés JWT, applique les migrations et lance le worker.
4. Vérifier : `https://fety-api.onrender.com/api/events` → 200.

Si le nom `fety-api` est pris, Render ajoute un suffixe : reporter l'URL exacte
dans `front/vercel.json`.

## 3. Données de démo

Les fixtures sont des outils de dev (absentes de l'image prod) : on les charge
depuis le conteneur local, pointé sur Neon.

```bash
cd api
docker compose exec -e APP_ENV=dev -e DATABASE_URL='<URL Neon>' php bin/console doctrine:migrations:migrate -n
docker compose exec -e APP_ENV=dev -e DATABASE_URL='<URL Neon>' php bin/console doctrine:fixtures:load -n
```

Comptes : `client@fety.test`, `orga@fety.test`, `orga2@fety.test`, `admin@fety.test` — `demo1234`.

## 4. Front — Vercel

1. https://vercel.com/new → importer le dépôt `Fety`.
2. **Root Directory : `front`** (le reste est lu dans `front/vercel.json`).
3. Deploy. Renommer le projet `fety` pour obtenir `https://fety.vercel.app`
   (sinon reporter l'URL obtenue dans `FRONT_URL` côté Render).

## Garder l'API éveillée (optionnel)

UptimeRobot (gratuit) : moniteur HTTP sur `https://fety-api.onrender.com/api/events`
toutes les 5 min. Le service ne s'endort plus (les 750 h/mois gratuites de Render
couvrent un service actif en permanence).

## Mises à jour

- `git push` → Render redéploie si `api/**` a changé, Vercel si `front/**` a changé.
- Un redéploiement de l'API régénère les clés JWT : les JWT en cours (15 min)
  deviennent invalides, mais les refresh tokens sont en base, le front en obtient
  un nouveau automatiquement au premier 401. Les sessions survivent.
- E-mails : `MAILER_DSN=null://null` (construits, pas envoyés). Pour les envoyer,
  mettre un DSN SMTP (Brevo, Resend…) dans les variables Render.
