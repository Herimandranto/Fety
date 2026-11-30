# Module 6 — Paiement : Stripe, webhooks idempotents et remboursements

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - isoler un prestataire de paiement derrière une **interface** et choisir l'implémentation par configuration (`PaymentGateway` + `#[AutowireLocator]`) ;
> - ouvrir une page de paiement **Stripe Checkout** et comprendre pourquoi on ne confirme *jamais* une commande sur la foi d'une redirection navigateur ;
> - recevoir un **webhook** signé, vérifier sa **signature HMAC** et répondre vite ;
> - rendre le traitement **idempotent** grâce à une **inbox** en base (`INSERT … ON CONFLICT DO NOTHING`) et à Messenger ;
> - gérer les cas tordus : notification en double, paiement après expiration, montant faux, deux pages payées pour une même commande ;
> - rembourser de façon sûre avec une **clé d'idempotence** ;
> - tester tout cela sans carte bancaire : avec le prestataire **fake** et avec **Stripe CLI** en mode test.
>
> **Prérequis** : Modules 2 et 5 (+ Tome 1, Module sur Messenger et les tests API). **Durée estimée** : 8 heures. **Commit de référence** : `a2e9b20`.

## 1. Pourquoi cette étape ?

Au Module 5, tu as construit la commande : le client choisit ses places, l'API les **bloque** pendant 15 minutes (`ORDER_HOLD_MINUTES=15`), et une tâche planifiée remet en vente les places des commandes non payées. Il manque l'essentiel : **encaisser l'argent**. Tant que la commande reste `pending`, aucun billet n'existe.

Le paiement est la partie la plus sensible d'une billetterie. Ici, une erreur ne se traduit pas par un bouton mal aligné : elle se traduit par **un client débité sans billet**, ou **un billet délivré sans argent encaissé**. Les deux finissent en litige, et le second en perte sèche pour l'organisateur.

### 1.1 La version naïve, et pourquoi elle est fausse

Voici ce qu'un développeur débutant écrit souvent :

```text
  Navigateur                    API Fety                     Stripe
      |  POST /checkout            |                            |
      |--------------------------->|  crée une session          |
      |                            |--------------------------->|
      |  <-- URL de la page Stripe |<---------------------------|
      |                                                         |
      |  le client tape sa carte sur la page Stripe ----------->|
      |                                                         |
      |  <-- redirection vers  /orders/42?payment=success ------|
      |                            |                            |
      |  GET /orders/42/confirm    |                            |
      |--------------------------->|  status = 'paid'  (!!!)    |
```

Trois problèmes graves :

1. **N'importe qui peut taper l'URL de succès** dans son navigateur. La redirection passe par le navigateur du client : elle est **falsifiable**. Confirmer sur cette base, c'est offrir des billets.
2. **Le client peut fermer l'onglet** juste après avoir payé (batterie vide, réseau 3G coupé à Antananarivo…). La redirection n'arrive jamais : il a payé, la commande expire, il n'a pas de billet.
3. **Certains moyens de paiement sont asynchrones** (prélèvement SEPA, par exemple) : le paiement n'est réellement confirmé que plus tard, quand le client n'est plus là.

La bonne réponse : la vérité vient du prestataire, **de serveur à serveur**, par un **webhook**.

### 1.2 Vocabulaire

- **Prestataire de paiement** (*payment provider*, *PSP*) : l'entreprise qui manipule les cartes bancaires à ta place (Stripe, PayPal, MVola côté Madagascar…). Tu ne vois jamais un numéro de carte : c'est une obligation légale (norme PCI-DSS) et une énorme simplification.
- **Page de paiement hébergée** (*hosted checkout*) : une page servie par le prestataire. Ton API demande « ouvre une page pour 50 € », reçoit une URL, et y envoie le client. Chez Stripe, c'est **Stripe Checkout** ; l'objet s'appelle une **Checkout Session** (identifiant `cs_…`).
- **PaymentIntent** (`pi_…`) : chez Stripe, l'objet qui représente l'argent effectivement prélevé. C'est lui qu'on rembourse.
- **Webhook** : une requête HTTP que le prestataire envoie **à ton serveur** quand quelque chose se produit (« la session cs_123 est payée »). C'est un appel entrant, comme si Stripe était un client de ton API.
- **Signature de webhook** : une empreinte cryptographique (HMAC) du corps de la requête, calculée avec un secret partagé entre Stripe et toi. Elle prouve que la requête vient bien de Stripe et n'a pas été modifiée.
- **Idempotence** : une opération est **idempotente** si l'exécuter une fois ou dix fois produit le même résultat. « Mettre la lumière sur ON » est idempotent ; « appuyer sur l'interrupteur » ne l'est pas.
- **At-least-once delivery** (livraison « au moins une fois ») : le prestataire garantit qu'il t'enverra chaque événement **au moins** une fois. Donc parfois deux, trois… S'il n'a pas reçu ta réponse 2xx (timeout, coupure réseau), il **réessaie**, pendant des heures, voire des jours.

> [!ANALOGIE]
> Le webhook, c'est le coup de fil de la banque au caissier : « le virement de Rakoto est bien arrivé ». La redirection navigateur, c'est Rakoto qui revient au guichet en disant « j'ai payé, je vous jure ». Un caissier sérieux attend le coup de fil. Et si la banque rappelle deux fois pour le même virement, il ne remet pas deux fois la marchandise : il a noté le numéro du virement dans son cahier (c'est l'**inbox**).

### 1.3 Ce qui peut mal tourner (et que Fety gère)

| Situation réelle | Risque naïf | Réponse de Fety |
|---|---|---|
| Stripe envoie deux fois le même événement | billets émis deux fois, e-mail en double | index unique `(provider, external_id)` → doublon ignoré, 200 |
| Le webhook arrive **après** l'expiration de la commande | places déjà revendues à un autre → survente | issue `LateRefunded` : remboursement automatique |
| Le client annule, mais avait déjà payé sur un autre onglet | argent gardé sans billet | `LateRefunded` |
| Montant reçu ≠ montant de la commande (bug, fraude) | commande confirmée pour 0,01 € | `MismatchRefunded` : jamais confirmée, remboursée |
| Le client rouvre la page de paiement et paie deux fois | double débit | `DuplicateRefunded` : la 2e est remboursée |
| Stripe est en panne au moment de rembourser | remboursement perdu | message Messenger réessayé, clé d'idempotence |
| Le worker plante au milieu du traitement | état incohérent | traitement rejouable, verrou sur la commande |
| L'organisateur annule tout l'événement | 3 000 remboursements dans une requête HTTP → timeout | message asynchrone `SettleCancelledEvent` |

Ce tableau est le cœur du module. Garde-le sous les yeux : chaque section construit une ligne.

### 1.4 L'architecture cible

```text
 +----------+  1. POST /api/orders/{id}/checkout   +-------------------+
 | Client   |------------------------------------->| StartCheckout     |
 | (front)  |<-------------------------------------| Processor         |
 +----------+  URL de paiement                     +---------+---------+
      |                                                      | PaymentGateways
      | 2. paie sur la page hébergée                         v  ->current()
      v                                            +-------------------+
 +----------+                                      | StripeGateway /   |
 | Stripe   |                                      | FakeGateway       |
 +----------+                                      +-------------------+
      | 3. POST /api/webhooks/stripe (signé)
      v
 +--------------------------+   4. INSERT ... ON CONFLICT DO NOTHING
 | PaymentWebhookController |----> PaymentInbox ----> table payment_events
 +--------------------------+         |   même transaction
      | 200 {"received":true}         +---> message ProcessPaymentEvent (table messenger)
      v
   Stripe arrête de réessayer
                                       5. worker Messenger
                                          ProcessPaymentEventHandler
                                              -> OrderLifecycle::confirmPayment()
                                                 (verrou FOR UPDATE sur la commande)
                                              -> PaymentOutcome (paid, late_refunded...)
                                              -> si besoin : message RefundPayment
```

Retiens les trois idées qui structurent tout :

1. **Une interface, deux implémentations** : Stripe (réel) et Fake (démo, sans compte). Le reste du code ne sait pas lequel tourne.
2. **Recevoir ≠ traiter** : le contrôleur de webhook *enregistre* et répond tout de suite ; le *traitement* se fait dans le worker.
3. **Toutes les décisions passent par `OrderLifecycle`**, sous verrou, comme au Module 5 pour l'annulation et l'expiration.

### 1.5 Ce que tu vas créer

Dans ton dépôt `D:\Projects\fety-tuto`, sur une branche dédiée :

```bash
cd D:/Projects/fety-tuto
git switch -c etape-6-paiement
```

Fichiers, dans l'ordre du module :

| Ordre | Fichier | Rôle |
|---|---|---|
| 1 | `api/.env`, `api/.env.test` | variables du paiement |
| 2 | `api/src/Payment/PaymentNotification.php` | « commande X payée N centimes », format neutre |
| 3 | `api/src/Payment/CheckoutRedirect.php` | réponse de `/checkout` |
| 4 | `api/src/Payment/InvalidWebhook.php` | exception « signature invalide » |
| 5 | `api/src/Payment/PaymentGateway.php` | l'interface |
| 6 | `api/src/Payment/PaymentGateways.php` | le *locator* |
| 7 | `api/src/Payment/Gateway/FakeGateway.php` | prestataire de démo |
| 8 | `api/src/Payment/Gateway/StripeGateway.php` | Stripe Checkout |
| 9 | `api/src/Enum/PaymentOutcome.php` | issues possibles |
| 10 | `api/src/Entity/PaymentEvent.php` + repository + migration | l'inbox |
| 11 | `api/src/Message/*.php` (4 messages) | travaux asynchrones |
| 12 | `api/src/Payment/PaymentInbox.php` | enregistrement atomique |
| 13 | `api/src/Controller/PaymentWebhookController.php` | point d'entrée des webhooks |
| 14 | `api/src/Checkout/OrderLifecycle.php` (modifié) | `confirmPayment()`, `refund()` |
| 15 | `api/src/MessageHandler/*.php` (4 handlers) | le travail du worker |
| 16 | `api/src/EventListener/PaymentFollowUpListener.php` | effets de bord des transitions |
| 17 | `api/src/State/Order/*Processor.php` (3) + `Order.php` | opérations API |
| 18 | `OrderVoter`, `security.yaml`, `messenger.yaml` | droits et routage |
| 19 | `api/tests/Api/Payment/PaymentTest.php` + `runWorker()` | tests |

Pour comparer à tout moment avec la référence :

```bash
cd D:/Projects/fety
git show a2e9b20 --stat
git diff a2e9b20~1 a2e9b20 -- api/src/Payment
```

Résultat attendu (début) :

```text
commit a2e9b2087e2205feb41e9b192350e57eb1a23f7e
    feat(api): payments with Stripe Checkout, idempotent webhooks and automatic refunds

 api/.env                                           |  11 +
 api/.env.test                                      |   4 +
 ...
 35 files changed, 1617 insertions(+), 31 deletions(-)
```

> [!NOTE]
> La bibliothèque `stripe/stripe-php` (`"^23.1"` dans `api/composer.json`) est installée depuis le Module 1. Si ton `fety-tuto` ne l'a pas, ajoute-la : `docker compose exec php composer require stripe/stripe-php` (depuis `api/`).

## 2. Configuration : un seul interrupteur, `PAYMENT_PROVIDER`

On commence par les variables d'environnement. Ouvre `api/.env` et ajoute à la fin :

```ini
###> payment ###
# "fake" (demo, no account needed) or "stripe" (test mode keys from dashboard.stripe.com)
PAYMENT_PROVIDER=fake
STRIPE_SECRET_KEY=
STRIPE_WEBHOOK_SECRET=
# Signs the fake provider's webhooks. Override in .env.local / prod.
FAKE_PAYMENT_SECRET=change-me-fake-payment-secret
# Front-end base URL (payment page return URLs)
FRONT_URL=http://localhost:5173
###< payment ###
```

Et dans `api/.env.test` :

```ini
PAYMENT_PROVIDER=fake
STRIPE_WEBHOOK_SECRET=whsec_test_secret
FAKE_PAYMENT_SECRET=fake_test_secret
```

Explications ligne par ligne :

- `PAYMENT_PROVIDER` choisit le prestataire des **nouvelles** commandes. Par défaut `fake` : le projet tourne sans compte Stripe, ce qui est parfait pour une démo de portfolio.
- `STRIPE_SECRET_KEY` (`sk_test_…`) authentifie ton serveur auprès de Stripe. **Secret** : jamais dans Git. Il va dans `api/.env.local` (ignoré par Git) ou dans les secrets de l'hébergeur (Module 11).
- `STRIPE_WEBHOOK_SECRET` (`whsec_…`) sert à vérifier les signatures des webhooks. Lui aussi est secret.
- `FAKE_PAYMENT_SECRET` joue le même rôle pour le prestataire fake : même en démo, on signe.
- `FRONT_URL` sert à fabriquer les URL de retour (`/orders/{id}?payment=success`).

Dans `.env.test`, on fixe des secrets connus : les tests vont **fabriquer eux-mêmes** des webhooks signés, comme Stripe le ferait. Ils doivent donc connaître le secret.

> [!ATTENTION]
> Une clé `sk_live_…` dans un dépôt Git public est trouvée par des robots en quelques minutes. Utilise **uniquement** des clés de test (`sk_test_…`) pendant tout le livre, et toujours dans `.env.local`.

## 3. Le langage commun : `PaymentNotification` et `CheckoutRedirect`

Avant d'écrire l'interface, on définit les deux objets qu'elle échange. Ce sont des **objets valeur** : `final readonly`, uniquement des propriétés publiques, aucune logique.

Crée `api/src/Payment/PaymentNotification.php` :

```php
<?php

declare(strict_types=1);

namespace App\Payment;

use Symfony\Component\Uid\Uuid;

/**
 * "Order X was paid N cents", as told by a provider, in a provider-neutral shape.
 */
final readonly class PaymentNotification
{
    public function __construct(
        public string $provider,
        /** Provider's event id: the same event delivered twice has the same id. */
        public string $eventId,
        public Uuid $orderId,
        /** What a refund needs (Stripe: the PaymentIntent id). */
        public string $paymentReference,
        public int $amountCents,
        public string $currency,
    ) {
    }
}
```

Chaque champ a une raison d'être :

- `eventId` est **la clé de l'idempotence**. Stripe garantit que le même événement renvoyé garde le même `evt_…`. C'est ce numéro qu'on notera dans le « cahier ».
- `orderId` dit quelle commande est concernée. On l'a nous-mêmes mis dans les métadonnées de la session Stripe.
- `paymentReference` est ce qu'il faudra donner pour rembourser (chez Stripe, le PaymentIntent `pi_…`).
- `amountCents` et `currency` permettent de **vérifier** que le client a payé le bon montant. On ne fait jamais confiance aveuglément.

Pourquoi un format « neutre » ? Parce que Stripe parle de `checkout.session.completed` avec des objets imbriqués, PayPal parlerait d'autre chose, et ton code métier ne doit connaître **aucun** de ces dialectes. Chaque passerelle traduit vers `PaymentNotification`, et le reste du système ne parle que ça. C'est le principe de la **couche anti-corruption** : une frontière qui empêche le vocabulaire d'un système externe de « contaminer » ton domaine.

Crée `api/src/Payment/CheckoutRedirect.php` :

```php
<?php

declare(strict_types=1);

namespace App\Payment;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Response of POST /api/orders/{id}/checkout: where to send the customer.
 */
final readonly class CheckoutRedirect
{
    public function __construct(
        #[Groups(['checkout:read'])]
        public string $provider,
        /** Provider-side id of the checkout page (Stripe: cs_...). */
        #[Groups(['checkout:read'])]
        public string $checkoutReference,
        #[Groups(['checkout:read'])]
        public string $url,
    ) {
    }
}
```

