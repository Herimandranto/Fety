# Déploiement Fety — pas à pas (checklist)

Cible : front React sur **Vercel**, API + worker sur **Render** (Francfort), base **Neon** (PostgreSQL 16). Tout gratuit.

```
navigateur ──► Vercel (front)  ──/api/* rewrite──►  Render (API FrankenPHP + worker)  ──►  Neon (Postgres 16)
```

Durée estimée : 45 min à 1 h (dont ~5–10 min de build Render).

> ⚠️ Ne jamais coller l'URL Neon (elle contient le mot de passe) dans un fichier commité, un chat ou une capture d'écran.

---

## 0. Pousser le code

```powershell
cd D:\Projects\fety
git status
git add render.yaml DEPLOY.md DEPLOY-PAS-A-PAS.md front/vercel.json api/frankenphp/docker-entrypoint.sh api/config/packages/framework.yaml api/.env api/tests/Api/Stats/StatsTest.php api/src/Entity/Ticket.php
git commit -m "chore(deploy): Render blueprint, Vercel config, deploy guide"
git push
```

(Le livre `formation/` : commit séparé quand tu veux —
`docs: Tome 2 learning book — rebuild Fety from scratch (13 modules, PDF)`.)

- [ ] Sur GitHub, `render.yaml` est visible à la racine du dépôt
- [ ] La CI GitHub Actions est verte (onglet **Actions**)

---

## 1. Base de données — Neon

1. https://neon.tech → **Sign up with GitHub**.
2. **New Project** :
   - Name : `fety`
   - Postgres version : **16**
   - Region : **AWS Europe Central 1 (Frankfurt)**
3. Dashboard → **Connect** → **décocher « Connection pooling »**.
   L'hôte doit être `ep-xxx.eu-central-1.aws.neon.tech` **sans** `-pooler`
   (le pooler casse les verrous/requêtes préparées de Doctrine).
4. Copier l'URL et la mettre au format Doctrine :
   ```
   postgresql://USER:PASSWORD@ep-xxx.eu-central-1.aws.neon.tech/neondb?serverVersion=16&charset=utf8&sslmode=require
   ```
5. La garder dans un gestionnaire de mots de passe / bloc-notes local (pas dans le repo).

- [ ] URL Neon directe (sans `-pooler`) au format Doctrine prête

---

## 2. API — Render

1. https://dashboard.render.com → **Sign up with GitHub** → autoriser l'accès au dépôt `Fety`.
2. **New → Blueprint** → choisir le dépôt `Fety`, branche `main`.
   Render lit `render.yaml` et propose le service **`fety-api`** (Docker, Frankfurt, Free).