Les attributs `#[Groups]` serviront à API Platform pour sérialiser la réponse (rappel — Module 4 : un groupe de normalisation choisit les champs exposés).

Enfin, l'exception `api/src/Payment/InvalidWebhook.php` :

```php
<?php

declare(strict_types=1);

namespace App\Payment;

final class InvalidWebhook extends \RuntimeException
{
}
```

Une exception dédiée, même vide, a de la valeur : le contrôleur pourra l'attraper **elle seule** et la transformer en 400, sans avaler par erreur une autre erreur (une panne de base, par exemple, qui doit rester une 500).

## 4. L'interface `PaymentGateway`

Crée `api/src/Payment/PaymentGateway.php` :

```php
<?php

declare(strict_types=1);

namespace App\Payment;

use App\Entity\Order;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

/**
 * A payment provider (Stripe, the demo "fake" provider...).
 *
 * The customer pays on the provider's hosted page; the order is only marked
 * paid when the provider's SIGNED webhook says so — never on the strength of
 * a browser redirect, which anyone can forge.
 */
#[AutoconfigureTag]
interface PaymentGateway
{
    /** Hosted payment page for this order. */
    public function startCheckout(Order $order, string $successUrl, string $cancelUrl): CheckoutRedirect;

    /** Best effort: closes a checkout page that must no longer be paid (order expired/cancelled). */
    public function cancelCheckout(string $checkoutReference): void;

    /**
     * Gives the money back. $idempotencyKey makes retries safe: the provider
     * refunds once even if we call twice (worker crash, network timeout...).
     */
    public function refund(string $paymentReference, int $amountCents, string $idempotencyKey): void;

    /**
     * Verifies the signature and extracts the payment outcome.
     *
     * @return PaymentNotification|null null for event types we do not care about
     *
     * @throws InvalidWebhook when the request was not signed by the provider
     */
    public function parseWebhook(Request $request): ?PaymentNotification;
}
```

Quatre méthodes, quatre moments de la vie d'un paiement :

| Méthode | Quand | Exemple Stripe |
|---|---|---|
| `startCheckout()` | le client clique « Payer » | crée une Checkout Session |
| `cancelCheckout()` | la commande expire / est annulée | expire la session |
| `refund()` | on doit rendre l'argent | crée un Refund |
| `parseWebhook()` | le prestataire nous appelle | vérifie la signature, lit l'événement |

### 4.1 `#[AutoconfigureTag]` : le marquage automatique

Rappel du conteneur de services (Tome 1) : Symfony crée tes objets et leur injecte leurs dépendances. Un **tag** est une étiquette posée sur un service pour pouvoir retrouver « tous les services qui ont l'étiquette X ».

`#[AutoconfigureTag]` posé sur une **interface** dit : « toute classe qui implémente `PaymentGateway` reçoit automatiquement le tag `App\Payment\PaymentGateway` ». Tu n'as rien à écrire dans `services.yaml` : créer une classe `implements PaymentGateway` suffit pour qu'elle soit inscrite.

### 4.2 Le *locator* `PaymentGateways`

On veut pouvoir demander « la passerelle nommée `stripe` » ou « la passerelle courante ». Crée `api/src/Payment/PaymentGateways.php` :

```php
<?php

declare(strict_types=1);

namespace App\Payment;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Gateways by name ("stripe", "fake"). New checkouts use the one configured
 * in PAYMENT_PROVIDER; webhooks and refunds use the one that took the money.
 */
final readonly class PaymentGateways
{
    public function __construct(
        #[AutowireLocator(PaymentGateway::class)]
        private ContainerInterface $gateways,
        #[Autowire('%env(PAYMENT_PROVIDER)%')]
        private string $currentProvider,
    ) {
    }

    public function current(): PaymentGateway
    {
        return $this->get($this->currentProvider);
    }

    public function currentName(): string
    {
        return $this->currentProvider;
    }

    public function has(string $provider): bool
    {
        return $this->gateways->has($provider);
    }

    public function get(string $provider): PaymentGateway
    {
        $gateway = $this->gateways->get($provider);
        \assert($gateway instanceof PaymentGateway);

        return $gateway;
    }
}
```

Un **service locator** est un mini-conteneur qui ne contient que quelques services choisis, et qui ne les **instancie qu'à la demande**. `#[AutowireLocator(PaymentGateway::class)]` construit un locator avec tous les services portant le tag `App\Payment\PaymentGateway`. Les clés (`'stripe'`, `'fake'`) viennent de l'attribut `#[AsTaggedItem('stripe')]` que tu poseras sur chaque passerelle.

Pourquoi pas simplement injecter un tableau de toutes les passerelles (`#[AutowireIterator]`) ? Parce qu'un locator est **paresseux** : si `PAYMENT_PROVIDER=fake`, la classe `StripeGateway` n'est jamais construite. Rien n'est gaspillé, et une clé Stripe absente ne fait rien planter tant qu'on ne s'en sert pas.

Remarque la phrase clé du commentaire : *« webhooks and refunds use the one that took the money »*. C'est une subtilité professionnelle :

```text
 lundi   PAYMENT_PROVIDER=stripe   commande A payée par Stripe (pi_123)
 mardi   on passe à PAYMENT_PROVIDER=fake (démo)
 mercredi l'organisateur rembourse la commande A
          -> il faut rembourser via STRIPE (là où est l'argent),
             pas via la passerelle "courante".
```

C'est pourquoi la commande mémorise `paymentProvider`, et pourquoi le locator offre `get($nom)` en plus de `current()`.

> [!ASTUCE]
> Pour vérifier l'enregistrement : `docker compose exec php bin/console debug:container --tag=App\\Payment\\PaymentGateway` (depuis `api/`). Tu dois voir `FakeGateway` et `StripeGateway` (après la section 6).

## 5. Le prestataire de démo : `FakeGateway`

Avant Stripe, on écrit le faux. Pourquoi d'abord ? Parce qu'il te permet de tout faire tourner **sans compte**, et qu'il t'oblige à respecter le contrat de l'interface à 100 %. Un bon fake n'est pas un raccourci : il traverse **exactement** le même tuyau que Stripe (webhook signé → inbox → worker).

Crée `api/src/Payment/Gateway/FakeGateway.php` :

```php
<?php

declare(strict_types=1);

namespace App\Payment\Gateway;

use App\Entity\Order;
use App\Payment\CheckoutRedirect;
use App\Payment\InvalidWebhook;
use App\Payment\PaymentGateway;
use App\Payment\PaymentNotification;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Demo provider: no account, no card. The "payment page" is a page of the
 * front-end that calls POST /api/orders/{id}/fake-payment, which goes
 * through the exact same webhook pipeline as Stripe (signed notification →
 * inbox → async processing).
 *
 * Webhook body: {"id", "orderId", "paymentReference", "amountCents", "currency"},
 * header "Fake-Signature: <hex HMAC-SHA256 of the body with FAKE_PAYMENT_SECRET>".
 */
#[AsTaggedItem('fake')]
final readonly class FakeGateway implements PaymentGateway
{
    public function __construct(
        #[Autowire('%env(FRONT_URL)%')]
        private string $frontUrl,
        #[Autowire('%env(FAKE_PAYMENT_SECRET)%')]
        private string $secret,
        private LoggerInterface $logger,
    ) {
    }

    public function startCheckout(Order $order, string $successUrl, string $cancelUrl): CheckoutRedirect
    {
        $reference = 'fake_cs_'.bin2hex(random_bytes(8));

        return new CheckoutRedirect('fake', $reference, \sprintf(
            '%s/fake-checkout/%s?order=%s',
            rtrim($this->frontUrl, '/'),
            $reference,
            $order->getId(),
        ));
    }

    public function cancelCheckout(string $checkoutReference): void
    {
    }

    public function refund(string $paymentReference, int $amountCents, string $idempotencyKey): void
    {
        $this->logger->info('[fake] refunded {amount} cents of {payment}', ['amount' => $amountCents, 'payment' => $paymentReference]);
    }

    // ... parseWebhook() et sign(), ci-dessous
}
```

- `startCheckout()` invente une référence `fake_cs_…` et renvoie une URL vers une page **du front** (`/fake-checkout/…`, construite au Module 10). Cette page affiche un bouton « Payer » qui appelle `POST /api/orders/{id}/fake-payment`.
- `cancelCheckout()` ne fait rien : il n'y a pas de vraie page à fermer.
- `refund()` se contente d'écrire dans les logs. Tu verras la ligne `[fake] refunded 5000 cents of fake_pi_…` dans `var/log/dev.log`.

### 5.1 Vérifier une signature HMAC

La partie intéressante est `parseWebhook()` :

```php
    public function parseWebhook(Request $request): PaymentNotification
    {
        $body = $request->getContent();
        if (!hash_equals($this->sign($body), (string) $request->headers->get('Fake-Signature'))) {
            throw new InvalidWebhook('Invalid fake webhook signature.');
        }

        try {
            /** @var array{id?: mixed, orderId?: mixed, paymentReference?: mixed, amountCents?: mixed, currency?: mixed} $data */
            $data = json_decode($body, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidWebhook('Malformed fake webhook.', previous: $e);
        }

        if (!\is_string($data['id'] ?? null) || !\is_string($data['orderId'] ?? null) || !Uuid::isValid($data['orderId'])
            || !\is_string($data['paymentReference'] ?? null) || !\is_int($data['amountCents'] ?? null) || !\is_string($data['currency'] ?? null)) {
            throw new InvalidWebhook('Incomplete fake webhook.');
        }

        return new PaymentNotification('fake', $data['id'], Uuid::fromString($data['orderId']), $data['paymentReference'], $data['amountCents'], $data['currency']);
    }

    /** Builds a signed webhook request body + signature, as the provider would. */
    public function sign(string $body): string
    {
        return hash_hmac('sha256', $body, $this->secret);
    }
```

Un **HMAC** (*Hash-based Message Authentication Code*) est une empreinte calculée à partir de deux ingrédients : le message et un secret. `hash_hmac('sha256', $body, $secret)` donne 64 caractères hexadécimaux. Propriétés :

- sans le secret, impossible de fabriquer la bonne empreinte ;
- changer **un seul octet** du corps change complètement l'empreinte.

Donc si l'empreinte reçue correspond à celle qu'on recalcule, on sait que l'expéditeur connaissait le secret **et** que le corps n'a pas été modifié en route.

Trois détails de pro :

1. **`hash_equals()` et pas `===`**. Une comparaison `===` s'arrête au premier caractère différent : elle répond un tout petit peu plus vite quand le début est faux. En mesurant ces temps sur des milliers d'essais, un attaquant peut deviner l'empreinte caractère par caractère. C'est une **attaque temporelle** (*timing attack*). `hash_equals()` compare en temps constant.
2. **On vérifie la signature AVANT de décoder le JSON.** On ne travaille jamais sur des données non authentifiées.
3. **Validation stricte des types** (`is_string`, `is_int`, `Uuid::isValid`). Même signé, un message mal formé est rejeté : la signature prouve l'origine, pas l'absence de bug.

Note le petit écart avec l'interface : `parseWebhook()` retourne ici `PaymentNotification` (jamais `null`) alors que l'interface dit `?PaymentNotification`. C'est permis en PHP : une classe peut **resserrer** un type de retour (covariance). Le fake n'envoie que des paiements, il n'a pas d'événement « sans intérêt » à ignorer.

> [!DANS-LE-CODE]
> La méthode `sign()` est publique pour une raison : les tests (`PaymentTest::postFake()`) récupèrent le service `FakeGateway` et l'utilisent pour signer leurs faux webhooks. Le code de production et les tests calculent la signature exactement de la même manière.

## 6. Stripe Checkout : `StripeGateway`

Crée `api/src/Payment/Gateway/StripeGateway.php`. On le lit en quatre morceaux.

### 6.1 Construction paresseuse du client

```php
<?php

declare(strict_types=1);

namespace App\Payment\Gateway;

use App\Entity\Order;
use App\Payment\CheckoutRedirect;
use App\Payment\InvalidWebhook;
use App\Payment\PaymentGateway;
use App\Payment\PaymentNotification;
use Psr\Clock\ClockInterface;
use Stripe\Checkout\Session;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\StripeClient;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Stripe Checkout (hosted payment page). Test mode keys: card 4242 4242 4242 4242.
 *
 * Local webhooks: stripe listen --forward-to localhost:8000/api/webhooks/stripe
 */
#[AsTaggedItem('stripe')]
final class StripeGateway implements PaymentGateway
{
    /** Stripe refuses a checkout session living less than 30 minutes. */
    private const int MIN_SESSION_MINUTES = 31;

    private ?StripeClient $client = null;

    public function __construct(
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        private readonly string $secretKey,
        #[Autowire('%env(STRIPE_WEBHOOK_SECRET)%')]
        private readonly string $webhookSecret,
        private readonly ClockInterface $clock,
    ) {
    }

    // ...

    private function client(): StripeClient
    {
        if ('' === $this->secretKey) {
            throw new \LogicException('STRIPE_SECRET_KEY is not configured.');
        }

        return $this->client ??= new StripeClient($this->secretKey);
    }
}
```

La classe n'est **pas** `readonly` : la propriété `$client` est remplie au premier usage (`??=`, « affecte si null »). C'est une **initialisation paresseuse** : tant qu'on n'appelle pas Stripe, aucun objet n'est créé, et une clé vide ne provoque une erreur claire qu'au moment où on en a vraiment besoin.

`ClockInterface` (PSR-20) remplace `new \DateTimeImmutable()` : en test, on peut injecter une horloge figée (rappel — Module 5, expiration des commandes).

### 6.2 Ouvrir la page de paiement

```php
    public function startCheckout(Order $order, string $successUrl, string $cancelUrl): CheckoutRedirect
    {
        $orderId = $order->getId()->toRfc4122();
        $description = implode(', ', array_map(
            static fn ($item): string => $item->getQuantity().' × '.$item->getLabel(),
            $order->getItems()->toArray(),
        ));

        // The session outlives our 15 min hold: when the order expires first,
        // the session is expired too (CancelCheckoutSession) and a payment that
        // still slips through is refunded automatically.
        $expiresAt = max($order->getExpiresAt(), $this->clock->now()->modify('+'.self::MIN_SESSION_MINUTES.' minutes'));

        $session = $this->client()->checkout->sessions->create([
            'mode' => 'payment',
            'client_reference_id' => $orderId,
            'metadata' => ['order_id' => $orderId, 'reference' => $order->getReference()],
            'payment_intent_data' => ['metadata' => ['order_id' => $orderId]],
            'customer_email' => $order->getCustomer()->getEmail(),
            // One line with the final amount: the promo discount is already applied.
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($order->getCurrency()),
                    'unit_amount' => $order->getTotalCents(),
                    'product_data' => [
                        'name' => \sprintf('%s — commande %s', $order->getEvent()->getTitle(), $order->getReference()),
                        'description' => $description,
                    ],
                ],
            ]],
            'expires_at' => $expiresAt->getTimestamp(),
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ], ['idempotency_key' => 'checkout-'.$orderId.'-'.$order->getExpiresAt()->getTimestamp()]);

        return new CheckoutRedirect('stripe', $session->id, (string) $session->url);
    }
```

Les points importants, un par un :

**`metadata.order_id`** : c'est **toi** qui glisses l'identifiant de commande dans la session. Stripe te le rendra tel quel dans le webhook. C'est ainsi que tu sauras quelle commande a été payée. On le met aussi sur le PaymentIntent (`payment_intent_data.metadata`) pour le retrouver dans le tableau de bord Stripe.

**Une seule ligne au montant final.** Plutôt que de recréer chaque type de billet chez Stripe puis d'appliquer le code promo côté Stripe, on envoie **un seul article** dont le prix est `getTotalCents()`, remise déjà déduite. La source de vérité du prix reste **ta** base. La description liste quand même les billets (`2 × Fosse, 1 × VIP`) pour que le client s'y retrouve.

**`expires_at` et le piège des 30 minutes.** C'est un piège réel rencontré pendant la construction : Stripe **refuse** une session qui expire dans moins de 30 minutes. Or la commande Fety ne bloque les places que 15 minutes. Si on envoyait `expires_at = expiresAt de la commande`, Stripe répondrait par une erreur. D'où `MIN_SESSION_MINUTES = 31` (une minute de marge) et le `max()`.

Conséquence : la page Stripe peut rester ouverte **plus longtemps** que la réservation. Le client pourrait payer à la minute 20, alors que la commande a expiré à la minute 15 et que ses places sont peut-être revendues. Le commentaire annonce les deux parades, que tu construiras plus loin :

1. quand la commande expire, on demande à Stripe de fermer la session (`CancelCheckoutSession`) ;
2. si un paiement passe malgré tout, il est **remboursé automatiquement** (`LateRefunded`).

C'est une leçon d'architecture : quand tu ne peux pas empêcher une situation, tu la **détectes et compenses**.

**`idempotency_key`** : c'est la première rencontre avec la notion côté Stripe. Toutes les requêtes `POST` de l'API Stripe acceptent un en-tête `Idempotency-Key`. Si Stripe reçoit deux fois la même clé (par exemple parce que ta première requête a expiré côté réseau et que tu as réessayé), il **ne crée pas** une deuxième session : il renvoie la réponse de la première. Ici la clé combine l'id de commande et son heure d'expiration : deux appels rapprochés pour la même commande ne créent qu'une session.

```text
 API Fety                          Stripe
    | POST /v1/checkout/sessions      |
    | Idempotency-Key: checkout-42-.. |
    |-------------------------------->|  crée cs_A
    |      (timeout réseau !)         |
    |   X <---------------------------|  réponse perdue
    |                                 |
    | même requête, même clé          |
    |-------------------------------->|  "déjà vu" -> renvoie cs_A
    |<--------------------------------|  (pas de cs_B)
```

> [!NOTE]
> Stripe conserve les clés d'idempotence au moins 24 heures. Passé ce délai, la même clé créerait un nouvel objet. Pour un checkout, ce n'est pas un problème.

### 6.3 Fermer une page et rembourser

```php
    public function cancelCheckout(string $checkoutReference): void
    {
        $session = $this->client()->checkout->sessions->retrieve($checkoutReference);
        if (Session::STATUS_OPEN === $session->status) {
            $this->client()->checkout->sessions->expire($checkoutReference);
        }
    }

    public function refund(string $paymentReference, int $amountCents, string $idempotencyKey): void
    {
        $this->client()->refunds->create(
            ['payment_intent' => $paymentReference, 'amount' => $amountCents],
            ['idempotency_key' => $idempotencyKey],
        );
    }
```

`cancelCheckout()` vérifie d'abord le statut : on ne peut expirer qu'une session `open`. Si elle est déjà `complete` (payée) ou `expired`, Stripe renverrait une erreur. C'est un « meilleur effort » (*best effort*), comme le dit l'interface : si la fermeture rate, le filet de sécurité (`LateRefunded`) prendra le relais.

`refund()` transmet la clé d'idempotence fournie par l'appelant. On verra qu'elle vaut `'refund-'.$paymentReference` : **un paiement ne peut être remboursé qu'une fois**, quel que soit le nombre de tentatives.

### 6.4 Lire un webhook Stripe

```php
    public function parseWebhook(Request $request): ?PaymentNotification
    {
        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->headers->get('Stripe-Signature'),
                $this->webhookSecret,
            );
        } catch (SignatureVerificationException|UnexpectedValueException $e) {
            throw new InvalidWebhook('Invalid Stripe webhook: '.$e->getMessage(), previous: $e);
        }

        // "completed" with payment_status "paid" for cards; async methods
        // (SEPA...) complete unpaid and confirm later with async_payment_succeeded.
        if (!\in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return null;
        }

        /** @var Session $session */
        $session = $event->data->object;
        $orderId = $session->metadata['order_id'] ?? null;
        if ('paid' !== $session->payment_status || !\is_string($orderId) || !Uuid::isValid($orderId)) {
            return null;
        }

        $paymentIntent = $session->payment_intent;

        return new PaymentNotification(
            provider: 'stripe',
            eventId: $event->id,
            orderId: Uuid::fromString($orderId),
            paymentReference: \is_string($paymentIntent) ? $paymentIntent : (string) $paymentIntent?->id,
            amountCents: (int) $session->amount_total,
            currency: strtoupper((string) $session->currency),
        );
    }
```

`Webhook::constructEvent()` fait trois choses à ta place :

1. lit l'en-tête `Stripe-Signature`, de la forme `t=1764000000,v1=5257a869e7…` ;
2. recalcule `HMAC-SHA256(secret, "t" + "." + corps)` et le compare en temps constant à `v1` ;
3. vérifie que le timestamp `t` n'est pas trop vieux (5 minutes de tolérance par défaut).

Le point 3 protège contre les **attaques par rejeu** (*replay attacks*) : quelqu'un qui aurait intercepté un vrai webhook signé ne peut pas le renvoyer une semaine plus tard, car le timestamp fait partie de ce qui est signé.

Ensuite, on **filtre** :

- Seuls deux types d'événements nous intéressent. Stripe peut en envoyer des dizaines (`customer.created`, `charge.succeeded`…), selon ce que tu as coché dans le tableau de bord. Pour les autres, on renvoie `null` : « reçu, rien à faire ».
- `payment_status` doit valoir `'paid'`. Avec un prélèvement SEPA, la session est `completed` mais `unpaid` : l'argent n'est pas encore là. La confirmation arrivera plus tard sous la forme `checkout.session.async_payment_succeeded`.
- `metadata.order_id` doit être un UUID valide. Une session créée à la main dans le tableau de bord n'en a pas : on l'ignore.

Enfin, `payment_intent` peut être soit une chaîne (`"pi_123"`), soit un objet si on a demandé à Stripe de le « déplier » (*expand*). Le code gère les deux cas. Les montants Stripe sont déjà en centimes (`amount_total`), et la devise est en minuscules (`"eur"`) : on la passe en majuscules pour la comparer à celle de la commande (`EUR`).

> [!ATTENTION]
> **Le corps brut, octet pour octet.** La signature est calculée sur le texte exact envoyé par Stripe. Si un composant décode le JSON puis le ré-encode (espaces, ordre des clés, échappement de `/`…), la signature ne correspond plus. C'est pourquoi on utilise `$request->getContent()` et un contrôleur Symfony classique, pas une opération API Platform (qui désérialiserait le corps). Si tu vois `No signatures found matching the expected signature for payload`, c'est presque toujours ce problème… ou un mauvais `STRIPE_WEBHOOK_SECRET`.

### 6.5 Point de contrôle

```bash
cd D:/Projects/fety-tuto/api
docker compose exec php bin/console debug:container PaymentGateways
docker compose exec php vendor/bin/phpstan analyse src/Payment
```

Résultat attendu (extrait) :

```text
 Information for Service "App\Payment\PaymentGateways"
 ...
 [OK] No errors
```

## 7. L'inbox : `PaymentOutcome` et `PaymentEvent`

On arrive au cœur du module : l'**idempotence des webhooks**.

### 7.1 Le problème : « au moins une fois »

Stripe considère qu'un webhook est livré quand ton serveur répond **2xx en quelques secondes**. Sinon, il réessaie, avec un délai croissant, pendant jusqu'à trois jours. Plusieurs scénarios mènent à un doublon :

```text
 Scénario A : réponse perdue
 Stripe                       API Fety
   | evt_1 (session payée)       |
   |---------------------------->|  traite : commande payée, billets émis
   |          200                |
   |   X <-----------------------|  la réponse se perd (réseau)
   |                             |
   |  ... 1 minute plus tard ... |
   | evt_1 (le même !)           |
   |---------------------------->|  ??? re-traiter = billets en double
```

```text
 Scénario B : traitement trop lent
 Stripe                       API Fety
   | evt_1                       |
   |---------------------------->|  génère PDF, envoie e-mail... 12 s
   |  (Stripe abandonne l'attente)
   | evt_1 (retry)               |
   |---------------------------->|  2e traitement EN PARALLÈLE du 1er
```

Le scénario B montre pourquoi le webhook doit répondre **vite** : plus tu travailles dans la requête, plus tu provoques toi-même des renvois. Et il montre que deux livraisons du même événement peuvent être traitées **en même temps**.

Il faut donc deux garanties :

1. **Dédoublonnage** : le même `evt_…` ne déclenche le traitement qu'une fois.
2. **Réponse rapide** : on enregistre, on répond, on traite ensuite.

La solution porte un nom : le **pattern Inbox** (boîte de réception). Chaque message entrant est d'abord **inscrit** dans une table avec une contrainte d'unicité sur son identifiant externe. L'inscription d'un doublon ne fait rien. Le traitement lit ensuite la table.

> [!NOTE]
> Son cousin, le **pattern Outbox**, résout le problème inverse : publier un message *sortant* de façon atomique avec une écriture en base. Fety obtient les deux avec un seul outil : le transport Messenger Doctrine, qui est une table de la même base. On en reparle en 8.2 (« inbox/outbox-lite »).

### 7.2 Les issues possibles : `PaymentOutcome`

Avant la table, on définit ce que le traitement peut conclure. Crée `api/src/Enum/PaymentOutcome.php` :

```php
<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * What processing a payment notification led to (kept on PaymentEvent for audit).
 */
enum PaymentOutcome: string
{
    case Paid = 'paid';
    /** Same payment notified again (provider retry): nothing to do. */
    case AlreadyPaid = 'already_paid';
    /** Paid after the hold ended (order expired or cancelled): money given back. */
    case LateRefunded = 'late_refunded';
    /** Amount or currency differ from the order: never confirm, give the money back. */
    case MismatchRefunded = 'mismatch_refunded';
    /** A second checkout page of an already paid order was paid too. */
    case DuplicateRefunded = 'duplicate_refunded';
    case UnknownOrder = 'unknown_order';

    public function needsRefund(): bool
    {
        return \in_array($this, [self::LateRefunded, self::MismatchRefunded, self::DuplicateRefunded], true);
    }
}
```

Une **enum adossée** (*backed enum*, rappel — Module 2) : chaque cas a une valeur texte stockée en base. Six issues, dont trois exigent un remboursement. La méthode `needsRefund()` met cette règle **à un seul endroit**. Si demain tu ajoutes un cas `FraudRefunded`, tu modifies une ligne, pas dix `if`.

Pourquoi garder l'issue en base ? Pour l'**audit**. Le jour où un client écrit « j'ai été débité et je n'ai rien reçu », le support tape une requête SQL et voit immédiatement `late_refunded` avec la date : « vous avez payé 4 minutes après l'expiration de votre réservation, vous avez été remboursé le… ».

### 7.3 L'entité `PaymentEvent`

Crée `api/src/Entity/PaymentEvent.php` :

```php
<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\PaymentOutcome;
use App\Payment\PaymentNotification;
use App\Repository\PaymentEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Inbox of payment notifications (webhooks). One row per provider event:
 * the unique (provider, external_id) index is what makes webhook handling
 * idempotent — providers deliver "at least once", often twice.
 *
 * Rows are inserted by PaymentInbox (INSERT … ON CONFLICT DO NOTHING) and
 * processed asynchronously by ProcessPaymentEventHandler.
 */
#[ORM\Entity(repositoryClass: PaymentEventRepository::class)]
#[ORM\Table(name: 'payment_events')]
#[ORM\UniqueConstraint(name: 'uniq_payment_event_provider_external', columns: ['provider', 'external_id'])]
class PaymentEvent
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 20)]
    private string $provider;

    #[ORM\Column(length: 255)]
    private string $externalId;

    /** Not a foreign key: a webhook may name an order we do not know. */
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $orderId;

    #[ORM\Column(length: 255)]
    private string $paymentReference;

    #[ORM\Column]
    private int $amountCents;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $receivedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $processedAt = null;

    #[ORM\Column(length: 30, nullable: true, enumType: PaymentOutcome::class)]
    private ?PaymentOutcome $outcome = null;

    /**
     * Rows are normally inserted by PaymentInbox (SQL with ON CONFLICT); this
     * constructor mirrors it for code that needs the entity directly.
     */
    public function __construct(PaymentNotification $notification, \DateTimeImmutable $receivedAt)
    {
        $this->id = Uuid::v7();
        $this->provider = $notification->provider;
        $this->externalId = $notification->eventId;
        $this->orderId = $notification->orderId;
        $this->paymentReference = $notification->paymentReference;
        $this->amountCents = $notification->amountCents;
        $this->currency = $notification->currency;
        $this->receivedAt = $receivedAt;
    }

    // ... getters : getId(), getProvider(), getExternalId(), getOrderId(),
    //     getPaymentReference(), getAmountCents(), getCurrency(), getReceivedAt(),
    //     getOutcome()

    public function isProcessed(): bool
    {
        return null !== $this->processedAt;
    }

    public function markProcessed(PaymentOutcome $outcome, \DateTimeImmutable $at): void
    {
        $this->outcome = $outcome;
        $this->processedAt = $at;
    }
}
```

Quatre décisions à comprendre :

1. **L'index unique composite `(provider, external_id)`.** C'est *la* ligne qui rend tout idempotent. Composite, parce que deux prestataires pourraient produire le même identifiant : `evt_1` chez Stripe et `evt_1` chez un autre sont deux événements différents.
2. **`orderId` n'est pas une clé étrangère.** Contre-intuitif, mais volontaire : un webhook peut mentionner une commande qu'on ne connaît pas (session créée par un autre environnement qui partage le compte Stripe de test, données de démo réinitialisées…). On veut **quand même** garder la trace de la notification, avec l'issue `unknown_order`. Une clé étrangère ferait échouer l'insertion.
3. **`processedAt` nullable.** Une ligne avec `processed_at IS NULL` est « reçue mais pas encore traitée ». C'est l'état de la boîte de réception.
4. **Les données du paiement sont copiées** (montant, devise, référence) : la ligne se suffit à elle-même. Le worker n'a pas besoin de rappeler Stripe pour savoir quoi faire.

Le repository est minimal, `api/src/Repository/PaymentEventRepository.php` :

```php
<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PaymentEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PaymentEvent>
 */
class PaymentEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentEvent::class);
    }
}
```

### 7.4 La migration

Génère-la :

```bash
cd D:/Projects/fety-tuto/api
docker compose exec php bin/console doctrine:migrations:diff
```

Résultat attendu :

```text
 Generated new migration class to "/app/migrations/Version2026....php"
```

Compare son contenu avec celle du dépôt de référence, `api/migrations/Version20261125135615.php` :

```php
    public function getDescription(): string
    {
        return 'Payment notifications inbox (idempotent webhooks).';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE payment_events (id UUID NOT NULL, provider VARCHAR(20) NOT NULL, external_id VARCHAR(255) NOT NULL, order_id UUID NOT NULL, payment_reference VARCHAR(255) NOT NULL, amount_cents INT NOT NULL, currency VARCHAR(3) NOT NULL, received_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, processed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, outcome VARCHAR(30) DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_payment_event_provider_external ON payment_events (provider, external_id)');
    }
```

Remplis `getDescription()` (c'est ce qu'affiche `doctrine:migrations:list`), puis applique :

```bash
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
```

Vérifie l'index :

```bash
docker compose exec database psql -U app -d fety -c "\d payment_events"
```

Résultat attendu (fin) :