3. Render demande les variables marquées `sync: false` :
   - `DATABASE_URL` = l'URL Neon de l'étape 1
   - `FRONT_URL` = `https://fety.vercel.app` (provisoire, corrigé à l'étape 5 si besoin)
   Les secrets (`APP_SECRET`, `JWT_PASSPHRASE`, `FAKE_PAYMENT_SECRET`) sont générés automatiquement.
4. **Apply** → le build Docker démarre (~5–10 min). Suivre l'onglet **Logs**.
   Au démarrage on doit voir : génération des clés JWT, `doctrine:migrations:migrate`, lancement du worker Messenger.
5. Noter l'URL exacte du service (en haut de la page) : normalement `https://fety-api.onrender.com`.

Vérifier :
```powershell
curl.exe -i https://fety-api.onrender.com/api/events
```
- [ ] Réponse `200` (liste vide pour l'instant : normal)
- [ ] Si l'URL n'est **pas** `fety-api.onrender.com` → noter la vraie, à reporter à l'étape 4

**Si le déploiement échoue** : onglet Logs.
- `SQLSTATE ... connection` → `DATABASE_URL` fausse (pooler ? `sslmode=require` manquant ?).
- Health check timeout → vérifier que `/api/events` répond ; le premier boot peut être long.
- Out of memory (512 Mo) → `FRANKENPHP_WORKER_CONFIG` doit rester `num 2`.

---

## 3. Données de démo (fixtures)

Les fixtures ne sont pas dans l'image prod : on les charge depuis le conteneur **local**, pointé sur Neon.

```powershell
cd D:\Projects\fety\api
docker compose up -d
docker compose exec -e APP_ENV=dev -e DATABASE_URL='<URL Neon>' php bin/console doctrine:migrations:migrate -n
docker compose exec -e APP_ENV=dev -e DATABASE_URL='<URL Neon>' php bin/console doctrine:fixtures:load -n
```

> ⚠️ `doctrine:fixtures:load` **vide la base cible** avant de la remplir. Vérifier deux fois que l'URL est bien celle de la démo Neon.

Vérifier :
```powershell
curl.exe https://fety-api.onrender.com/api/events
```
- [ ] Des événements apparaissent

Comptes de démo (mot de passe `demo1234`) : `client@fety.test`, `orga@fety.test`, `orga2@fety.test`, `admin@fety.test`.

---

## 4. Front — Vercel

1. Si l'URL Render diffère de `fety-api.onrender.com` : modifier `front/vercel.json`
   (`"destination": "https://<vraie-url>/api/:path*"`), commit + push.
2. https://vercel.com/new → **Continue with GitHub** → importer `Fety`.
3. Réglages :
   - **Project Name** : `fety`
   - **Root Directory** : `front`
   - Framework : Vite (auto-détecté). Build/Output : laisser par défaut.
4. **Deploy** (~1 min). Noter l'URL obtenue (idéalement `https://fety.vercel.app`).

- [ ] Le site s'ouvre et affiche le catalogue

---

## 5. Relier front et API

Si l'URL Vercel n'est **pas** `https://fety.vercel.app` :
Render → `fety-api` → **Environment** → `FRONT_URL` = vraie URL Vercel → **Save** (redéploie automatiquement).

- [ ] `FRONT_URL` = URL Vercel exacte (sans `/` final)

---

## 6. Test de bout en bout (sur l'URL Vercel)

- [ ] Catalogue visible, page d'un événement OK
- [ ] Connexion `client@fety.test` / `demo1234`
- [ ] Recharger la page (F5) → toujours connecté (cookie de refresh OK)
- [ ] Commander des billets → paiement fictif → commande « payée » (le worker a tourné)
- [ ] « Mes billets » affiche les billets (QR)
- [ ] Déconnexion, connexion `orga@fety.test` → tableau de bord organisateur, stats d'un événement
- [ ] Scanner un billet (code) → check-in visible dans les stats

**Point à vérifier (limite connue)** : derrière le rewrite Vercel, l'API peut voir l'IP de Vercel au lieu de celle du visiteur → le throttling du login serait partagé par tous.
Test : 6 mauvais mots de passe d'affilée, puis essayer depuis un autre réseau (4G du téléphone). Si bloqué aussi → me le signaler, on corrigera `TRUSTED_PROXIES`.

---

## 7. Garder l'API éveillée (optionnel)

Render endort le service après 15 min sans trafic (réveil ~50 s).

1. https://uptimerobot.com → compte gratuit.
2. **New monitor** → HTTP(s) → URL `https://fety-api.onrender.com/api/events` → intervalle 5 min.

- [ ] Moniteur actif

---

## 8. Ménage

- [ ] GitLab → projet → **Settings → Repository → Protected branches** → `main` : **désactiver « Allowed to force push »**
- [ ] Mettre à jour le README (lien démo + comptes) — commit `docs: add live demo links`
- [ ] Me donner les URLs finales → carte portfolio Fety, puis projet P2 (Helpdesk)

---

## Mises à jour futures

- `git push` → Render redéploie si `api/**` change, Vercel si `front/**` change.
- Un redéploiement régénère les clés JWT : les JWT (15 min) expirent, mais le front se reconnecte seul via le refresh token en base. Les sessions survivent.
- E-mails : `MAILER_DSN=null://null` (non envoyés). Pour de vrais envois : DSN SMTP (Brevo, Resend…) dans les variables Render.