```text
Indexes:
    "payment_events_pkey" PRIMARY KEY, btree (id)
    "uniq_payment_event_provider_external" UNIQUE, btree (provider, external_id)
```

> [!NOTE]
> Les colonnes `orders.payment_provider`, `orders.payment_reference` (index unique) et les méthodes `Order::markPaid()`, `setPaymentReference()`, `getPaymentProvider()` existent depuis le Module 2. Si ton `fety-tuto` ne les a pas, reprends-les depuis `api/src/Entity/Order.php`.

## 8. Recevoir : `PaymentInbox` et le contrôleur de webhook

### 8.1 Les messages Messenger

Rappel — Module 5 : un **message** Messenger est un petit objet qui décrit un travail à faire ; un **handler** le traite ; un **transport** asynchrone le stocke en attendant qu'un **worker** (`messenger:consume`) le consomme. Chez Fety, le transport `async` est une table PostgreSQL (`MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0`).

Crée les quatre messages du module dans `api/src/Message/`.

`ProcessPaymentEvent.php` :

```php
<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/** Apply a recorded payment notification (App\Entity\PaymentEvent) to its order. */
final readonly class ProcessPaymentEvent
{
    public function __construct(
        public Uuid $paymentEventId,
    ) {
    }
}
```

`RefundPayment.php` :

```php
<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Give money back through the provider. Async and retried: the provider may
 * be down; the idempotency key guarantees a single refund anyway.
 */
final readonly class RefundPayment
{
    public function __construct(
        public string $provider,
        public string $paymentReference,
        public int $amountCents,
        public string $idempotencyKey,
    ) {
    }
}
```

`CancelCheckoutSession.php` :

```php
<?php

declare(strict_types=1);

namespace App\Message;

/** Close the provider's payment page of an order that can no longer be paid. */
final readonly class CancelCheckoutSession
{
    public function __construct(
        public string $provider,
        public string $checkoutReference,
    ) {
    }
}
```

`SettleCancelledEvent.php` :

```php
<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/**
 * An event was cancelled: refund its paid orders, cancel its pending ones.
 * Can be thousands of orders → never in the organizer's HTTP request.
 */
final readonly class SettleCancelledEvent
{
    public function __construct(
        public Uuid $eventId,
    ) {
    }
}
```

Règle d'or des messages : **on transporte des identifiants, pas des entités**. `ProcessPaymentEvent` porte l'id de la ligne d'inbox, pas l'objet `PaymentEvent`. Le handler relira l'état **frais** en base au moment du traitement, qui peut avoir lieu quelques millisecondes ou plusieurs heures (après une panne) plus tard.

Route-les vers le transport `async` dans `api/config/packages/messenger.yaml` :

```yaml
        routing:
            Symfony\Component\Mailer\Messenger\SendEmailMessage: async
            App\Message\ProcessPaymentEvent: async
            App\Message\RefundPayment: async
            App\Message\CancelCheckoutSession: async
            App\Message\SettleCancelledEvent: async
```

Ce transport a une **stratégie de réessai** (déjà en place depuis le Module 5) : `max_retries: 3`, `delay: 1000`, `multiplier: 3`, soit des tentatives après 1 s, 3 s puis 9 s ; ensuite le message part dans le transport `failed`, pour qu'un humain s'en occupe (`messenger:failed:show`).

### 8.2 `PaymentInbox` : enregistrer et mettre en file, atomiquement

Crée `api/src/Payment/PaymentInbox.php` :

```php
<?php

declare(strict_types=1);

namespace App\Payment;

use App\Message\ProcessPaymentEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Records a payment notification and queues its processing — atomically.
 *
 * The insert and the queued message share ONE transaction (the async
 * transport is a table of the same database): either both exist or neither,
 * so a notification can never be recorded and then forgotten.
 *
 * The webhook endpoint answers as soon as this returns: providers want a
 * fast 2xx, the real work happens in the worker.
 */
final readonly class PaymentInbox
{
    public function __construct(
        private Connection $connection,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool false when this event was already received (duplicate delivery)
     */
    public function receive(PaymentNotification $notification): bool
    {
        return $this->connection->transactional(function (Connection $connection) use ($notification): bool {
            $id = Uuid::v7();

            // ON CONFLICT: a duplicate is not an error, and unlike catching a
            // unique violation it leaves the transaction (and the ORM) usable.
            $inserted = $connection->executeStatement(
                'INSERT INTO payment_events (id, provider, external_id, order_id, payment_reference, amount_cents, currency, received_at)
                 VALUES (:id, :provider, :externalId, :orderId, :paymentReference, :amountCents, :currency, :receivedAt)
                 ON CONFLICT (provider, external_id) DO NOTHING',
                [
                    'id' => $id,
                    'provider' => $notification->provider,
                    'externalId' => $notification->eventId,
                    'orderId' => $notification->orderId,
                    'paymentReference' => $notification->paymentReference,
                    'amountCents' => $notification->amountCents,
                    'currency' => $notification->currency,
                    'receivedAt' => $this->clock->now(),
                ],
                [
                    'id' => UuidType::NAME,
                    'orderId' => UuidType::NAME,
                    'receivedAt' => Types::DATETIME_IMMUTABLE,
                ],
            );

            if (0 === $inserted) {
                return false;
            }

            $this->bus->dispatch(new ProcessPaymentEvent($id));

            return true;
        });
    }
}
```

Ces quelques lignes concentrent trois idées essentielles.

**Idée 1 : `ON CONFLICT DO NOTHING`.** C'est une clause PostgreSQL : « si cette insertion viole la contrainte d'unicité sur `(provider, external_id)`, ne fais rien, sans erreur ». `executeStatement()` renvoie le nombre de lignes insérées : `1` pour un nouvel événement, `0` pour un doublon. Et c'est sûr même en concurrence : si deux livraisons du même `evt_1` arrivent à la même milliseconde, PostgreSQL garantit qu'**une seule** insertion réussit (la seconde attend la fin de la transaction de la première, puis constate le conflit).

Pourquoi ne pas faire plus simplement « `SELECT` pour voir s'il existe, puis `INSERT` » ? Parce que c'est une **course** classique, dite *check-then-act* (vérifier puis agir) :

```text
  Livraison 1                         Livraison 2
  SELECT ... evt_1 -> aucun
                                      SELECT ... evt_1 -> aucun
  INSERT evt_1  OK
                                      INSERT evt_1  OK ?! (sans index)
                                        ou erreur 23505 (avec index)
```

Et pourquoi ne pas laisser l'insertion échouer puis attraper l'exception `UniqueConstraintViolationException` ? Le commentaire du code l'explique : une erreur SQL à l'intérieur d'une transaction PostgreSQL **empoisonne** cette transaction (toute requête suivante répond `current transaction is aborted`), et l'EntityManager de Doctrine se **ferme** après une exception pendant un flush (piège déjà rencontré au Module 5 avec `wrapInTransaction`). `ON CONFLICT` évite l'erreur au lieu de la rattraper.

> [!ATTENTION]
> Si tu vois `SQLSTATE[23505]: Unique violation ... uniq_payment_event_provider_external`, c'est qu'un code insère dans `payment_events` **sans** `ON CONFLICT` (par exemple avec `persist()` + `flush()` de l'entité). Passe par `PaymentInbox::receive()`.

**Idée 2 : l'insertion et le message dans la même transaction.** `transactional()` (de DBAL) ouvre une transaction, exécute la fonction, puis fait `COMMIT` (ou `ROLLBACK` si une exception sort). Or le transport Messenger `async` est une **table de la même base** : `dispatch()` fait un `INSERT INTO messenger_messages`, qui participe à la même transaction.

Résultat : soit la ligne d'inbox **et** le message existent, soit **aucun** des deux. Imagine l'inverse : on insère l'inbox, on commit, puis le serveur plante avant le `dispatch()`. La notification est enregistrée (donc toute nouvelle livraison sera vue comme un doublon !) mais personne ne la traitera jamais. Le client a payé, la commande expire. C'est exactement le genre de bug qui n'arrive qu'une fois sur 100 000, en production, un samedi soir.

C'est ce qu'on appelle ici « **inbox/outbox-lite** » : on a l'inbox (dédoublonnage des entrées) et l'effet d'une outbox (publication atomique du message) sans infrastructure supplémentaire, parce que la file de messages vit dans PostgreSQL. Avec RabbitMQ, il faudrait une vraie table outbox et un relais.

**Idée 3 : une requête SQL directe plutôt que l'ORM.** Doctrine ORM ne sait pas écrire `ON CONFLICT`. On utilise donc la `Connection` DBAL. Le troisième tableau d'`executeStatement()` donne les **types** des paramètres : DBAL saura convertir un objet `Uuid` et un `DateTimeImmutable` en valeurs SQL. Le constructeur de l'entité `PaymentEvent` reste disponible, mais ce n'est pas le chemin normal.

### 8.3 Le contrôleur de webhook

Crée `api/src/Controller/PaymentWebhookController.php` :

```php
<?php

declare(strict_types=1);

namespace App\Controller;

use App\Payment\InvalidWebhook;
use App\Payment\PaymentGateways;
use App\Payment\PaymentInbox;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Server-to-server notifications from payment providers.
 *
 * Plain controller rather than an API Platform operation: the signature is
 * computed on the RAW body, which must reach the verifier byte for byte.
 * Public route (no JWT): authenticity comes from the signature.
 */
final class PaymentWebhookController extends AbstractController
{
    #[Route('/api/webhooks/{provider}', name: 'api_payment_webhook', requirements: ['provider' => '[a-z]+'], methods: ['POST'])]
    public function __invoke(string $provider, Request $request, PaymentGateways $gateways, PaymentInbox $inbox, LoggerInterface $logger): JsonResponse
    {
        if (!$gateways->has($provider)) {
            throw new NotFoundHttpException();
        }

        try {
            $notification = $gateways->get($provider)->parseWebhook($request);
        } catch (InvalidWebhook $e) {
            $logger->warning('Rejected {provider} webhook: {reason}', ['provider' => $provider, 'reason' => $e->getMessage()]);

            throw new BadRequestHttpException('Invalid signature.', $e);
        }

        if (null === $notification) {
            return $this->json(['received' => true, 'ignored' => true]);
        }

        // 200 for duplicates too: the provider must stop retrying.
        $isNew = $inbox->receive($notification);

        return $this->json(['received' => true, 'duplicate' => !$isNew]);
    }
}
```

Une route, plusieurs prestataires : `/api/webhooks/stripe` et `/api/webhooks/fake`. Le paramètre `{provider}` choisit la passerelle dans le locator. Un nom inconnu donne 404.

Le tableau des réponses :

| Cas | Code | Corps | Ce que fait le prestataire |
|---|---|---|---|
| prestataire inconnu | 404 | — | réessaie (à toi de corriger l'URL) |
| signature invalide | 400 | erreur | réessaie, puis abandonne et t'alerte |
| événement sans intérêt | 200 | `{"received":true,"ignored":true}` | considère livré |
| nouvel événement | 200 | `{"received":true,"duplicate":false}` | considère livré |
| doublon | 200 | `{"received":true,"duplicate":true}` | considère livré |

Le point subtil : **un doublon renvoie 200**, pas 409. Le code 409 (« conflit ») serait tentant, mais Stripe interprète tout code non-2xx comme un échec et **réessaierait encore**. Un webhook n'est pas une API pour humains : la réponse est un accusé de réception. « Je l'ai déjà, merci » est un succès.

Ce contrôleur est un contrôleur Symfony classique placé à côté d'API Platform. La route commence par `/api/` pour rester sous le même préfixe, mais ce n'est pas une ressource API Platform : on a besoin du corps **brut**. (Tu retrouveras ce choix au Module 7 pour le PDF et le scan.)

### 8.4 Ouvrir la route au public

Le pare-feu exige un JWT sur `/api`. Stripe n'a pas de JWT : il s'authentifie par sa signature. Ajoute dans `api/config/packages/security.yaml` :

```yaml
    access_control:
        - { path: ^/api/auth/, roles: PUBLIC_ACCESS }
        - { path: ^/api/docs, roles: PUBLIC_ACCESS }
        # Payment providers: authenticated by their signature, not by a JWT.
        - { path: ^/api/webhooks/, roles: PUBLIC_ACCESS }
```

`PUBLIC_ACCESS` laisse passer sans authentification. La sécurité n'est pas absente, elle est **ailleurs** : dans `parseWebhook()`.

> [!ATTENTION]
> L'ordre des règles `access_control` compte : Symfony applique la **première** qui correspond. Cette ligne doit être placée avant une éventuelle règle générale `^/api` qui exigerait une authentification.

### 8.5 Point de contrôle : un webhook « à la main »

Les tests viendront plus loin, mais tu peux déjà jouer. Avec `curl` (dans Git Bash), une signature invalide :

```bash
curl -i -X POST http://localhost:8000/api/webhooks/fake \
  -H "Content-Type: application/json" -H "Fake-Signature: nimporte" \
  -d '{"id":"evt_1"}'
```

Résultat attendu :

```text
HTTP/1.1 400 Bad Request
...
```

Et un prestataire inconnu :

```bash
curl -i -X POST http://localhost:8000/api/webhooks/paypal -d '{}'
```

Résultat attendu :

```text
HTTP/1.1 404 Not Found
```

### 8.6 Les schémas de séquence

Voici le parcours nominal, du clic au billet, avec les transactions :

```text
 Client        API (HTTP)           PostgreSQL               Stripe       Worker
   |  POST /checkout  |                  |                       |            |
   |----------------->| create session -------------------------->|            |
   |<-- url ----------| UPDATE orders SET payment_reference=cs_.. |            |
   |                                                              |            |
   |---------- paie sur la page hébergée ------------------------>|            |
   |<--------- redirection success_url (simple affichage) --------|            |
   |                                                              |            |
   |                  |<--- POST /api/webhooks/stripe (evt_1) ----|            |
   |                  | BEGIN            |                        |            |
   |                  | INSERT payment_events (evt_1) -> 1 ligne  |            |
   |                  | INSERT messenger_messages (ProcessPaymentEvent)        |
   |                  | COMMIT           |                        |            |
   |                  |--- 200 {"duplicate":false} -------------->|            |
   |                                     |                                     |
   |                                     |<------- messenger:consume ----------|
   |                                     |  BEGIN                              |
   |                                     |  SELECT ... FROM orders FOR UPDATE  |
   |                                     |  UPDATE orders SET status='paid'    |
   |                                     |  INSERT tickets (x2)                |
   |                                     |  COMMIT                             |
   |                                     |  UPDATE payment_events              |
   |                                     |     SET outcome='paid', processed_at|
   |  GET /orders/42 (polling) --------->|                                     |
   |<-- status: paid ---------------------                                     |
```

Remarque le **polling** côté client : après la redirection, le front interroge `GET /api/orders/{id}` régulièrement jusqu'à voir `paid` (Module 10). La redirection ne prouve rien ; elle sert juste à ramener le client sur le site.

Le parcours d'un **rejeu** (doublon) :

```text
 Stripe                 API (HTTP)                    PostgreSQL
   | evt_1 (2e livraison)   |                              |
   |----------------------->| BEGIN                        |
   |                        | INSERT ... evt_1             |
   |                        |   ON CONFLICT DO NOTHING --> 0 ligne
   |                        | (pas de dispatch)            |
   |                        | COMMIT                       |
   |<-- 200 {"duplicate":true}                             |
   |  Stripe arrête de réessayer ; le worker n'a rien reçu |
```

Et le cas le plus vicieux, l'**ordre inversé**. Stripe ne garantit **aucun ordre** de livraison : un événement émis après un autre peut arriver avant lui, surtout quand le premier a été réessayé. Exemple réel : le client a ouvert deux pages (A puis B, section 11.1) et a payé les deux. Le paiement de B est notifié en premier.

```text
 Stripe                      API webhook            Worker (OrderLifecycle, sous verrou)
   | evt_B (page B payée, pi_B) |                       |
   |--------------------------->| inbox OK, 200         |
   |                            |---------------------->| commande pending -> Paid
   |                            |                       | payment_reference = pi_B
   | evt_A (page A payée, pi_A) |                       |
   |   (retardé par un retry)   |                       |
   |--------------------------->| inbox OK, 200         |
   |                            |---------------------->| déjà payée, pi_A != pi_B
   |                            |                       | -> DuplicateRefunded (pi_A)
```

Le résultat est correct dans les deux ordres : **un** paiement gardé, **l'autre** remboursé, billets émis une seule fois. Lequel est gardé dépend de l'ordre d'arrivée, et ce n'est pas grave : les deux montants sont identiques.

Pourquoi ça marche ? Parce que **le worker ne dépend d'aucun ordre** : la notification contient elle-même l'id de commande (`metadata.order_id`), le montant et la référence du paiement. Et `confirmPayment()` raisonne sur l'**état de la commande**, relu sous verrou, pas sur l'ordre d'arrivée des messages. C'est la clé d'un système robuste : **chaque traitement doit être correct quel que soit l'ordre**, et non « correct si les choses arrivent dans le bon ordre ».

Et le webhook peut-il arriver avant que `/checkout` ait enregistré la référence de la page ? Non : le client ne reçoit l'URL de paiement qu'**après** le `flush()` de `StartCheckoutProcessor`. Il ne peut pas payer une page dont il ne connaît pas encore l'adresse. Quand tu conçois un flux asynchrone, cherche ce genre de garantie « par construction » ; là où il n'y en a pas, il faut un verrou ou une compensation.

Un autre ordre inversé possible : l'**expiration** de la commande (tâche planifiée du Module 5) et le **paiement** tombent à la même seconde. Section suivante.

## 9. Décider : `OrderLifecycle::confirmPayment()`

Au Module 5, `OrderLifecycle` gérait `cancel()` et `expire()` sous verrou. On le généralise et on ajoute deux méthodes : `confirmPayment()` et `refund()`. Ouvre `api/src/Checkout/OrderLifecycle.php`.

### 9.1 Refactoriser : de `transition()` à `locked()`

Avant, une méthode privée `transition()` appliquait *une* transition si un callback répondait `true`. Mais `confirmPayment()` ne fait pas qu'appliquer une transition : elle **décide** d'une issue parmi six. On remplace donc `transition()` par un outil plus général, `locked()` : « exécute ce travail sur la commande relue et verrouillée, dans une transaction, et rends-moi son résultat ».

```php
    /**
     * Runs $work on a freshly re-read, row-locked order, in a transaction,
     * and flushes. The lock is held until commit.
     *
     * @template T
     *
     * @param callable(Order): T $work
     *
     * @return T
     */
    private function locked(Order $order, callable $work): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            // refresh() with a lock: re-reads the row AND locks it until commit.
            // (find() with a lock would not reload an already managed entity.)
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);

            $result = $work($order);

            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return $result;
    }
```

Tu reconnais les pièges du Module 5 : transaction DBAL manuelle (et pas `wrapInTransaction`, qui fermerait l'EntityManager), `refresh(…, PESSIMISTIC_WRITE)` (et pas `find()`, qui ne rechargerait pas une entité déjà gérée). Le `@template T` est une annotation PHPStan : elle dit que `locked()` renvoie le même type que le callback (`bool`, `Order`, `PaymentOutcome`…). PHPStan niveau 8 vérifie ainsi les appels sans qu'on écrive trois méthodes.

Les méthodes existantes s'écrivent maintenant avec `locked()` et un petit utilitaire `applyOrRefuse()` :

```php
    /** Customer gives up a pending order: seats go back on sale right away. */
    public function cancel(Order $order): Order
    {
        return $this->locked($order, function (Order $order): Order {
            $this->applyOrRefuse($order, 'cancel', 'Impossible d\'annuler une commande au statut « %s ».');

            return $order;
        });
    }

    // ...

    public function expire(Uuid $orderId): bool
    {
        $order = $this->entityManager->find(Order::class, $orderId);
        if (null === $order) {
            return false;
        }

        return $this->locked($order, function (Order $order): bool {
            if (!$this->orderWorkflow->can($order, 'expire') || $order->getExpiresAt() > $this->clock->now()) {
                return false;
            }
            $this->orderWorkflow->apply($order, 'expire');

            return true;
        });
    }

    private function applyOrRefuse(Order $order, string $transition, string $message): void
    {
        if (!$this->orderWorkflow->can($order, $transition)) {
            throw new ValidationException(new ConstraintViolationList([new ConstraintViolation(\sprintf($message, $order->getStatus()->value), null, [], $order, 'status', null)]));
        }

        $this->orderWorkflow->apply($order, $transition);
    }
```

Le constructeur reçoit une dépendance de plus, le bus Messenger :

```php
        #[Target('order')]
        private WorkflowInterface $orderWorkflow,
        private ClockInterface $clock,
        private MessageBusInterface $bus,
    ) {
    }
```

> [!ASTUCE]
> Une refactorisation de ce genre se fait **tests verts avant, tests verts après**. Lance `docker compose exec php bin/phpunit tests/Api/Checkout` avant de toucher à `confirmPayment()` : les tests du Module 5 (annulation, expiration, anti-survente) doivent toujours passer.

### 9.2 La méthode qui décide

```php
    /**
     * The provider says the order was paid. Decides what that payment means:
     * normally the order becomes paid (tickets issued); if it can no longer
     * be paid — expired, cancelled, already paid by another checkout page,
     * wrong amount — the money must go back (refund queued here).
     *
     * A pending order past its hold time is still accepted: until the expiry
     * job has run, its seats are still held.
     */
    public function confirmPayment(PaymentNotification $payment): PaymentOutcome
    {
        $order = $this->entityManager->find(Order::class, $payment->orderId);
        if (null === $order) {
            return PaymentOutcome::UnknownOrder;
        }

        $outcome = $this->locked($order, function (Order $order) use ($payment): PaymentOutcome {
            if (null !== $order->getPaidAt()) {
                return $order->getPaymentReference() === $payment->paymentReference
                    ? PaymentOutcome::AlreadyPaid
                    : PaymentOutcome::DuplicateRefunded;
            }
            if (!$this->orderWorkflow->can($order, 'pay')) {
                return PaymentOutcome::LateRefunded;
            }
            if ($payment->amountCents !== $order->getTotalCents() || $payment->currency !== $order->getCurrency()) {
                return PaymentOutcome::MismatchRefunded;
            }

            $order->markPaid($payment->provider, $payment->paymentReference, $this->clock->now());
            $this->orderWorkflow->apply($order, 'pay');

            return PaymentOutcome::Paid;
        });

        if ($outcome->needsRefund()) {
            $this->bus->dispatch(new RefundPayment($payment->provider, $payment->paymentReference, $payment->amountCents, 'refund-'.$payment->paymentReference));
        }

        return $outcome;
    }
```

Lis l'arbre de décision, dans l'ordre exact du code :

```text
                    commande trouvée ?
                     |non                 |oui  (verrou FOR UPDATE)
               UnknownOrder               v
                                  déjà payée (paidAt) ?
                    |oui                                   |non
     même référence de paiement ?                 transition 'pay' possible ?
      |oui              |non                  |non (expired, cancelled...)  |oui
  AlreadyPaid    DuplicateRefunded        LateRefunded                       v
  (rien à faire) (rembourser ce 2e)       (rembourser)          bon montant ET bonne devise ?
                                                                 |non              |oui
                                                         MismatchRefunded         Paid
                                                         (rembourser)   markPaid + apply('pay')
```

Quelques remarques de fond.

**L'ordre des tests compte.** On regarde « déjà payée ? » **avant** « transition possible ? ». Une commande payée n'est plus `pending`, donc `can('pay')` serait faux : sans ce premier test, un simple rejeu d'un paiement accepté serait classé `LateRefunded`… et on rembourserait un client légitime en gardant ses billets valides !

**`AlreadyPaid` vs `DuplicateRefunded`.** La différence tient à la référence de paiement. Même `pi_…` : c'est le même paiement notifié une deuxième fois (sous un autre `evt_…`, par exemple `checkout.session.completed` puis un événement de rattrapage) : rien à faire. Référence différente : le client a réellement payé **deux fois** (deux onglets, deux pages Stripe ouvertes). On garde le premier paiement, on rembourse le second.

**Une commande en retard mais pas encore expirée est acceptée.** Le commentaire est explicite : tant que la tâche d'expiration n'est pas passée, la commande est toujours `pending` et ses places sont **toujours bloquées**. Accepter le paiement ne crée aucune survente. C'est plus juste pour le client qu'une comparaison stricte avec `expiresAt`.

**La course paiement/expiration est réglée par le verrou.** Rejoue le scénario :

```text
  Worker paiement                       Tâche d'expiration (Scheduler)
  BEGIN                                 BEGIN
  SELECT ... orders WHERE id=42         SELECT ... orders WHERE id=42
    FOR UPDATE   -> verrou obtenu         FOR UPDATE   -> ATTEND
  status = pending -> Paid
  UPDATE orders SET status='paid'
  COMMIT  (verrou relâché)
                                          -> relit : status = paid
                                          can('expire') = false -> rien
                                        COMMIT
```

Et dans l'autre ordre :

```text
  Tâche d'expiration                    Worker paiement
  FOR UPDATE -> verrou obtenu           FOR UPDATE -> ATTEND
  status pending -> expired
  places relâchées (ReleaseHeldSeatsListener)
  COMMIT
                                        -> relit : status = expired
                                        can('pay') = false -> LateRefunded
                                        message RefundPayment
```

Dans les deux cas, **un seul gagnant**, et le perdant voit un état cohérent. Jamais de « payée ET places relâchées ».

**Le remboursement est mis en file, pas exécuté.** `dispatch(new RefundPayment(…))` est appelé **après** le `locked()`, donc après le commit. Pourquoi pas dedans ? Pour `confirmPayment()`, on ne modifie rien en base dans les cas de remboursement : il n'y a pas d'écriture à rendre atomique avec le message. Et le remboursement lui-même parle à Stripe par le réseau : on ne le fait jamais dans une transaction qui tient un verrou (un appel HTTP de 2 secondes bloquerait la commande 2 secondes).

**La clé d'idempotence `'refund-'.$paymentReference`.** Elle est déterministe : la même référence de paiement produit toujours la même clé. Si le message `RefundPayment` est traité deux fois (worker qui plante après l'appel Stripe mais avant l'acquittement du message), Stripe reçoit deux fois la même clé et **ne rembourse qu'une fois**.

### 9.3 Le remboursement à l'initiative de l'organisateur

```php
    /**
     * Organizer/admin refunds a paid order (or the event was cancelled):
     * tickets are voided, seats go back on sale, the money transfer is queued
     * in the same transaction — it will happen, with retries, or nothing does.
     */
    public function refund(Order $order): Order
    {
        return $this->locked($order, function (Order $order): Order {
            $this->applyOrRefuse($order, 'refund', 'Impossible de rembourser une commande au statut « %s ».');

            $reference = $order->getPaymentReference();
            $provider = $order->getPaymentProvider();
            if (null !== $reference && null !== $provider && !$order->isFree()) {
                $this->bus->dispatch(new RefundPayment($provider, $reference, $order->getTotalCents(), 'refund-'.$reference));
            }

            return $order;
        });
    }
```

Ici, au contraire, le `dispatch()` est **dans** la transaction. Pourquoi ? Parce que cette fois on modifie la base (statut `refunded`, places relâchées, billets annulés par `ReleaseHeldSeatsListener`, qui écoute déjà la transition `refund` depuis le Module 2). On veut que la commande remboursée **et** l'ordre de virement existent ensemble, ou pas du tout. Si le flush échoue, le message est annulé avec le reste.

Deux détails :

- `$provider` vient de la **commande**, pas de `PAYMENT_PROVIDER` : on rembourse là où l'argent a été pris (section 4.2).
- Une commande gratuite (`isFree()`, provider `free`, créée par `OrderPlacer` au Module 5) passe bien en `refunded` (billets annulés, places libérées), mais aucun virement n'est demandé : il n'y a rien à rendre.

> [!NOTE]
> Le refus suit la convention du Module 5 : une transition impossible (rembourser une commande `pending` ou déjà `refunded`) est une **422** (`ValidationException`), pas une 403. La 403 est réservée au voter (« tu n'as pas le droit »), la 422 au métier (« ce n'est pas possible dans cet état »).

## 10. Traiter : les handlers du worker

### 10.1 `ProcessPaymentEventHandler`

Crée `api/src/MessageHandler/ProcessPaymentEventHandler.php` :

```php
<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Checkout\OrderLifecycle;
use App\Entity\PaymentEvent;
use App\Message\ProcessPaymentEvent;
use App\Payment\PaymentNotification;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Safe to run twice (Messenger retries, redelivery after a worker crash):
 * a processed event is skipped, and OrderLifecycle::confirmPayment() itself
 * recognises a payment it already applied.
 */
#[AsMessageHandler]
final readonly class ProcessPaymentEventHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OrderLifecycle $lifecycle,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ProcessPaymentEvent $message): void
    {
        $event = $this->entityManager->find(PaymentEvent::class, $message->paymentEventId);
        if (null === $event || $event->isProcessed()) {
            return;
        }

        $outcome = $this->lifecycle->confirmPayment(new PaymentNotification(
            $event->getProvider(),
            $event->getExternalId(),
            $event->getOrderId(),
            $event->getPaymentReference(),
            $event->getAmountCents(),
            $event->getCurrency(),
        ));

        $event->markProcessed($outcome, $this->clock->now());
        $this->entityManager->flush();

        $this->logger->log($outcome->needsRefund() ? 'warning' : 'info', 'Payment {payment} for order {order}: {outcome}', [
            'payment' => $event->getPaymentReference(),
            'order' => $event->getOrderId(),
            'outcome' => $outcome->value,
        ]);
    }
}
```

On a désormais **deux niveaux d'idempotence**, et c'est volontaire :

| Niveau | Protège contre | Mécanisme |
|---|---|---|
| 1. Inbox | le prestataire qui renvoie le même événement | index unique + `ON CONFLICT` |
| 2. Handler | Messenger qui rejoue le même message | `isProcessed()` + `confirmPayment()` qui reconnaît `AlreadyPaid` |

Pourquoi le niveau 2 est-il nécessaire ? Parce que Messenger aussi livre « au moins une fois ». Regarde ce qui se passe si le worker est tué au mauvais moment :

```text
 Worker                                   PostgreSQL
  reçoit ProcessPaymentEvent(#7)
  confirmPayment()  -> COMMIT (commande payée, billets émis)
  markProcessed + flush -> COMMIT
  ---- kill -9 (déploiement, OOM...) ----
  (le message n'a pas été acquitté : il redevient disponible)

 Worker redémarré
  reçoit ProcessPaymentEvent(#7) à nouveau
  find(#7) -> isProcessed() = true -> return   (rien ne se passe)
```

Et si le crash a lieu **entre** les deux commits (commande payée, mais `processed_at` encore nul) ? Au rejeu, `isProcessed()` est faux, on rappelle `confirmPayment()`… qui trouve `paidAt` rempli et la même référence → `AlreadyPaid`. Aucun billet en double, aucun remboursement. L'événement est alors marqué `already_paid`, ce qui reste vrai pour l'audit.

> [!ANALOGIE]
> Une ceinture **et** des bretelles. L'inbox est la ceinture (elle arrête 99 % des doublons, ceux du prestataire). Le handler idempotent est les bretelles (il rattrape les doublons internes, ceux du worker). Dans un système de paiement, on porte les deux.

Le log est au niveau `warning` quand un remboursement est nécessaire : un humain devrait jeter un œil (un `mismatch_refunded` peut révéler un bug, ou une tentative de fraude).

### 10.2 `RefundPaymentHandler`

```php
<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\RefundPayment;
use App\Payment\PaymentGateways;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A provider error throws → Messenger retries (3 times, backoff), then the
 * message lands in the "failed" transport for a human to look at.
 */
#[AsMessageHandler]
final readonly class RefundPaymentHandler
{
    public function __construct(
        private PaymentGateways $gateways,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RefundPayment $message): void
    {
        if (!$this->gateways->has($message->provider)) {
            $this->logger->error('No gateway "{provider}" to refund {payment}.', ['provider' => $message->provider, 'payment' => $message->paymentReference]);

            return;
        }

        $this->gateways->get($message->provider)->refund($message->paymentReference, $message->amountCents, $message->idempotencyKey);
    }
}
```

Le handler ne rattrape **aucune** exception de Stripe. C'est voulu : une exception remonte à Messenger, qui réessaie (1 s, 3 s, 9 s) puis range le message dans `failed`. Stripe en panne cinq minutes ? Le remboursement partira à la tentative suivante, ou sera rejoué à la main par `messenger:failed:retry`. Et grâce à la clé d'idempotence, rejouer n'est jamais dangereux.

En revanche, un prestataire inconnu (`free`, ou un nom supprimé de la configuration) ne se réglera pas en réessayant : on logue une **erreur** et on s'arrête.

### 10.3 `CancelCheckoutSessionHandler`

```php
#[AsMessageHandler]
final readonly class CancelCheckoutSessionHandler
{
    public function __construct(
        private PaymentGateways $gateways,
    ) {
    }

    public function __invoke(CancelCheckoutSession $message): void
    {
        if ($this->gateways->has($message->provider)) {
            $this->gateways->get($message->provider)->cancelCheckout($message->checkoutReference);
        }
    }
}
```

Fermer la page Stripe d'une commande expirée. Si Stripe est indisponible, Messenger réessaie. Si tout échoue, ce n'est pas grave : le filet `LateRefunded` reste là.

### 10.4 `SettleCancelledEventHandler`

Quand un organisateur annule un événement (transition `cancel` du workflow `event_publishing`, Module 4), toutes ses commandes doivent être réglées : remboursement des commandes payées, annulation des commandes en attente. Il peut y en avoir des milliers : impossible dans la requête HTTP de l'organisateur.

```php
/**
 * Every order of a cancelled event: paid → refunded, pending → cancelled.
 * Each order in its own locked transaction (OrderLifecycle), so a retry
 * after a crash just picks up the orders still left.
 */
#[AsMessageHandler]
final readonly class SettleCancelledEventHandler
{
    public function __construct(
        private OrderRepository $orders,
        private OrderLifecycle $lifecycle,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SettleCancelledEvent $message): void
    {
        // The message is queued during the transition, before the flush: if
        // that flush failed, the event is not cancelled — refund nobody.
        $event = $this->entityManager->find(Event::class, $message->eventId);
        if (null === $event || EventStatus::Cancelled !== $event->getStatus()) {
            $this->logger->warning('Event {event} is not cancelled, orders left untouched.', ['event' => $message->eventId]);

            return;
        }

        $settled = 0;
        foreach ($this->orders->findIdsByEventAndStatus($message->eventId, OrderStatus::holdingSeats()) as $orderId) {
            $order = $this->entityManager->find(Order::class, $orderId);
            if (null === $order) {
                continue;
            }

            match ($order->getStatus()) {
                OrderStatus::Paid => $this->lifecycle->refund($order),
                OrderStatus::Pending => $this->lifecycle->cancel($order),
                default => null,
            };
            ++$settled;
        }
        // (no detach() per order: its items would stay managed and break the next flush)
        $this->entityManager->clear();

        $this->logger->info('Cancelled event {event}: {count} order(s) settled.', ['event' => $message->eventId, 'count' => $settled]);
    }
}
```

Trois techniques à retenir :

1. **Revérifier l'état en entrée.** Le message est émis par un listener de transition, *avant* le flush de l'événement. Si ce flush a échoué… le message, lui, est annulé avec la transaction (transport Doctrine). Mais par prudence, le handler vérifie que l'événement est bien `Cancelled` : on ne rembourse pas toute une salle sur une hypothèse.
2. **Charger des identifiants, puis chaque commande dans sa propre transaction.** `findIdsByEventAndStatus()` ne renvoie que des UUID (la méthode est ajoutée à `OrderRepository` dans ce commit). Chaque commande passe par `OrderLifecycle`, avec son verrou. Si le worker plante à la 1 500e commande, le rejeu ne retrouvera que les commandes encore `paid` ou `pending` : celles déjà traitées ne sont plus dans le filtre `holdingSeats()`. Le traitement est **reprenable**.
3. **`clear()` plutôt que `detach()`.** Piège réel : détacher la commande laisse ses `OrderItem` gérés par l'EntityManager, ce qui casse le flush suivant. On vide tout à la fin.

> [!ATTENTION]
> Pour un très gros événement, il faudrait aussi vider l'EntityManager régulièrement **dans** la boucle (toutes les 100 commandes, par exemple), sinon la mémoire du worker grossit. C'est l'objet d'un exercice.

### 10.5 Le listener de suivi : `PaymentFollowUpListener`

Reste à émettre `CancelCheckoutSession` et `SettleCancelledEvent` au bon moment. Le bon moment, c'est une **transition de workflow**. Crée `api/src/EventListener/PaymentFollowUpListener.php` :

```php
<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Event;
use App\Entity\Order;
use App\Message\CancelCheckoutSession;
use App\Message\SettleCancelledEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Attribute\AsTransitionListener;
use Symfony\Component\Workflow\Event\TransitionEvent;

/**
 * Payment side effects of workflow transitions, queued (async transport,
 * same database transaction as the transition itself).
 */
final readonly class PaymentFollowUpListener
{
    public function __construct(
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * An unpaid order is closed: its payment page must not be paid any more.
     *
     * @param TransitionEvent<Order> $event
     */
    #[AsTransitionListener(workflow: 'order', transition: 'cancel')]
    #[AsTransitionListener(workflow: 'order', transition: 'expire')]
    public function closeCheckout(TransitionEvent $event): void
    {
        $order = $event->getSubject();
        $provider = $order->getPaymentProvider();
        $checkoutReference = $order->getPaymentReference();

        if (null !== $provider && null !== $checkoutReference && null === $order->getPaidAt()) {
            $this->bus->dispatch(new CancelCheckoutSession($provider, $checkoutReference));
        }
    }

    /**
     * @param TransitionEvent<Event> $event
     */
    #[AsTransitionListener(workflow: 'event_publishing', transition: 'cancel')]
    public function settleCancelledEvent(TransitionEvent $event): void
    {
        $this->bus->dispatch(new SettleCancelledEvent($event->getSubject()->getId()));
    }
}
```

`#[AsTransitionListener]` (rappel — Module 2) branche une méthode sur une transition précise d'un workflow précis. L'événement `TransitionEvent` est déclenché **pendant** `apply()`, donc dans la transaction ouverte par `OrderLifecycle::locked()`. Les messages émis ici partent avec le commit, ou disparaissent avec le rollback.

Remarque un détail qui sert à comprendre le modèle : avant paiement, `paymentReference` contient la référence de la **page** (`cs_…`, écrite par `/checkout`) ; après paiement, `markPaid()` la remplace par la référence du **paiement** (`pi_…`). La condition `null === $order->getPaidAt()` garantit qu'on ne demande à fermer qu'une page, jamais un paiement.

> [!DANS-LE-CODE]
> Au Module 7, ce même listener recevra une troisième méthode, `sendTickets()`, branchée sur la transition `pay` : l'envoi des billets par e-mail. Regrouper les effets de bord « paiement » dans un listener garde `OrderLifecycle` centré sur la décision.

## 11. Exposer : les opérations API

### 11.1 Ouvrir la page de paiement : `StartCheckoutProcessor`

Crée `api/src/State/Order/StartCheckoutProcessor.php` :

```php
<?php

declare(strict_types=1);

namespace App\State\Order;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Checkout\CheckoutViolation;
use App\Entity\Order;
use App\Payment\CheckoutRedirect;
use App\Payment\PaymentGateways;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * POST /api/orders/{id}/checkout → URL of the provider's payment page.
 *
 * May be called again (page closed by mistake): a new page is opened and
 * becomes the order's current one. If two pages end up paid, the second
 * payment is refunded automatically (PaymentOutcome::DuplicateRefunded).
 *
 * @implements ProcessorInterface<Order, CheckoutRedirect>
 */
final readonly class StartCheckoutProcessor implements ProcessorInterface
{
    public function __construct(
        private PaymentGateways $gateways,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        #[Autowire('%env(FRONT_URL)%')]
        private string $frontUrl,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CheckoutRedirect
    {
        $order = $data;
        if (!$order->isPending() || $order->getExpiresAt() <= $this->clock->now()) {
            throw CheckoutViolation::at('status', 'Cette commande ne peut plus être payée : refaites votre panier.');
        }

        $orderUrl = rtrim($this->frontUrl, '/').'/orders/'.$order->getId();
        $redirect = $this->gateways->current()->startCheckout($order, $orderUrl.'?payment=success', $orderUrl.'?payment=cancelled');

        $order->setPaymentReference($redirect->provider, $redirect->checkoutReference);
        $this->entityManager->flush();

        return $redirect;
    }
}
```

Ici on est strict sur l'heure (`getExpiresAt() <= now`) : on n'**ouvre** pas une nouvelle page pour une commande dont la réservation est finie, même si la tâche d'expiration n'est pas encore passée. Accepter un paiement tardif déjà parti est une chose ; en solliciter un nouveau en est une autre. `CheckoutViolation::at()` (Module 5) produit une 422.

Le commentaire de la classe documente un choix : l'endpoint peut être appelé **plusieurs fois**. Si le client ferme l'onglet Stripe par erreur, il reclique sur « Payer » et obtient une nouvelle page. Le risque (deux pages payées) est accepté et **compensé** par `DuplicateRefunded`. Interdire le second appel aurait bloqué des clients honnêtes.

### 11.2 Le bouton « Payer » de la démo : `FakePaymentProcessor`

```php
/**
 * POST /api/orders/{id}/fake-payment: the "Pay" button of the demo payment
 * page. Produces exactly what a provider webhook would (a notification in
 * the inbox), so the demo exercises the real asynchronous pipeline: the
 * response is 202 and the order turns "paid" once the worker has run.
 *
 * @implements ProcessorInterface<Order, Order>
 */
final readonly class FakePaymentProcessor implements ProcessorInterface
{
    public function __construct(
        private PaymentInbox $inbox,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Order
    {
        $order = $data;
        if ('fake' !== $order->getPaymentProvider()) {
            // Only orders whose checkout was opened with the fake provider.
            throw new NotFoundHttpException();
        }
        if (!$order->isPending()) {
            throw CheckoutViolation::at('status', 'Cette commande n\'est plus en attente de paiement.');
        }

        $this->inbox->receive(new PaymentNotification(
            provider: 'fake',
            eventId: 'fake_evt_'.bin2hex(random_bytes(8)),
            orderId: $order->getId(),
            paymentReference: 'fake_pi_'.bin2hex(random_bytes(8)),
            amountCents: $order->getTotalCents(),
            currency: $order->getCurrency(),
        ));

        return $order;
    }
}
```

Le processor dépose directement une notification dans l'inbox (il est déjà authentifié par le JWT du client : pas besoin de signature). La réponse est **202 Accepted** : « reçu, ce sera traité ». La commande est encore `pending` dans la réponse ; elle deviendra `paid` quand le worker passera. C'est exactement ce que vit un vrai client avec Stripe, et ce qui oblige le front à faire du polling : la démo ne triche pas.

Le 404 quand le provider n'est pas `fake` évite qu'on « paie » gratuitement une commande ouverte chez Stripe en appelant cet endpoint.

### 11.3 Le remboursement : `RefundOrderProcessor`

```php
/**
 * POST /api/orders/{id}/refund (organizer of the event or admin).
 *
 * @implements ProcessorInterface<Order, Order>
 */
final readonly class RefundOrderProcessor implements ProcessorInterface
{
    public function __construct(
        private OrderLifecycle $lifecycle,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Order
    {
        return $this->lifecycle->refund($data);
    }
}
```

Un processor de trois lignes : toute la logique est dans `OrderLifecycle`. C'est le signe d'une bonne séparation.

### 11.4 Déclarer les opérations sur `Order`

Dans `api/src/Entity/Order.php`, ajoute les trois opérations après `order_cancel` :

```php
        new Post(
            uriTemplate: '/orders/{id}/checkout',
            status: 200,
            description: 'Ouvre la page de paiement du prestataire et renvoie son URL.',
            security: "is_granted('ORDER_PAY', object)",
            normalizationContext: ['groups' => ['checkout:read']],
            output: CheckoutRedirect::class,
            read: true,
            deserialize: false,
            validate: false,
            processor: StartCheckoutProcessor::class,
            name: 'order_checkout',
        ),
        new Post(
            uriTemplate: '/orders/{id}/fake-payment',
            status: 202,
            description: 'Démo : simule le paiement (prestataire « fake »). La commande passe « paid » après traitement asynchrone.',
            security: "is_granted('ORDER_PAY', object)",
            read: true,
            deserialize: false,
            validate: false,
            processor: FakePaymentProcessor::class,
            name: 'order_fake_payment',
        ),
        new Post(
            uriTemplate: '/orders/{id}/refund',
            status: 200,
            description: 'Rembourse une commande payée : billets annulés, places remises en vente, virement retour mis en file.',
            security: "is_granted('ORDER_REFUND', object)",
            read: true,
            deserialize: false,
            validate: false,
            processor: RefundOrderProcessor::class,
            name: 'order_refund',
        ),
```

Rappel — Module 5 (`order_cancel`) : ce sont des **opérations d'action** (« verbe » sur une ressource). `read: true` charge la commande depuis `{id}` (et donc 404 si elle n'existe pas ou n'est pas visible) ; `deserialize: false` car il n'y a pas de corps ; `validate: false` car rien à valider. `output: CheckoutRedirect::class` dit à API Platform que la réponse n'est pas une `Order` mais un `CheckoutRedirect`, sérialisé avec le groupe `checkout:read`. N'oublie pas les `use` correspondants en haut du fichier.

### 11.5 Les droits : `OrderVoter`

Ajoute deux attributs à `api/src/Security/Voter/OrderVoter.php` :

```php
    public const string VIEW = 'ORDER_VIEW';
    public const string CANCEL = 'ORDER_CANCEL';
    public const string PAY = 'ORDER_PAY';
    public const string REFUND = 'ORDER_REFUND';

    // ...

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::CANCEL, self::PAY, self::REFUND], true) && $subject instanceof Order;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        // ...
        $isCustomer = $subject->getCustomer() === $user;
        $managesEvent = fn (): bool => $subject->getEvent()->getOrganizer() === $user
            || $this->accessDecisionManager->decide($token, ['ROLE_ADMIN']);

        return match ($attribute) {
            self::VIEW => $isCustomer || $managesEvent(),
            self::CANCEL, self::PAY => $isCustomer,
            self::REFUND => $managesEvent(),
            default => false,
        };
    }
```

- **Payer** : seul le client. Un organisateur ne paie pas à la place de quelqu'un.
- **Rembourser** : l'organisateur de l'événement ou un admin, **jamais** le client lui-même (sinon il rembourse sa commande la veille du concert… après avoir copié ses QR codes). Un client demande un remboursement ; il ne se l'accorde pas.

`$managesEvent` est une **fermeture** (`fn`) plutôt qu'un booléen : l'appel à `accessDecisionManager` (un peu coûteux) n'est fait que si nécessaire.

### 11.6 Point de contrôle

```bash
cd D:/Projects/fety-tuto/api
docker compose exec php bin/console debug:router | grep -E "checkout|fake-payment|refund|webhook"
```

Résultat attendu (colonnes simplifiées) :

```text
  order_checkout        POST   ANY   ANY   /api/orders/{id}/checkout
  order_fake_payment    POST   ANY   ANY   /api/orders/{id}/fake-payment
  order_refund          POST   ANY   ANY   /api/orders/{id}/refund
  api_payment_webhook   POST   ANY   ANY   /api/webhooks/{provider}
```

> [!NOTE]
> Le paramètre `name:` d'une opération API Platform devient le nom de la route Symfony. Sans lui, tu verrais un nom généré du style `_api_/orders/{id}/checkout_post`. Sous PowerShell, remplace `grep -E` par `Select-String -Pattern "checkout|fake-payment|refund|webhook"`.

## 12. Tester ce qu'on a construit

### 12.1 Jouer le worker dans les tests : `runWorker()`

En test, le transport `async` est `in-memory://` (rappel — Module 5) : les messages restent dans un tableau en mémoire, aucun worker ne tourne. Il faut donc « jouer le worker » à la main. Ajoute à `api/tests/Api/Checkout/CheckoutTestCase.php` :

```php
    /**
     * Plays the worker: handles every message waiting in the in-memory
     * "async" transport, including those dispatched by the handlers themselves.
     *
     * Call it right after the request that queued the messages: the kernel
     * reboots on the next request and the in-memory transport is emptied.
     *
     * @return list<class-string> classes of the handled messages, in order
     */
    protected static function runWorker(): array
    {
        $container = static::getContainer();
        $transport = $container->get('messenger.transport.async');
        \assert($transport instanceof InMemoryTransport);
        $bus = $container->get(MessageBusInterface::class);

        $handled = [];
        while ([] !== $envelopes = [...$transport->get()]) {
            foreach ($envelopes as $envelope) {
                $bus->dispatch($envelope->with(new ReceivedStamp('async')));
                $transport->ack($envelope);
                $handled[] = $envelope->getMessage()::class;
            }
        }

        return $handled;
    }
```

(avec les `use` : `MessageBusInterface`, `ReceivedStamp`, `InMemoryTransport`.)

Trois astuces dans cette méthode :

- `ReceivedStamp('async')` : un **tampon** (*stamp*) qui dit au bus « ce message vient d'être reçu d'un transport ». Sans lui, le bus le renverrait… dans le transport (routage `async`), en boucle. Avec lui, il est traité tout de suite par son handler.
- La boucle `while` : un handler peut lui-même émettre des messages (`ProcessPaymentEvent` → `RefundPayment`). On continue jusqu'à ce que la file soit vide.
- La méthode **renvoie la liste des classes traitées**, dans l'ordre. Les tests peuvent ainsi affirmer précisément ce qui s'est passé : `[ProcessPaymentEvent::class, RefundPayment::class]`.

> [!ATTENTION]
> Piège réel : le client de test reboote le kernel à **chaque requête**, ce qui vide le transport en mémoire. Appelle `runWorker()` **juste après** la requête qui a mis les messages en file, jamais après une requête suivante. Sinon tu obtiens `[]` et tu cherches longtemps.

### 12.2 Les tests de `PaymentTest`

Crée `api/tests/Api/Payment/PaymentTest.php` (fichier complet dans le dépôt de référence). Il contient neuf tests, un par ligne du tableau de la section 1.3. Voici les plus instructifs.

Le parcours de démo complet :

```php
    public function testDemoCheckoutThenPaymentConfirmsTheOrderAsynchronously(): void
    {
        $ticketType = self::onSale(['priceCents' => 2500]);
        $client = static::clientAs(UserFactory::createOne());
        $order = $client->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 2]])])->toArray();

        $checkout = $client->request('POST', '/api/orders/'.$order['id'].'/checkout')->toArray();
        self::assertResponseIsSuccessful();
        self::assertSame('fake', $checkout['provider']);
        self::assertStringStartsWith('http://localhost:5173/fake-checkout/fake_cs_', $checkout['url']);

        $client->request('POST', '/api/orders/'.$order['id'].'/fake-payment');
        self::assertResponseStatusCodeSame(202);
        self::assertJsonContains(['status' => 'pending']); // confirmed by the worker, not by the request

        self::assertSame([ProcessPaymentEvent::class], self::runWorker());

        $paid = $client->request('GET', '/api/orders/'.$order['id'])->toArray();
        self::assertSame('paid', $paid['status']);
        self::assertNotNull($paid['paidAt']);
        self::assertSame(2, (int) self::dbValue('SELECT COUNT(*) FROM tickets'));
        self::assertSame('paid', self::dbValue('SELECT outcome FROM payment_events'));
    }
```

Note la ligne `assertJsonContains(['status' => 'pending'])` : le test **documente** que la requête ne confirme rien elle-même.

Le test d'idempotence Stripe, le plus important du module :

```php
    public function testStripeWebhookIsVerifiedAndIdempotent(): void
    {
        [$client, $order] = $this->pendingOrder();
        $payload = $this->stripeEvent('evt_1', $order['id'], 'pi_1', 5000);

        $client->request('POST', '/api/webhooks/stripe', ['body' => $payload, 'headers' => ['Stripe-Signature' => 'v1=forged']]);
        self::assertResponseStatusCodeSame(400);

        $this->postStripe($client, $payload);
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['duplicate' => false]);
        self::assertSame([ProcessPaymentEvent::class], self::runWorker());

        // Stripe delivers "at least once": the same event again changes nothing.
        $this->postStripe($client, $payload);
        self::assertJsonContains(['duplicate' => true]);
        self::assertSame([], self::runWorker(), 'nothing queued for a duplicate');

        self::assertSame('paid', self::dbValue('SELECT status FROM orders'));
        self::assertSame('pi_1', self::dbValue('SELECT payment_reference FROM orders'));
        self::assertSame(1, (int) self::dbValue('SELECT COUNT(*) FROM payment_events'));
        self::assertSame(2, (int) self::dbValue('SELECT COUNT(*) FROM tickets'));
    }
```

Comment le test produit-il un webhook Stripe valide sans Stripe ? En signant lui-même, exactement comme Stripe :

```php
    /** Signs like Stripe does: HMAC-SHA256 of "timestamp.payload". */
    private function postStripe(Client $client, string $payload): void
    {
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test_secret');

        $client->request('POST', '/api/webhooks/stripe', [
            'body' => $payload,
            'headers' => ['Stripe-Signature' => \sprintf('t=%d,v1=%s', $timestamp, $signature), 'Content-Type' => 'application/json'],
        ]);
    }
```

`whsec_test_secret` est la valeur de `STRIPE_WEBHOOK_SECRET` dans `.env.test`. On teste donc la **vraie** vérification de la bibliothèque Stripe, pas un mock.

Le paiement tardif :

```php
    public function testPaymentArrivingAfterCancellationIsRefunded(): void
    {
        [$client, $order] = $this->pendingOrder();
        $client->request('POST', '/api/orders/'.$order['id'].'/checkout');
        $client->request('POST', '/api/orders/'.$order['id'].'/cancel');
        self::assertResponseIsSuccessful();
        self::assertSame([CancelCheckoutSession::class], self::runWorker(), 'the payment page is closed');

        // ...but the customer had already paid on it.
        $this->postFake($client, 'evt_late', $order['id'], 'fake_pi_late', 5000);

        self::assertSame([ProcessPaymentEvent::class, RefundPayment::class], self::runWorker());
        self::assertSame('cancelled', self::dbValue('SELECT status FROM orders'));
        self::assertSame('late_refunded', self::dbValue('SELECT outcome FROM payment_events'));
        self::assertSame(0, (int) self::dbValue('SELECT COUNT(*) FROM tickets'));
    }
```

Les autres tests suivent le même modèle : `testWrongAmountNeverConfirmsTheOrder` (1 centime au lieu de 5 000 → `mismatch_refunded`, commande toujours `pending`), `testASecondPaymentOfAPaidOrderIsRefunded` (`evt_a` puis `evt_b` → `duplicate_refunded`, billets émis une fois), `testOrganizerRefundsAPaidOrder` (403 pour un inconnu, 200 pour l'organisateur, places remises en vente, 422 au second remboursement), `testCancellingAnEventSettlesAllItsOrders`, `testCheckoutRules` et `testIrrelevantStripeEventsAreAcknowledgedAndIgnored`.

> [!ASTUCE]
> Dans `testCheckoutRules`, remarque le commentaire *« The test client is shared: log the customer in again. »*. Piège réel du Module 3 : `clientAs()` change l'identité de **toutes** les variables `Client`, car le client de test est un service partagé. Après un `clientAs($autre)`, il faut se reconnecter.

### 12.3 Lancer les tests

```bash
cd D:/Projects/fety-tuto/api
docker compose exec php bin/phpunit tests/Api/Payment
```

Résultat attendu :

```text
PHPUnit ...
.........                                                           9 / 9 (100%)

OK (9 tests, ...)
```

Puis toute la suite, pour vérifier que la refactorisation d'`OrderLifecycle` n'a rien cassé, et PHPStan :

```bash
docker compose exec php bin/phpunit
docker compose exec php vendor/bin/phpstan analyse
```

### 12.4 À la main avec le prestataire fake

Lance l'API et le worker :

```bash
docker compose --profile worker up -d
docker compose logs -f worker
```

Dans un autre terminal, connecte-toi (Module 3), crée une commande (Module 5), puis :

```bash
curl -s -X POST http://localhost:8000/api/orders/<ID>/checkout -H "Authorization: Bearer <JWT>"
curl -s -X POST http://localhost:8000/api/orders/<ID>/fake-payment -H "Authorization: Bearer <JWT>"
```

Dans les logs du worker, tu dois voir passer `ProcessPaymentEvent` puis la ligne `Payment fake_pi_… for order …: paid`. Un `GET /api/orders/<ID>` renvoie alors `"status": "paid"`.

Et la table d'inbox :

```bash
docker compose exec database psql -U app -d fety -c "SELECT provider, external_id, outcome, processed_at FROM payment_events"
```

## 13. Tester avec Stripe en mode test (Stripe CLI)

Le fake suffit pour développer. Mais avant de dire « ça marche avec Stripe », il faut l'avoir vu marcher **avec Stripe**. Bonne nouvelle : Stripe a un **mode test** complet, gratuit, sans aucune vraie carte.

### 13.1 Compte et clés

1. Crée un compte sur dashboard.stripe.com (pas besoin d'activer les paiements réels).
2. Vérifie que le sélecteur « Mode test » est activé.
3. Dans *Développeurs → Clés API*, copie la **clé secrète** `sk_test_…`.

Crée `api/.env.local` (ignoré par Git) :

```ini
PAYMENT_PROVIDER=stripe
STRIPE_SECRET_KEY=sk_test_xxxxxxxxxxxxxxxxxxxx
```

### 13.2 Stripe CLI : recevoir les webhooks sur ta machine

Problème : Stripe ne peut pas appeler `http://localhost:8000`, ta machine n'est pas joignable depuis Internet. **Stripe CLI** résout cela : il se connecte à Stripe et **relaie** les webhooks vers ton localhost.

Installation sous Windows : télécharge l'archive `stripe_X.Y.Z_windows_x86_64.zip` depuis la page GitHub `stripe/stripe-cli` (releases), dézippe `stripe.exe` dans un dossier du `PATH`. (Ou `scoop install stripe` si tu utilises Scoop.) Le CLI tourne **sur Windows**, pas dans le conteneur.

```bash
stripe login
stripe listen --forward-to localhost:8000/api/webhooks/stripe
```

Résultat attendu :

```text
> Ready! You are using Stripe API Version [...]. Your webhook signing secret is whsec_1a2b3c... (^C to quit)
```

Copie ce `whsec_…` dans `api/.env.local` :

```ini
STRIPE_WEBHOOK_SECRET=whsec_1a2b3c...
```

Redémarre le conteneur PHP (`docker compose restart php worker`) pour qu'il relise l'environnement. Laisse `stripe listen` tourner.

```text
  Stripe (cloud) ---- connexion sortante ----> stripe.exe (ta machine)
                                                   |
                                                   | POST localhost:8000/api/webhooks/stripe
                                                   v       (signé avec le whsec_ du CLI)
                                             conteneur php
```

> [!ATTENTION]
> Le secret donné par `stripe listen` n'est **pas** celui d'un endpoint configuré dans le tableau de bord. Chaque source de webhooks a son propre secret. Si tu vois `400 Invalid signature` dans le terminal du CLI, vérifie que `.env.local` contient le `whsec_` affiché **par cette session** de `stripe listen` et que le conteneur a été redémarré.

### 13.3 Un vrai paiement de test

1. Crée une commande, puis `POST /api/orders/<ID>/checkout` : la réponse contient `"provider": "stripe"` et une URL `https://checkout.stripe.com/c/pay/cs_test_…`.
2. Ouvre l'URL. Carte de test : `4242 4242 4242 4242`, n'importe quelle date future, n'importe quel CVC.
3. Dans le terminal `stripe listen` :

```text
--> checkout.session.completed [evt_1Q...]
<-- [200] POST http://localhost:8000/api/webhooks/stripe [evt_1Q...]
```

4. Le worker traite le message, la commande devient `paid`.

Autres cartes utiles : `4000 0000 0000 0002` (refusée : aucun webhook `completed`, la commande reste `pending` puis expire) et `4000 0025 0000 3155` (demande une authentification 3-D Secure).

### 13.4 Rejouer un événement : tester l'idempotence pour de vrai

```bash
stripe events resend evt_1Q...
```

Le CLI renvoie le même événement. La réponse de ton API doit contenir `"duplicate":true`, et rien ne doit changer en base. Tu viens de reproduire le scénario A de la section 7.1 avec le vrai Stripe.

### 13.5 `stripe trigger` et ses limites

```bash
stripe trigger checkout.session.completed
```

Cette commande crée une session **fictive** et la paie. Ton API répond `{"received":true,"ignored":true}` : la session n'a pas de `metadata.order_id`, `parseWebhook()` renvoie `null`. C'est le bon comportement ! `stripe trigger` sert à vérifier la **plomberie** (signature, route publique), pas le métier. Pour le métier, passe par un vrai `/checkout`.

### 13.6 Le remboursement de test

Rembourse la commande payée en tant qu'organisateur (`POST /api/orders/<ID>/refund`). Le worker exécute `RefundPaymentHandler` ; dans le tableau de bord Stripe (mode test), le paiement apparaît « Remboursé ». Le terminal `stripe listen` affiche aussi `charge.refunded` : ton API l'acquitte avec `ignored: true`.

> [!NOTE]
> Pour la suite du livre, remets `PAYMENT_PROVIDER=fake` (ou supprime la ligne de `.env.local`) : la démo déployée au Module 11 tourne avec le fake.

## Ce qu'un recruteur peut te demander

**1. Pourquoi ne pas confirmer la commande sur la page de retour ?**
La redirection passe par le navigateur : falsifiable, et elle peut ne jamais arriver (onglet fermé). La seule source de vérité est le webhook signé, de serveur à serveur.

**2. Comment rends-tu un webhook idempotent ?**
Une table inbox avec un index unique sur `(provider, external_id)` et un `INSERT … ON CONFLICT DO NOTHING`. Un doublon insère 0 ligne, on répond 200 sans rien mettre en file. Le handler est lui aussi idempotent (événement déjà traité ignoré, paiement déjà appliqué reconnu).

**3. Pourquoi répondre 200 à un doublon et pas 409 ?**
Le prestataire réessaie tant qu'il ne reçoit pas un 2xx. La réponse est un accusé de réception ; « déjà reçu » est un succès.

**4. Pourquoi traiter le webhook de façon asynchrone ?**
Le prestataire attend une réponse rapide ; un traitement lent provoque des renvois et des traitements en parallèle. On enregistre et on met en file dans une seule transaction (le transport Messenger est dans la même base), puis un worker traite avec réessais.

**5. Que se passe-t-il si le paiement arrive après l'expiration de la réservation ?**
Sous verrou, la commande est relue : si la transition `pay` n'est plus possible, l'issue est `LateRefunded` et un remboursement est mis en file, avec une clé d'idempotence dérivée de la référence de paiement.

**6. À quoi sert une clé d'idempotence côté Stripe ?**
À pouvoir réessayer une requête qui crée quelque chose (session, remboursement) sans risquer de la créer deux fois : Stripe renvoie le résultat de la première requête portant la même clé.

**7. Comment vérifie-t-on une signature de webhook, et pourquoi `hash_equals` ?**
HMAC-SHA256 du corps brut (et du timestamp chez Stripe) avec un secret partagé, comparé en temps constant pour éviter les attaques temporelles ; le timestamp protège contre le rejeu tardif.

**8. Comment testes-tu tout ça sans vraie carte ?**
Un prestataire fake qui passe par le même tuyau, des tests qui signent eux-mêmes des webhooks Stripe, et Stripe CLI en mode test (`stripe listen`, carte 4242, `stripe events resend`).

## Résumé du module

- Le paiement passe par une interface `PaymentGateway` à quatre méthodes ; `PaymentGateways` (locator paresseux, `#[AutowireLocator]` + `#[AsTaggedItem]`) choisit la passerelle courante pour les nouveaux paiements et celle d'origine pour les remboursements.
- `StripeGateway` ouvre une Checkout Session avec `metadata.order_id`, un montant final unique, une durée minimale de 31 minutes et une clé d'idempotence. `FakeGateway` imite tout le parcours sans compte.
- La vérité vient du webhook signé. Le contrôleur vérifie la signature sur le corps brut, ignore les événements inutiles, et répond 200 même aux doublons.
- `PaymentInbox` insère la notification avec `ON CONFLICT DO NOTHING` et met `ProcessPaymentEvent` en file **dans la même transaction**.
- Le worker appelle `OrderLifecycle::confirmPayment()`, qui décide sous verrou entre six issues (`PaymentOutcome`) et met un remboursement en file si besoin.
- Deux niveaux d'idempotence : inbox (doublons du prestataire), handler (doublons de Messenger). Plus la clé `refund-<référence>` pour les remboursements.
- Les effets de bord des transitions (fermer la page, régler un événement annulé) sont des messages émis par `PaymentFollowUpListener`, dans la transaction de la transition.
- Tests : `runWorker()` joue le worker ; les webhooks sont signés par les tests. Stripe CLI permet de tout vérifier en mode test.

## Mémo des commandes

| Commande (depuis `api/`) | Rôle |
|---|---|
| `docker compose exec php bin/console doctrine:migrations:diff` | générer la migration `payment_events` |
| `docker compose exec php bin/console doctrine:migrations:migrate --no-interaction` | l'appliquer |
| `docker compose exec php bin/console debug:container --tag=App\\Payment\\PaymentGateway` | lister les passerelles |
| `docker compose exec php bin/console debug:router` | voir les routes checkout/refund/webhook |
| `docker compose --profile worker up -d` | démarrer le worker Messenger |
| `docker compose exec php bin/console messenger:failed:show` | voir les messages en échec |
| `docker compose exec php bin/console messenger:failed:retry` | les rejouer |
| `docker compose exec php bin/phpunit tests/Api/Payment` | tests du module |
| `stripe login` | lier Stripe CLI à ton compte |
| `stripe listen --forward-to localhost:8000/api/webhooks/stripe` | relayer les webhooks en local |
| `stripe events resend evt_…` | rejouer un événement (idempotence) |
| `stripe trigger checkout.session.completed` | tester la plomberie |

## Exercices

### Exercice 6.1 — Lire l'inbox ⭐

**Objectif** : savoir diagnostiquer un paiement en SQL.

**Consignes** :
1. Branche `git switch -c exo/6-1`.
2. Avec le fake, paie une commande, puis rejoue un webhook fake déjà envoyé (même `id`) avec `curl` en le signant toi-même.
3. Écris une requête SQL qui liste, pour chaque issue (`outcome`), le nombre d'événements et le montant total.

**Indice** : pour signer en Git Bash : `echo -n "$BODY" | openssl dgst -sha256 -hmac "change-me-fake-payment-secret"`.

**Vérification** : le rejeu renvoie `"duplicate":true` ; ta requête montre une seule ligne `paid`.

### Exercice 6.2 — Un test pour la commande inconnue ⭐

**Objectif** : couvrir l'issue `UnknownOrder`.

**Consignes** : ajoute à `PaymentTest` un test qui poste un webhook fake pour un UUID de commande qui n'existe pas, joue le worker, et vérifie l'issue enregistrée et qu'aucun remboursement n'est mis en file.

**Vérification** : `bin/phpunit --filter Unknown` est vert.

### Exercice 6.3 — Pourquoi l'ordre des `if` compte ⭐⭐

**Objectif** : comprendre l'arbre de décision.

**Consignes** : dans `confirmPayment()`, déplace temporairement le test `can('pay')` avant le test `getPaidAt()`. Lance `tests/Api/Payment`. Quel test casse, et quelle serait la conséquence en production ? Remets le code en place.

**Vérification** : tu sais expliquer l'échec en deux phrases.

### Exercice 6.4 — Signature avec timestamp pour le fake ⭐⭐

**Objectif** : se protéger du rejeu tardif, comme Stripe.

**Consignes** : modifie `FakeGateway` pour qu'il attende un en-tête `Fake-Signature: t=<timestamp>,v1=<hmac de "t.body">` et refuse un timestamp vieux de plus de 300 secondes. Adapte `sign()` et `postFake()`.

**Vérification** : un webhook daté d'il y a 10 minutes reçoit 400 ; les tests existants passent.

### Exercice 6.5 — Rembourser une commande gratuite ⭐⭐

**Objectif** : vérifier une branche de `refund()`.

**Consignes** : écris un test : commande gratuite (prix 0, payée immédiatement), l'organisateur la rembourse. Vérifie le statut `refunded`, les billets annulés, et que `runWorker()` ne traite **aucun** `RefundPayment`.

**Vérification** : le test passe, et tu peux dire quelle condition du code évite le virement.

### Exercice 6.6 — Réessai de remboursement ⭐⭐

**Objectif** : observer la stratégie de réessai.

**Consignes** : fais temporairement lever une `\RuntimeException` à `FakeGateway::refund()`. Avec le vrai worker (`--profile worker`), déclenche un remboursement. Observe les logs, puis `messenger:failed:show`. Retire l'exception et rejoue avec `messenger:failed:retry`.

**Vérification** : tu vois 4 tentatives (1 + 3 réessais) puis le message dans `failed`, puis son succès au rejeu.

### Exercice 6.7 — Lots dans `SettleCancelledEventHandler` ⭐⭐

**Objectif** : borner la mémoire du worker.

**Consignes** : modifie la boucle pour appeler `$this->entityManager->clear()` toutes les 100 commandes. Explique pourquoi c'est sans danger ici.

**Vérification** : `testCancellingAnEventSettlesAllItsOrders` passe toujours.

### Exercice 6.8 — Rapprochement des paiements orphelins ⭐⭐⭐

**Objectif** : construire un filet de sécurité opérationnel.

**Consignes** : crée une commande console `app:payments:stuck` qui liste les lignes de `payment_events` reçues il y a plus de 10 minutes et toujours non traitées (`processed_at IS NULL`), et qui, avec l'option `--requeue`, remet un `ProcessPaymentEvent` en file pour chacune. Ajoute un test.

**Indice** : `#[AsCommand]`, une requête DBAL, `MessageBusInterface`. Le handler étant idempotent, remettre en file est sans risque.

**Vérification** : le test crée une ligne non traitée ancienne, lance la commande avec `--requeue`, et constate que `runWorker()` la traite.

## Corrigés

### Corrigé 6.1

```bash
BODY='{"id":"evt_demo_1","orderId":"<ID>","paymentReference":"fake_pi_demo","amountCents":5000,"currency":"EUR"}'
SIG=$(echo -n "$BODY" | openssl dgst -sha256 -hmac "change-me-fake-payment-secret" | sed 's/^.* //')
curl -s -X POST http://localhost:8000/api/webhooks/fake -H "Content-Type: application/json" -H "Fake-Signature: $SIG" -d "$BODY"
curl -s -X POST http://localhost:8000/api/webhooks/fake -H "Content-Type: application/json" -H "Fake-Signature: $SIG" -d "$BODY"
```

Résultat attendu :

```text
{"received":true,"duplicate":false}
{"received":true,"duplicate":true}
```

```sql
SELECT outcome, COUNT(*) AS nb, SUM(amount_cents) / 100.0 AS total
FROM payment_events
GROUP BY outcome
ORDER BY nb DESC;
```

Mets bien le montant exact de ta commande, sinon l'issue sera `mismatch_refunded` (ce qui est aussi instructif). `-n` sur `echo` est indispensable : un retour à la ligne final changerait la signature.

### Corrigé 6.2

```php
    public function testPaymentForAnUnknownOrderIsRecordedButNotApplied(): void
    {
        [$client] = $this->pendingOrder();
        $unknown = (string) \Symfony\Component\Uid\Uuid::v7();

        $this->postFake($client, 'evt_ghost', $unknown, 'fake_pi_ghost', 5000);

        self::assertSame([ProcessPaymentEvent::class], self::runWorker(), 'no refund queued');
        self::assertSame('unknown_order', self::dbValue('SELECT outcome FROM payment_events'));
        self::assertSame('pending', self::dbValue('SELECT status FROM orders'));
    }
```

`UnknownOrder` ne fait pas partie de `needsRefund()` : on ne sait pas à quoi correspond ce paiement, c'est à un humain de regarder (le log est en `info`; on pourrait argumenter pour `warning`).

### Corrigé 6.3

Le test qui casse est `testASecondPaymentOfAPaidOrderIsRefunded` : la commande payée n'est plus `pending`, donc `can('pay')` est faux et le second paiement sort en `late_refunded` au lieu de `duplicate_refunded`. Plus grave, en production : un **rejeu du même paiement** (crash du worker entre les deux commits, section 10.1) donnerait `LateRefunded` et rembourserait un client dont la commande reste payée avec des billets valides. Il faut tester « déjà payée ? » en premier.

### Corrigé 6.4

```php
    private const int TOLERANCE = 300;

    public function parseWebhook(Request $request): PaymentNotification
    {
        $body = $request->getContent();
        $header = (string) $request->headers->get('Fake-Signature');
        if (1 !== preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m)
            || abs(time() - (int) $m[1]) > self::TOLERANCE
            || !hash_equals(hash_hmac('sha256', $m[1].'.'.$body, $this->secret), $m[2])) {
            throw new InvalidWebhook('Invalid fake webhook signature.');
        }
        // ... suite inchangée (json_decode, validation)
    }

    public function sign(string $body, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return \sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp.'.'.$body, $this->secret));
    }
```

`postFake()` n'a pas besoin de changer (il appelle `sign($body)`), et `FakePaymentProcessor` passe directement par l'inbox. Un test : `$gateway->sign($body, time() - 600)` → 400. En vrai projet, injecte `ClockInterface` plutôt que `time()` pour pouvoir figer l'heure.

### Corrigé 6.5

```php
    public function testRefundingAFreeOrderMovesNoMoney(): void
    {
        $ticketType = self::onSale(['priceCents' => 0]);
        $order = static::clientAs(UserFactory::createOne())
            ->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, 1]])])->toArray();
        self::assertSame('paid', $order['status']);

        static::clientAs(self::organizerOf($ticketType))->request('POST', '/api/orders/'.$order['id'].'/refund');
        self::assertResponseIsSuccessful();
        self::assertNotContains(RefundPayment::class, self::runWorker());
        self::assertSame('refunded', self::dbValue('SELECT status FROM orders'));
        self::assertSame('cancelled', self::dbValue('SELECT status FROM tickets'));
    }
```

C'est la condition `null !== $reference && null !== $provider && !$order->isFree()` qui évite le virement : une commande gratuite a `markPaid('free', null, …)`, donc pas de référence. (Selon ta version, d'autres messages, comme l'e-mail du Module 7, peuvent apparaître dans la liste : d'où `assertNotContains` plutôt que `assertSame`.)

### Corrigé 6.6

Logs du worker attendus (abrégés) :

```text
Error thrown while handling message App\Message\RefundPayment. Sending for retry #1 using 1000 ms delay.
... retry #2 using 3000 ms delay
... retry #3 using 9000 ms delay
Rejected message App\Message\RefundPayment will be sent to the failure transport
```

`messenger:failed:show` liste le message avec l'exception. Après correction, `docker compose exec php bin/console messenger:failed:retry` le rejoue (confirme avec `yes`). Sans risque de double virement chez un vrai prestataire grâce à la clé `refund-<référence>`.

### Corrigé 6.7

```php
        $settled = 0;
        foreach ($this->orders->findIdsByEventAndStatus($message->eventId, OrderStatus::holdingSeats()) as $orderId) {
            $order = $this->entityManager->find(Order::class, $orderId);
            if (null === $order) {
                continue;
            }

            match ($order->getStatus()) {
                OrderStatus::Paid => $this->lifecycle->refund($order),
                OrderStatus::Pending => $this->lifecycle->cancel($order),
                default => null,
            };
            if (0 === ++$settled % 100) {
                $this->entityManager->clear();
            }
        }
        $this->entityManager->clear();
```

Sans danger, car chaque commande a été entièrement flushée et commitée par `OrderLifecycle::locked()` avant le `clear()`, et la liste d'identifiants est un simple tableau d'UUID : aucun objet géré n'est réutilisé après le vidage. On ne réutilise pas non plus `$event` après la boucle.

### Corrigé 6.8

`api/src/Command/StuckPaymentsCommand.php` :

```php
<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\ProcessPaymentEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand('app:payments:stuck', 'Payment notifications received but never processed')]
final class StuckPaymentsCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('requeue', null, InputOption::VALUE_NONE, 'Queue them again');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM payment_events WHERE processed_at IS NULL AND received_at < :limit ORDER BY received_at',
            ['limit' => $this->clock->now()->modify('-10 minutes')],
            ['limit' => Types::DATETIME_IMMUTABLE],
        );

        foreach ($ids as $id) {
            $output->writeln((string) $id);
            if ($input->getOption('requeue')) {
                $this->bus->dispatch(new ProcessPaymentEvent(Uuid::fromString((string) $id)));
            }
        }
        $output->writeln(\sprintf('%d stuck notification(s).', \count($ids)));

        return Command::SUCCESS;
    }
}
```

Test (dans `PaymentTest`) : insère une ligne directement avec la `Connection` (`executeStatement`) (`received_at` = il y a 1 heure, `processed_at` nul, `order_id` d'une commande en attente au bon montant), lance la commande avec `CommandTester` (`['--requeue' => true]`), puis `self::assertSame([ProcessPaymentEvent::class], self::runWorker())` et vérifie que la commande est `paid`. Remettre en file est sûr parce que le handler ignore un événement déjà traité et que `confirmPayment()` reconnaît un paiement déjà appliqué : c'est l'idempotence qui rend ce genre d'outil de réparation possible.
