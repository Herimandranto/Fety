# Module 7 — Billets : PDF, QR codes, e-mail asynchrone et contrôle à l'entrée

> [!OBJECTIFS]
> À la fin de ce module, tu sauras :
> - générer un **QR code** (endroid/qr-code) et l'embarquer dans une page sous forme de *data URI* ;
> - produire un **PDF** à partir d'un template Twig avec **Dompdf**, en connaissant ses limites (CSS 2.1, polices, sécurité) ;
> - envoyer un **e-mail Twig** avec pièce jointe depuis un **handler Messenger**, et le voir dans **Mailpit** ;
> - écrire un **contrôle d'entrée atomique** : un billet ne passe qu'une fois, même scanné à la même seconde à deux portes (`TicketRepository::admit()`) ;
> - modéliser des résultats métier avec une enum qui porte son code HTTP (`ScanResult`) ;
> - placer des **contrôleurs Symfony classiques** à côté d'API Platform quand la réponse n'est pas du JSON-LD.
>
> **Prérequis** : Modules 2, 5 et 6 (+ Tome 1 : Twig, Mailer, tests). **Durée estimée** : 6 heures. **Commit de référence** : `e7c2391`.

## 1. Pourquoi cette étape ?

À la fin du Module 6, une commande payée possède des billets : `IssueTicketsListener` (Module 2) crée un `Ticket` par place lors de la transition `pay`, avec un code aléatoire. Mais le client ne les voit nulle part, et le jour J, l'organisateur n'a aucun moyen de les contrôler. Ce module ferme la boucle :

```text
  paiement confirmé (Module 6)
        |
        |  transition 'pay'
        v
  IssueTicketsListener --> tickets (code aléatoire, statut valid)
        |
  PaymentFollowUpListener::sendTickets() --> message SendOrderConfirmation (file)
                                                   |
                                                   v  worker
                                 SendOrderConfirmationHandler
                                   TicketPdfRenderer (Twig -> HTML -> Dompdf -> PDF)
                                     QrCodeGenerator (PNG en data URI)
                                   TemplatedEmail + pièce jointe --> Mailer --> Mailpit
        |
  le client : GET /api/me/tickets (JSON)  |  GET /api/orders/{id}/tickets.pdf
        |
  jour J : POST /api/events/{id}/scan {"code": "..."}
             TicketScanner --> TicketRepository::admit()  (UPDATE conditionnel)
             --> 200 admitted | 409 already_used / cancelled | 422 wrong_event | 404 unknown
```

Ce module est aussi l'occasion de sortir un peu d'API Platform. Jusqu'ici, presque tout passait par des ressources JSON-LD, des processors et des providers. Les billets apportent des besoins différents : un fichier binaire à télécharger, un e-mail à mettre en forme, une action « scanner » dont la réponse n'est pas une ressource. Tu vas voir que Symfony « classique » (contrôleurs, Twig, Mailer) et API Platform cohabitent sans friction dans le même projet, et qu'un développeur professionnel choisit l'outil selon le besoin plutôt que par habitude. En entretien, savoir dire « ici, un simple contrôleur est plus clair, et voilà pourquoi » montre que tu maîtrises le framework au lieu de le subir.

Enfin, c'est le module où le travail des modules précédents paie : la transition `pay` (Module 2), le transport Messenger en base et `runWorker()` (Modules 5 et 6), les voters (Module 4) et les mises à jour atomiques (Modules 2 et 5) sont réutilisés tels quels. Il y a peu de code nouveau, mais chaque ligne s'appuie sur une garantie déjà construite.

### 1.1 Les risques d'une version naïve

| Naïf | Problème | Fety |
|---|---|---|
| générer le PDF et envoyer l'e-mail dans le webhook | le webhook met 1 s au lieu de 50 ms ; Stripe réessaie ; SMTP en panne = paiement en erreur | message asynchrone, réessayé |
| e-mail envoyé avant le commit | e-mail de billets pour un paiement annulé (rollback) | message émis dans la transaction de `pay` |
| QR code contenant nom, place, prix | données personnelles lisibles, falsifiables | QR = code aléatoire seul ; le serveur décide |
| scan : `SELECT` puis `UPDATE` | deux portes admettent la même capture d'écran | un seul `UPDATE … WHERE status = 'valid'` |
| PDF accessible par simple id | n'importe qui télécharge les billets des autres | voter `ORDER_TICKETS` |
| erreur 500 au scan pour un billet invalide | l'agent ne sait pas quoi faire | résultat métier précis, un code HTTP par cas |

### 1.2 Vocabulaire

- **QR code** : code-barres en deux dimensions. Il encode un texte (ici 20 caractères hexadécimaux). Il a un **niveau de correction d'erreur** : une partie de l'image est redondante, ce qui permet de le lire même abîmé.
- **Data URI** : une image écrite directement dans l'attribut `src`, sous la forme `data:image/png;base64,iVBOR…`. Pas de fichier, pas de requête réseau.
- **Dompdf** : bibliothèque PHP qui transforme du HTML + CSS en PDF. Elle comprend le CSS 2.1 (tableaux, marges, polices) mais **pas** flexbox ni grid.
- **Mailpit** : faux serveur SMTP de développement. Il attrape tous les e-mails et les affiche dans une interface web (`http://localhost:8025`). Rien ne part vraiment.
- **`TemplatedEmail`** : e-mail Symfony dont le corps est un template Twig.
- **Mise à jour conditionnelle** (*conditional update*) : un `UPDATE … WHERE <condition sur l'état actuel>`. La base vérifie et modifie en une seule opération atomique ; le nombre de lignes modifiées dit si on a « gagné ».

### 1.3 Ce que tu vas créer

```bash
cd D:/Projects/fety-tuto
git switch -c etape-7-billets
```

| Ordre | Fichier | Rôle |
|---|---|---|
| 1 | `api/composer.json`, `config/bundles.php` | `twig/extra-bundle`, `twig/cssinliner-extra` |
| 2 | `api/.env`, `api/phpunit.dist.xml` | `MAILER_FROM`, mailer nul en test |
| 3 | `api/src/Ticketing/QrCodeGenerator.php` | QR → data URI |
| 4 | `api/templates/ticket/tickets.pdf.twig` | gabarit des billets |
| 5 | `api/src/Ticketing/TicketPdfRenderer.php` | HTML → PDF |
| 6 | `api/src/Message/SendOrderConfirmation.php` + handler | e-mail asynchrone |
| 7 | `api/templates/emails/order_confirmation.html.twig` | corps de l'e-mail |
| 8 | `api/src/EventListener/PaymentFollowUpListener.php` (modifié) | déclenchement sur `pay` |
| 9 | `api/src/Entity/Ticket.php` (modifié) + `TicketOwnerExtension` | `GET /api/me/tickets` |
| 10 | `api/src/Repository/TicketRepository.php` (modifié) | `admit()` atomique |
| 11 | `api/src/Ticketing/ScanResult.php`, `TicketScanner.php`, `Dto/Ticket/ScanTicketRequest.php` | le scan |
| 12 | `api/src/Controller/TicketController.php` + `OrderVoter` | PDF et scan |
| 13 | `api/tests/Api/Ticket/TicketTest.php` | tests |

Pour comparer :

```bash
cd D:/Projects/fety
git show e7c2391 --stat
```

Résultat attendu (fin) :

```text
 api/templates/ticket/tickets.pdf.twig              |  74 +++++
 api/tests/Api/Payment/PaymentTest.php              |   6 +-
 api/tests/Api/Ticket/TicketTest.php                | 161 ++++++++++
 25 files changed, 1106 insertions(+), 77 deletions(-)
```

## 2. Dépendances et configuration

`dompdf/dompdf` (`^3.1`) et `endroid/qr-code` (`^6.1`) sont dans `api/composer.json` depuis le bootstrap (Module 1). Ce commit ajoute deux extensions Twig :

```bash
cd D:/Projects/fety-tuto/api
docker compose exec php composer require twig/extra-bundle twig/cssinliner-extra
```

Résultat attendu (fin) :

```text
Symfony operations: 1 recipe (...)
  - Configuring twig/extra-bundle (>=v3.31.0): From auto-generated recipe
```

Flex enregistre le bundle dans `api/config/bundles.php` :

```php
    Twig\Extra\TwigExtraBundle\TwigExtraBundle::class => ['all' => true],
```

`twig/cssinliner-extra` fournit le filtre `inline_css`, qui servira pour l'e-mail (section 5).

Dans `api/.env`, à côté de `MAILER_DSN` :

```ini
###> symfony/mailer ###
MAILER_DSN=smtp://mailer:1025
# Sender of every e-mail (order confirmations...)
MAILER_FROM="Fety Billetterie <billets@fety.test>"
###< symfony/mailer ###
```

`MAILER_DSN=smtp://mailer:1025` pointe vers le conteneur Mailpit (service `mailer` de `api/compose.yaml`, rappel — Module 1). Son interface web est sur `http://localhost:8025`.

> [!ATTENTION]
> Piège réel : si le port 8025 est déjà pris par un autre Mailpit (celui d'un autre projet), le conteneur ne démarre pas. Le compose de Fety lit `MAILPIT_PORT` : `"${MAILPIT_PORT:-8025}:8025"`. Lance par exemple `MAILPIT_PORT=8026 docker compose up -d` et ouvre `http://localhost:8026`.

Enfin, dans `api/phpunit.dist.xml`, section `<php>` :

```xml
        <!-- compose sets MAILER_DSN for the container: tests must never send real mail -->
        <server name="MAILER_DSN" value="null://null" force="true" />
```

Pourquoi `force="true"` ? Parce que le conteneur a déjà une variable d'environnement `MAILER_DSN` (posée par compose) qui gagnerait sur `.env.test`. Le transport `null://null` n'envoie rien, mais Symfony **enregistre** les messages : les assertions `assertEmailCount()` fonctionnent.

## 3. Le QR code : `QrCodeGenerator`

Crée `api/src/Ticketing/QrCodeGenerator.php` :

```php
<?php

declare(strict_types=1);

namespace App\Ticketing;

use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

/**
 * The QR code holds the ticket code only (80 random bits): nothing personal,
 * nothing to tamper with — the scanner asks the server whether it is valid.
 */
final readonly class QrCodeGenerator
{
    public function dataUri(string $content, int $size = 280): string
    {
        // Medium correction: still readable on a cracked phone screen or a creased printout.
        $qrCode = new QrCode(data: $content, errorCorrectionLevel: ErrorCorrectionLevel::Medium, size: $size, margin: 8);

        return (new PngWriter())->write($qrCode)->getDataUri();
    }
}
```

### 3.1 Que mettre dans le QR code ?

C'est la vraie question de conception. Deux écoles :

| Approche | Contenu du QR | Avantage | Inconvénient |
|---|---|---|---|
| **référence opaque** (Fety) | `3F9A0C…` (code aléatoire) | rien à lire, rien à falsifier, révocable | le scanner doit joindre le serveur |
| **jeton signé** | JSON signé (nom, événement, date) | vérifiable hors ligne | données exposées, impossible à révoquer sans liste noire |

Fety choisit la référence opaque. Le code est créé dans le constructeur de `Ticket` (Module 2) :

```php
        $this->code = strtoupper(bin2hex(random_bytes(10)));
```

`random_bytes(10)` = 80 bits d'aléa cryptographique, soit 2⁸⁰ ≈ 10²⁴ possibilités : impossible à deviner en essayant. Le code n'a **aucune valeur en lui-même** ; c'est le serveur qui sait s'il est valide, utilisé ou annulé. Un billet remboursé est révoqué instantanément, sans rien réimprimer.

### 3.2 Les paramètres

- `ErrorCorrectionLevel::Medium` : environ 15 % de l'image peut être abîmée. `High` (30 %) donnerait un QR plus dense, plus difficile à lire sur un petit écran. Medium est le bon compromis pour un écran fissuré ou un papier plié.
- `margin: 8` : la **zone calme** (bordure blanche) autour du code ; sans elle, les lecteurs ont du mal à détecter les coins.
- `getDataUri()` renvoie `data:image/png;base64,…`. On peut l'insérer directement dans `<img src="…">` : pratique pour Dompdf, qui n'aura **aucun fichier** à aller chercher.

> [!ASTUCE]
> Pour vérifier rapidement : `docker compose exec php php -r 'require "vendor/autoload.php"; echo substr((new App\Ticketing\QrCodeGenerator())->dataUri("TEST"), 0, 30);'` doit afficher `data:image/png;base64,iVBORw0K`. (Le `vendor/autoload.php` charge les classes de l'application grâce à l'autoload PSR-4.)

Si tu vois `Unable to generate image: please check if the GD extension is enabled`, c'est que l'extension PHP **gd** manque dans l'image Docker : elle est installée par `api/Dockerfile` dans Fety (`install-php-extensions`), vérifie la tienne.

## 4. Le PDF : template Twig + Dompdf

### 4.1 Le gabarit `tickets.pdf.twig`

Crée `api/templates/ticket/tickets.pdf.twig` :

```twig
{# Rendered by App\Ticketing\TicketPdfRenderer (Dompdf: CSS 2.1, tables rather than flexbox). #}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Billets {{ order.reference }}</title>
    <style>
        @page { margin: 18mm 16mm; }
        body { font-family: "DejaVu Sans", sans-serif; color: #1c1917; font-size: 11pt; }
        .ticket { page-break-after: always; }
        .ticket:last-child { page-break-after: auto; }
        .brand { color: #ea580c; font-weight: bold; font-size: 13pt; letter-spacing: 2px; }
        .card { border: 2px solid #1c1917; border-radius: 10px; margin-top: 8mm; }
        .head { background: #1c1917; color: #fff; padding: 7mm 8mm; border-radius: 8px 8px 0 0; }
        .head h1 { margin: 0 0 2mm; font-size: 20pt; }
        .head p { margin: 0; color: #fed7aa; }
        .body { padding: 7mm 8mm; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; }
        .label { color: #78716c; font-size: 8pt; text-transform: uppercase; letter-spacing: 1px; margin-top: 4mm; }
        .value { font-size: 12pt; font-weight: bold; }
        .qr { text-align: center; width: 62mm; }
        .qr img { width: 58mm; height: 58mm; }
        .code { font-family: "DejaVu Sans Mono", monospace; font-size: 9pt; letter-spacing: 1px; }
        .footer { margin-top: 6mm; color: #78716c; font-size: 8pt; }
    </style>
</head>
<body>
{% for entry in tickets %}
    {% set ticket = entry.ticket %}
    <div class="ticket">
        <div class="brand">FETY</div>
        <div class="card">
            <div class="head">
                <h1>{{ event.title }}</h1>
                <p>
                    {{ event.startsAt|date('d/m/Y \\à H\\hi', event.timezone) }}
                    {% if event.venue %} · {{ event.venue.name }}, {{ event.venue.city }}{% endif %}
                </p>
            </div>
            <div class="body">
                <table>
                    <tr>
                        <td>
                            <div class="label">Titulaire</div>
                            <div class="value">{{ ticket.holderName ?? order.customer.fullName }}</div>

                            <div class="label">Billet</div>
                            <div class="value">{{ ticket.orderItem.label }}</div>

                            {% if event.venue %}
                                <div class="label">Lieu</div>
                                <div>{{ event.venue.name }}<br>{{ event.venue.address }}, {{ event.venue.city }}</div>
                            {% endif %}

                            <div class="label">Commande</div>
                            <div>{{ order.reference }} · billet {{ loop.index }}/{{ loop.length }}</div>
                        </td>
                        <td class="qr">
                            <img src="{{ entry.qr }}" alt="QR code">
                            <div class="code">{{ ticket.code }}</div>
                        </td>
                    </tr>
                </table>
            </div>
        </div>
        <p class="footer">
            Présentez ce QR code à l'entrée, imprimé ou sur votre téléphone. Il n'est valable qu'une fois :
            ne le partagez pas. Une pièce d'identité peut vous être demandée.
        </p>
    </div>
{% endfor %}
</body>
</html>
```

Ce qu'il faut remarquer :

- **Une page par billet** : `page-break-after: always` sur chaque `.ticket`, sauf le dernier (sinon page blanche finale). Chaque personne peut imprimer ou montrer sa page.
- **Mise en page par tableau** : Dompdf ne connaît pas flexbox. Deux colonnes côte à côte (infos / QR) = un `<table>` à deux `<td>`. Ça fait un peu années 2000, mais c'est ce qui marche.
- **Unités physiques** (`mm`, `pt`) : un PDF est un document imprimable, les pixels n'y ont pas de sens précis.
- **Police DejaVu Sans** : livrée avec Dompdf, elle contient les accents, `€`, `«`, `»`. Les polices PDF de base (Helvetica…) ne couvrent pas tout l'Unicode : sans DejaVu, tu verrais des `?` à la place de certains caractères.
- **Le fuseau horaire** : `date(…, event.timezone)`. Les dates sont stockées en UTC (Module 2) ; un concert à Antananarivo à 20 h s'affiche `20h00`, pas `17h00`. Le `\\à` et `\\h` échappent les lettres que `date()` interpréterait sinon comme des formats.
- **`ticket.code` en clair sous le QR** : si le QR est illisible, l'agent peut taper le code à la main (d'où la normalisation de la section 8).
- `loop.index`/`loop.length` : variables de boucle Twig, pour « billet 1/3 ».

### 4.2 Le service `TicketPdfRenderer`

Crée `api/src/Ticketing/TicketPdfRenderer.php` :

```php
<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Order;
use App\Enum\TicketStatus;
use Dompdf\Dompdf;
use Dompdf\Options;
use Twig\Environment;

/**
 * One A4 page per valid ticket of an order: event, holder, ticket type, QR code.
 * HTML (Twig) → PDF with Dompdf: designers edit a template, not PHP.
 */
final readonly class TicketPdfRenderer
{
    public function __construct(
        private Environment $twig,
        private QrCodeGenerator $qrCodes,
    ) {
    }

    public function render(Order $order): string
    {
        $tickets = array_values(array_filter(
            $order->getTickets(),
            static fn ($ticket): bool => TicketStatus::Valid === $ticket->getStatus(),
        ));

        $html = $this->twig->render('ticket/tickets.pdf.twig', [
            'order' => $order,
            'event' => $order->getEvent(),
            'tickets' => array_map(fn ($ticket): array => [
                'ticket' => $ticket,
                'qr' => $this->qrCodes->dataUri($ticket->getCode()),
            ], $tickets),
        ]);

        $options = (new Options())
            ->setDefaultFont('DejaVu Sans') // bundled font with €, « », accents
            ->setIsRemoteEnabled(false) // never fetch URLs found in the HTML
            ->setChroot([__DIR__]);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    public function filename(Order $order): string
    {
        return \sprintf('billets-%s.pdf', $order->getReference());
    }
}
```

Le pipeline en trois temps :

```text
  Order --(Twig render)--> HTML (avec <img src="data:image/png;base64,...">)
        --(Dompdf loadHtml/render)--> PDF binaire (string commençant par "%PDF-")
```

Points de sécurité et de qualité :

1. **Seuls les billets valides** sont imprimés. Un billet déjà utilisé ou annulé n'a rien à faire dans un PDF téléchargé après coup.
2. **`setIsRemoteEnabled(false)`** : Dompdf ne va **jamais** chercher une URL trouvée dans le HTML. Si un organisateur malveillant mettait `<img src="http://169.254.169.254/...">` dans le titre de son événement (Twig échappe le HTML, mais prudence), le serveur n'irait pas interroger le réseau interne. C'est une protection contre la **SSRF** (*Server-Side Request Forgery* : faire faire au serveur des requêtes à ta place). Nos QR codes sont des data URI : on n'a besoin d'aucune ressource distante.
3. **`setChroot([__DIR__])`** : Dompdf ne peut lire de fichiers locaux que sous `src/Ticketing`. Personne ne pourra lui faire inclure `/etc/passwd` ou `.env`.
4. **Le rendu renvoie une `string`** : le même service sert à la fois la pièce jointe de l'e-mail et le téléchargement HTTP. Une seule source de vérité pour le fichier.

> [!NOTE]
> Générer un PDF avec plusieurs QR codes prend quelques centaines de millisecondes. C'est acceptable au téléchargement (le client l'a demandé), mais pas dans un webhook. D'où l'e-mail asynchrone de la section suivante.

## 5. L'e-mail de confirmation, asynchrone

### 5.1 Le message et son déclenchement

Crée `api/src/Message/SendOrderConfirmation.php` :

```php
<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/** E-mail the customer their paid order with the PDF tickets attached. */
final readonly class SendOrderConfirmation
{
    public function __construct(
        public Uuid $orderId,
    ) {
    }
}
```

Route-le vers `async` dans `api/config/packages/messenger.yaml` :

```yaml
            App\Message\SettleCancelledEvent: async
            App\Message\SendOrderConfirmation: async
```

Et ajoute la méthode `sendTickets()` à `api/src/EventListener/PaymentFollowUpListener.php` (créé au Module 6) :

```php
    /**
     * Paid (or free) order: tickets by e-mail. Queued in the payment's
     * transaction: no e-mail for a payment that was rolled back.
     *
     * @param TransitionEvent<Order> $event
     */
    #[AsTransitionListener(workflow: 'order', transition: 'pay')]
    public function sendTickets(TransitionEvent $event): void
    {
        $this->bus->dispatch(new SendOrderConfirmation($event->getSubject()->getId()));
    }
```

(et le `use App\Message\SendOrderConfirmation;` en haut).

Le choix du point d'accroche est la vraie leçon :

- On s'accroche à la **transition `pay`**, pas au webhook Stripe, ni à `FakePaymentProcessor`, ni à `OrderPlacer`. Tous les chemins vers « payé » (Stripe, fake, commande gratuite) passent par cette transition : **un seul endroit** déclenche l'e-mail, comme un seul endroit (`IssueTicketsListener`) émet les billets.
- Le message est émis **pendant** la transition, donc dans la transaction de `OrderLifecycle::locked()` (ou de `OrderPlacer` pour les commandes gratuites). Le transport `async` étant une table de la même base, le message n'existe que si le paiement est commité.

```text
  BEGIN
    UPDATE orders SET status='paid'
    INSERT tickets ...                     (IssueTicketsListener)
    INSERT messenger_messages (SendOrderConfirmation)   (PaymentFollowUpListener)
  COMMIT   --> tout existe
  ROLLBACK --> rien n'existe, aucun e-mail "fantôme"
```

C'est le même raisonnement « outbox-lite » qu'au Module 6. Si tu envoyais l'e-mail directement (`$mailer->send()` dans le listener), il partirait **avant** le commit : un rollback ultérieur laisserait le client avec un e-mail de billets pour une commande non payée.

### 5.2 Le handler

Crée `api/src/MessageHandler/SendOrderConfirmationHandler.php` :

```php
<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Order;
use App\Message\SendOrderConfirmation;
use App\Ticketing\TicketPdfRenderer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

/**
 * Runs in the worker: PDF rendering (QR codes, Dompdf) takes a few hundred
 * milliseconds, the payment webhook must not wait for it.
 */
#[AsMessageHandler]
final readonly class SendOrderConfirmationHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TicketPdfRenderer $pdfRenderer,
        private MailerInterface $mailer,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
    ) {
    }

    public function __invoke(SendOrderConfirmation $message): void
    {
        $order = $this->entityManager->find(Order::class, $message->orderId);
        if (null === $order || null === $order->getPaidAt()) {
            return; // refunded meanwhile, or never paid: nothing to send
        }

        $customer = $order->getCustomer();
        $email = (new TemplatedEmail())
            ->from(Address::create($this->from))
            ->to(new Address($customer->getEmail(), $customer->getFullName()))
            ->subject(\sprintf('Vos billets — %s (%s)', $order->getEvent()->getTitle(), $order->getReference()))
            ->htmlTemplate('emails/order_confirmation.html.twig')
            ->context(['order' => $order, 'event' => $order->getEvent()])
            ->attach($this->pdfRenderer->render($order), $this->pdfRenderer->filename($order), 'application/pdf');

        $this->mailer->send($email);
    }
}
```

Détails :

- **On relit la commande** (message = identifiant, rappel du Module 6) et on vérifie qu'elle est toujours payée. Entre l'émission et le traitement, la commande a pu être remboursée.
- `Address::create('Fety Billetterie <billets@fety.test>')` sait analyser la forme « Nom <adresse> » de `MAILER_FROM`.
- `attach($contenu, $nomDeFichier, $type)` : la pièce jointe est le PDF en mémoire. Pas de fichier temporaire.
- `$this->mailer->send()` : comme `SendEmailMessage` est routé vers `async` (depuis le Module 5), Symfony Mailer **ne l'envoie pas** directement, il le met à son tour en file. D'où la séquence observée dans les tests : `[SendOrderConfirmation::class, SendEmailMessage::class]`. Le rendu du PDF et l'envoi SMTP sont deux étapes réessayées séparément : si le SMTP est en panne, on ne régénère pas le PDF à chaque tentative.

> [!ATTENTION]
> Le message `SendEmailMessage` mis en file contient l'e-mail **complet, PDF inclus** (sérialisé). Pour des commandes de dizaines de billets, cela peut faire des centaines de Ko dans la table `messenger_messages`. C'est acceptable ici ; à grande échelle, on enverrait l'e-mail de façon synchrone dans le handler (déjà asynchrone) avec un transport `sync` dédié.

> [!NOTE]
> **Idempotence ?** Si ce handler est rejoué (crash après `send()`), le client recevra deux e-mails. C'est un compromis assumé : un doublon d'e-mail est gênant, pas dangereux (les QR codes sont les mêmes). Un exercice te propose de l'éviter.

### 5.3 Le template de l'e-mail

Crée `api/templates/emails/order_confirmation.html.twig` :

```twig
{# Sent by App\MessageHandler\SendOrderConfirmationHandler. CSS is inlined: mail clients drop <style>. #}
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
        table { width: 100%; border-collapse: collapse; margin-top: 16px; }
        td { padding: 8px 0; border-bottom: 1px solid #e7e5e4; font-size: 14px; }
        .right { text-align: right; }
        .total td { font-weight: bold; border-bottom: none; }
    </style>
</head>
<body>
<div class="wrap">
    <div class="brand">FETY</div>
    <div class="card">
        <h1>Vos billets sont prêts, {{ order.customer.firstName }} !</h1>
        <p>
            <strong>{{ event.title }}</strong><br>
            {{ event.startsAt|date('d/m/Y \\à H\\hi', event.timezone) }}{% if event.venue %} · {{ event.venue.name }}, {{ event.venue.city }}{% endif %}
        </p>
        <p class="muted">Commande {{ order.reference }} — vos billets sont en pièce jointe (PDF, un QR code par personne).</p>

        <table>
            {% for item in order.items %}
                <tr>
                    <td>{{ item.quantity }} × {{ item.label }}</td>
                    <td class="right">{{ (item.lineTotalCents / 100)|number_format(2, ',', ' ') }} {{ order.currency }}</td>
                </tr>
            {% endfor %}
            {% if order.discountCents > 0 %}
                <tr>
                    <td>Code promo {{ order.promoCodeLabel }}</td>
                    <td class="right">−{{ (order.discountCents / 100)|number_format(2, ',', ' ') }} {{ order.currency }}</td>
                </tr>
            {% endif %}
            <tr class="total">
                <td>Total payé</td>
                <td class="right">{{ (order.totalCents / 100)|number_format(2, ',', ' ') }} {{ order.currency }}</td>
            </tr>
        </table>
    </div>
    <p class="muted">Chaque QR code n'est valable qu'une seule fois à l'entrée. Ne les publiez pas sur les réseaux sociaux.</p>
</div>
</body>
</html>
{% endapply %}
```

`{% apply inline_css %}` est la raison d'être de `twig/cssinliner-extra`. Beaucoup de clients mail (Gmail en tête) **suppriment** la balise `<style>`. Le filtre recopie chaque règle CSS dans un attribut `style="…"` sur chaque élément concerné : `<td class="right">` devient `<td class="right" style="padding: 8px 0; … text-align: right;">`. Tu écris du CSS normal, le client mail reçoit du CSS en ligne.

Note les montants : stockés en centimes (entiers, jamais de flottants pour l'argent — Module 2), divisés par 100 seulement à l'affichage, formatés à la française (`25,00 EUR`).

### 5.4 Point de contrôle : voir l'e-mail dans Mailpit

Démarre le worker, puis crée une commande **gratuite** (prix 0 : elle passe `paid` immédiatement, voir `OrderPlacer`, Module 5) ou paie une commande avec le fake :

```bash
cd D:/Projects/fety-tuto/api
docker compose --profile worker up -d
docker compose logs -f worker
```

Dans les logs, tu dois voir passer `SendOrderConfirmation` puis `SendEmailMessage`. Ouvre `http://localhost:8025` : l'e-mail « Vos billets — … » est là, avec `billets-<référence>.pdf` en pièce jointe. Ouvre le PDF et scanne un QR code avec ton téléphone : il affiche le code de 20 caractères.

Si rien n'arrive : vérifie que le worker consomme bien `async` (`messenger:consume async …` dans `api/compose.yaml`), puis regarde `docker compose exec php bin/console messenger:failed:show`.

## 6. « Mes billets » : `Ticket` devient une ressource en lecture seule

Le client veut voir ses billets dans l'application (Module 10), pas seulement dans l'e-mail. On expose `Ticket` avec API Platform, **en lecture seule** : un billet est créé par la transition `pay` et consommé par le scan, jamais par un `POST`/`PATCH` de l'API.

### 6.1 L'attribut `#[ApiResource]`

Dans `api/src/Entity/Ticket.php` :

```php
/**
 * One admission. The QR code printed on the PDF encodes $code;
 * scanning it at the entrance marks the ticket as used (only once).
 *
 * Read-only resource: tickets are issued by the "pay" transition and
 * consumed by the scan endpoint (TicketController::scan).
 */
#[ORM\Entity(repositoryClass: TicketRepository::class)]
#[ORM\Table(name: 'tickets')]
#[ORM\Index(name: 'idx_ticket_event_status', columns: ['event_id', 'status'])]
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/me/tickets',
            description: 'Les billets de l\'utilisateur connecté (le code est le contenu du QR code).',
            security: "is_granted('ROLE_USER')",
            order: ['issuedAt' => 'DESC', 'id' => 'ASC'],
            name: TicketOwnerExtension::MY_TICKETS,
        ),
        new Get(security: "object.getOrder().getCustomer() == user or is_granted('EVENT_MANAGE', object.getEvent())"),
    ],
    // order:read brings the event summary (title, dates...) along.
    normalizationContext: ['groups' => ['ticket:read', 'order:read']],
)]
class Ticket
```

- **Deux opérations seulement** : la collection « mes billets » et la lecture d'un billet. Pas de `Post`, `Patch`, `Delete` : API Platform ne génère pas ces routes.
- `uriTemplate: '/me/tickets'` : une collection **filtrée sur l'utilisateur connecté**. Le filtrage n'est pas dans l'URL (pas de `?customer=…` manipulable) mais dans une extension Doctrine (section 6.2).
- `order: ['issuedAt' => 'DESC', 'id' => 'ASC']` : tri par défaut, avec l'id en second critère pour un ordre **stable** (deux billets émis à la même seconde ne changent pas de place d'une page à l'autre).
- La sécurité du `Get` est une expression : le client de la commande, ou quelqu'un qui gère l'événement (voter `EVENT_MANAGE`, Module 4).
- Le groupe `order:read` en plus de `ticket:read` : l'entité `Event` expose déjà son résumé (titre, dates…) dans `order:read` (Module 5). En réutilisant ce groupe, la réponse inclut l'événement sans redéclarer ses champs.

> [!DANS-LE-CODE]
> Au commit `e7c2391`, ce commentaire citait `TicketScanController`, alors que le contrôleur réel s'appelle `TicketController` (section 9) : la classe avait été renommée en cours de route. Corrigé depuis. Un commentaire qui ment est un petit bug : vérifier que les commentaires suivent les renommages est un bon réflexe de revue de code.

Les champs exposés sont marqués `#[Groups(['ticket:read'])]` : `id`, `event`, `code`, `holderName`, `status`, `usedAt`, `issuedAt`. Et deux **propriétés calculées** par des getters :

```php
    public function getOrder(): Order
    {
        return $this->orderItem->getOrder();
    }

    #[Groups(['ticket:read'])]
    public function getTicketTypeLabel(): string
    {
        return $this->orderItem->getLabel();
    }

    #[Groups(['ticket:read'])]
    public function getOrderReference(): string
    {
        return $this->getOrder()->getReference();
    }
```

Un `#[Groups]` sur une méthode `getXxx()` expose un champ `xxx` dans le JSON. Le front reçoit `ticketTypeLabel: "VIP"` sans devoir naviguer dans `orderItem`. `scannedBy` (l'agent) n'est **pas** exposé : le client n'a pas à savoir qui l'a contrôlé.

> [!ATTENTION]
> Le `code` est exposé au client : c'est **son** droit d'entrée (il en a besoin pour afficher le QR dans l'app). Mais c'est une donnée sensible : quiconque connaît le code peut entrer à sa place. D'où la règle du voter `ORDER_TICKETS` (section 9.1) : même l'organisateur ne télécharge pas le PDF.

### 6.2 L'extension Doctrine `TicketOwnerExtension`

Rappel — Module 4 : une **extension Doctrine** d'API Platform modifie la requête (QueryBuilder) de toutes les collections, avant exécution. On l'utilise ici pour ne renvoyer que les billets de l'utilisateur connecté. Crée `api/src/Doctrine/Extension/TicketOwnerExtension.php` :

```php
<?php

declare(strict_types=1);

namespace App\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Ticket;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * GET /api/me/tickets: tickets of the connected user's orders.
 */
final readonly class TicketOwnerExtension implements QueryCollectionExtensionInterface
{
    public const string MY_TICKETS = 'me_tickets';

    public function __construct(
        private Security $security,
    ) {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (Ticket::class !== $resourceClass || self::MY_TICKETS !== $operation?->getName()) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $item = $queryNameGenerator->generateJoinAlias('item');
        $order = $queryNameGenerator->generateJoinAlias('order');
        $customer = $queryNameGenerator->generateParameterName('customer');

        $queryBuilder
            ->innerJoin(\sprintf('%s.orderItem', $alias), $item)
            ->innerJoin(\sprintf('%s.order', $item), $order)
            ->andWhere(\sprintf('%s.customer = :%s', $order, $customer))
            ->setParameter($customer, $this->security->getUser());
    }
}
```

- La constante `MY_TICKETS` est **partagée** entre l'opération (`name:`) et l'extension : pas de chaîne magique dupliquée, une faute de frappe devient une erreur PHP.
- L'extension ne s'applique qu'à **cette** opération. Si un jour une collection admin de tous les billets est ajoutée, elle ne sera pas filtrée par erreur.
- `generateJoinAlias()` / `generateParameterName()` produisent des noms uniques (`item_a1`, `customer_p2`…) : on ne risque pas d'entrer en collision avec un alias posé par un filtre ou une autre extension.
- `ticket → orderItem → order → customer` : deux jointures. Le billet a aussi une colonne `event` dénormalisée (Module 2) pour que le **scan** soit une seule recherche indexée ; pour « mes billets », les jointures suffisent.

### 6.3 Point de contrôle

```bash
curl -s http://localhost:8000/api/me/tickets -H "Authorization: Bearer <JWT>" -H "Accept: application/json"
```

Résultat attendu (abrégé) :

```text
[{"id":"0193...","event":{"title":"...", ...},"code":"3F9A0C51D2E47B88A1C0",
  "holderName":"Lova Rakoto","status":"valid","usedAt":null,"issuedAt":"...",
  "ticketTypeLabel":"Fosse","orderReference":"FETY-..."}]
```

## 7. Le contrôle d'entrée : le problème de la double admission

Jour J, 19 h 55. Trois portes, trois agents avec un téléphone. Rado a payé un billet ; il fait une capture d'écran de son QR code et l'envoie à son cousin. Les deux se présentent **en même temps** à deux portes différentes.

### 7.1 La version naïve

```php
// NE PAS FAIRE
$ticket = $repository->findOneByCode($code);
if ($ticket->getStatus() === TicketStatus::Valid) {
    $ticket->markUsed($staff, $now);
    $entityManager->flush();
    return 'admitted';
}
return 'already_used';
```

```text
  Porte A                                Porte B
  SELECT ... WHERE code='3F9A'           
    -> status = valid                    SELECT ... WHERE code='3F9A'
                                           -> status = valid
  UPDATE tickets SET status='used'       
  -> "Entrée validée"                    UPDATE tickets SET status='used'
                                         -> "Entrée validée"   (!!!)
```

Deux personnes entrent avec un seul billet. C'est encore le *check-then-act* du Module 6 : entre la lecture et l'écriture, le monde a changé. La méthode `Ticket::markUsed()` existe bien (et refuse un billet non valide), mais elle travaille sur un objet **en mémoire**, potentiellement périmé.

On a vu au Module 5 deux façons de s'en sortir : le verrou pessimiste (`SELECT … FOR UPDATE`) et la **mise à jour atomique**. Pour le scan, c'est la seconde, la plus simple et la plus rapide.

### 7.2 `TicketRepository::admit()`

Dans `api/src/Repository/TicketRepository.php` :

```php
    public function findOneByCode(string $code): ?Ticket
    {
        return $this->findOneBy(['code' => self::normalize($code)]);
    }

    /**
     * Marks the ticket used if — and only if — it is valid and for this event.
     *
     * One conditional UPDATE: two gates scanning the same screenshot at the
     * same second cannot both admit it, the database lets exactly one through.
     *
     * @return bool true when this call admitted the ticket
     */
    public function admit(string $code, Event $event, User $staff, \DateTimeImmutable $at): bool
    {
        $affected = $this->getEntityManager()->createQuery(
            'UPDATE '.Ticket::class.' t
             SET t.status = :used, t.usedAt = :at, t.scannedBy = :staff
             WHERE t.code = :code AND t.event = :event AND t.status = :valid'
        )
            ->setParameter('used', TicketStatus::Used->value)
            ->setParameter('valid', TicketStatus::Valid->value)
            ->setParameter('at', $at, Types::DATETIME_IMMUTABLE)
            ->setParameter('staff', $staff->getId(), UuidType::NAME)
            ->setParameter('event', $event->getId(), UuidType::NAME)
            ->setParameter('code', self::normalize($code))
            ->execute();

        return 1 === $affected;
    }

    /** Hand-typed codes: case and spaces do not matter. */
    private static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', $code) ?? '');
    }
```

La condition **est** dans la requête : `WHERE … AND t.status = :valid`. PostgreSQL exécute ce `UPDATE` ligne par ligne avec un verrou implicite sur la ligne modifiée :

```text
  Porte A                                       Porte B
  UPDATE ... WHERE code='3F9A'                  UPDATE ... WHERE code='3F9A'
        AND status='valid'                            AND status='valid'
  -> verrouille la ligne, status := used        -> attend le verrou de A
  COMMIT -> 1 ligne modifiée -> ADMIS
                                                -> réévalue : status = used
                                                -> la condition est fausse
                                                -> 0 ligne modifiée -> REFUSÉ
```

Le nombre de lignes affectées (`1` ou `0`) dit qui a gagné. Pas de transaction explicite, pas de verrou à gérer, une seule requête : c'est le mécanisme le plus robuste qui soit pour un « une seule fois ».

> [!NOTE]
> Ce comportement (la seconde requête réévalue la condition après l'attente) est celui de PostgreSQL au niveau d'isolation par défaut, `READ COMMITTED`. C'est la même mécanique que la réservation de places `reserve()` du Module 2 (`UPDATE … SET sold = sold + :n WHERE sold + :n <= capacity`).

Trois détails :

- **`t.event = :event`** fait partie de la condition : un billet d'un autre événement n'est jamais admis, même valide.
- **Les types des paramètres** (`Types::DATETIME_IMMUTABLE`, `UuidType::NAME`) : une requête DQL `UPDATE` ne passe pas par les métadonnées des entités pour convertir les valeurs ; on indique les types à la main. Les enums sont passées par leur `->value`.
- **La normalisation** : un agent qui tape le code à la main peut écrire `3f9a 0c51…`. `normalize()` supprime les espaces et met en majuscules, à la fois dans `admit()` et `findOneByCode()`. (Avant ce commit, `findOneByCode()` faisait seulement `strtoupper(trim())`.)

### 7.3 Les résultats possibles : `ScanResult`

Un « non » ne suffit pas à l'agent. Billet déjà utilisé ? Peut-être une fraude, appeler la sécurité. Billet d'un autre événement ? Le client s'est trompé de soir, le renvoyer poliment. Crée `api/src/Ticketing/ScanResult.php` :

```php
<?php

declare(strict_types=1);

namespace App\Ticketing;

/**
 * What the door staff's scanner shows. Each case maps to its own HTTP status
 * so a scanner app can colour the screen from the status code alone.
 */
enum ScanResult: string
{
    case Admitted = 'admitted';
    case AlreadyUsed = 'already_used';
    case Cancelled = 'cancelled';
    /** Genuine ticket, but for another event (or another date of a tour). */
    case WrongEvent = 'wrong_event';
    case Unknown = 'unknown';

    public function httpStatus(): int
    {
        return match ($this) {
            self::Admitted => 200,
            self::AlreadyUsed, self::Cancelled => 409,
            self::WrongEvent => 422,
            self::Unknown => 404,
        };
    }

    public function message(): string
    {
        return match ($this) {
            self::Admitted => 'Entrée validée.',
            self::AlreadyUsed => 'Billet DÉJÀ UTILISÉ.',
            self::Cancelled => 'Billet annulé (commande remboursée ou événement annulé).',
            self::WrongEvent => 'Billet valide mais pour un autre événement.',
            self::Unknown => 'Billet inconnu.',
        };
    }
}
```

Une **enum riche** : elle porte sa valeur (pour le JSON), son code HTTP et son message. `match` sans branche `default` : si tu ajoutes un cas sans compléter les `match`, PHP lève une erreur `UnhandledMatchError` et PHPStan te prévient avant même l'exécution. C'est le **contrôle d'exhaustivité**.

Le choix des codes HTTP suit la sémantique :

| Résultat | Code | Pourquoi |
|---|---|---|
| `admitted` | 200 | succès |
| `already_used`, `cancelled` | 409 Conflict | la ressource existe, mais son **état** empêche l'action |
| `wrong_event` | 422 Unprocessable | la requête est bien formée mais ne s'applique pas à cet événement |
| `unknown` | 404 Not Found | aucun billet avec ce code |

« So a scanner app can colour the screen from the status code alone » : une appli de scan peut afficher vert pour 200, rouge pour 409, orange pour 422/404, sans même lire le corps.

### 7.4 `TicketScanner` : admettre d'abord, expliquer ensuite

Crée `api/src/Ticketing/TicketScanner.php` :

```php
<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Event;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketStatus;
use App\Repository\TicketRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Admission control: first try to admit (atomic), then, if refused,
 * explain why so the staff knows whether to call security or a manager.
 */
final readonly class TicketScanner
{
    public function __construct(
        private TicketRepository $tickets,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{ScanResult, Ticket|null}
     */
    public function scan(string $code, Event $event, User $staff): array
    {
        $admitted = $this->tickets->admit($code, $event, $staff, $this->clock->now());

        $ticket = $this->tickets->findOneByCode($code);
        if (null !== $ticket) {
            // admit() is a DQL UPDATE: an already loaded entity would be stale.
            $this->entityManager->refresh($ticket);
        }

        $result = match (true) {
            $admitted => ScanResult::Admitted,
            null === $ticket => ScanResult::Unknown,
            $ticket->getEvent() !== $event => ScanResult::WrongEvent,
            TicketStatus::Used === $ticket->getStatus() => ScanResult::AlreadyUsed,
            default => ScanResult::Cancelled,
        };

        // Do not reveal details of another event's ticket.
        return [$result, ScanResult::WrongEvent === $result ? null : $ticket];
    }
}
```

L'ordre « **agir d'abord, lire ensuite** » est l'inverse du réflexe naïf, et c'est tout l'intérêt. La décision (admis ou non) est prise **atomiquement** par la base. La lecture qui suit ne sert qu'à **expliquer** un refus, pas à décider. Même si la lecture est périmée d'une milliseconde, aucune double admission n'est possible.

Le piège du `refresh()` : une requête DQL `UPDATE` modifie la base **sans** passer par l'*identity map* de Doctrine (le cache des entités déjà chargées). Si le billet avait déjà été chargé dans la même requête, `findOneByCode()` renverrait l'objet en mémoire, avec l'ancien statut `valid`. On le recharge explicitement. C'est le même genre de piège que `find()` avec verrou au Module 5.

`match (true)` : chaque branche est une condition, la première vraie gagne. Lisible comme un tableau de décision.

Enfin, **ne rien révéler** d'un billet d'un autre événement : un organisateur pourrait sinon scanner des codes au hasard pour obtenir les noms des clients d'un concurrent. On renvoie `ticket: null` pour `WrongEvent`.

### 7.5 Le DTO d'entrée `ScanTicketRequest`

Crée `api/src/Dto/Ticket/ScanTicketRequest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Dto\Ticket;

use Symfony\Component\Validator\Constraints as Assert;

/** Body of POST /api/events/{id}/scan: the content of the QR code (or the typed code). */
final readonly class ScanTicketRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 64)]
        public string $code = '',
    ) {
    }
}
```

`Length(max: 64)` évite qu'on envoie un texte de 10 Mo à la requête SQL. La valeur par défaut `''` permet à `NotBlank` de produire une belle erreur 422 si le champ est absent, plutôt qu'une erreur de dénormalisation.

## 8. Les contrôleurs Symfony classiques : `TicketController`

### 8.1 Pourquoi pas API Platform ?

API Platform excelle pour des **ressources** JSON-LD (lire, créer, modifier des objets). Ici, on a deux besoins qui n'en sont pas :

- un **fichier PDF** binaire en réponse ;
- une **action** (« scanner ») dont la réponse est un résultat métier avec un code HTTP variable, pas une ressource.

On pourrait tordre API Platform (output DTO, processor, format personnalisé), mais un contrôleur Symfony de 20 lignes est plus clair. Les deux cohabitent sans problème : les routes `/api/...` des contrôleurs passent par le même pare-feu JWT.

### 8.2 Le contrôleur

Crée `api/src/Controller/TicketController.php` :

```php
<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Ticket\ScanTicketRequest;
use App\Entity\Event;
use App\Entity\Order;
use App\Entity\User;
use App\Ticketing\TicketPdfRenderer;
use App\Ticketing\TicketScanner;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Non-JSON-LD endpoints around tickets: a PDF download and the door scanner.
 * Plain controllers, thin: the work is done by App\Ticketing services.
 */
final class TicketController extends AbstractController
{
    /** The PDF tickets of a paid order (same file as the e-mail attachment). */
    #[Route('/api/orders/{id}/tickets.pdf', name: 'api_order_tickets_pdf', methods: ['GET'])]
    #[IsGranted('ORDER_TICKETS', 'order')]
    public function pdf(#[MapEntity(id: 'id')] Order $order, TicketPdfRenderer $renderer): Response
    {
        if (null === $order->getPaidAt() || [] === $order->getTickets()) {
            throw new ConflictHttpException('Les billets sont disponibles une fois la commande payée.');
        }

        return new Response($renderer->render($order), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $renderer->filename($order)),
            // Personal document: never in a shared cache.
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Door control for an event (its organizer or an admin).
     * 200 admitted · 409 already used / cancelled · 422 other event · 404 unknown.
     */
    #[Route('/api/events/{id}/scan', name: 'api_event_scan', methods: ['POST'])]
    #[IsGranted('EVENT_MANAGE', 'event')]
    public function scan(
        #[MapEntity(id: 'id')] Event $event,
        #[MapRequestPayload] ScanTicketRequest $request,
        #[CurrentUser] User $staff,
        TicketScanner $scanner,
    ): JsonResponse {
        [$result, $ticket] = $scanner->scan($request->code, $event, $staff);

        return $this->json([
            'result' => $result->value,
            'message' => $result->message(),
            'ticket' => null === $ticket ? null : [
                'code' => $ticket->getCode(),
                'holderName' => $ticket->getHolderName(),
                'ticketType' => $ticket->getTicketTypeLabel(),
                'orderReference' => $ticket->getOrderReference(),
                'status' => $ticket->getStatus()->value,
                'usedAt' => $ticket->getUsedAt()?->format(\DATE_ATOM),
            ],
        ], $result->httpStatus());
    }
}
```

Les attributs modernes de Symfony font tout le travail d'infrastructure :

| Attribut | Rôle |
|---|---|
| `#[MapEntity(id: 'id')]` | charge l'entité depuis `{id}` ; 404 si absente |
| `#[IsGranted('ORDER_TICKETS', 'order')]` | appelle le voter avec l'argument `$order` ; 403 sinon |
| `#[MapRequestPayload]` | désérialise le JSON du corps dans le DTO **et le valide** ; 422 sinon |
| `#[CurrentUser]` | injecte l'utilisateur connecté |

Le contrôleur ne contient **aucune** logique métier : il traduit HTTP ↔ services. C'est le sens de « *Plain controllers, thin* ».

Sur la réponse PDF :

- `HeaderUtils::makeDisposition(ATTACHMENT, 'billets-FETY-123.pdf')` produit un en-tête `Content-Disposition: attachment; filename=billets-FETY-123.pdf` correctement échappé (accents, guillemets). Le navigateur propose le téléchargement.
- `Cache-Control: private, no-store` : un document personnel ne doit **jamais** être stocké par un proxy ou un CDN partagé. Sinon, le PDF de Rado pourrait être servi à quelqu'un d'autre.
- **409** si la commande n'est pas payée : la ressource existe, mais son état ne permet pas l'action. Cohérent avec `ScanResult`.

Sur le scan, le code HTTP de la réponse vient de `$result->httpStatus()` : **un refus n'est pas une exception**. C'est une réponse métier normale, avec un corps utile pour l'agent.

### 8.3 Qui a le droit ? `OrderVoter` et `EVENT_MANAGE`

Dans `api/src/Security/Voter/OrderVoter.php`, ajoute l'attribut `ORDER_TICKETS` :

```php
    public const string TICKETS = 'ORDER_TICKETS';

    // supports() : ajouter self::TICKETS à la liste

        return match ($attribute) {
            self::VIEW => $isCustomer || $managesEvent(),
            self::CANCEL, self::PAY => $isCustomer,
            self::REFUND => $managesEvent(),
            self::TICKETS => $isCustomer || $this->accessDecisionManager->decide($token, ['ROLE_ADMIN']),
            default => false,
        };
```

Compare `VIEW` et `TICKETS` : l'organisateur peut **voir** la commande (service client : « oui, votre commande est bien payée »), mais pas **télécharger les QR codes**. Les QR codes sont des droits d'entrée ; un organisateur (ou un de ses employés indélicats) qui les récupère pourrait les revendre. Principe du **moindre privilège** : chaque rôle reçoit le strict nécessaire.

Le scan utilise `EVENT_MANAGE` (voter du Module 4) : l'organisateur de l'événement ou un admin. Un client ne peut pas se scanner lui-même.

> [!NOTE]
> Dans un vrai déploiement, on créerait un rôle « agent d'accueil » limité au scan d'un événement donné. Fety garde le modèle simple (l'organisateur scanne), c'est un bon sujet pour le Module 12.

### 8.4 Point de contrôle : scanner à la main

```bash
CODE=$(docker compose exec -T database psql -U app -d fety -tAc "SELECT code FROM tickets LIMIT 1")
curl -s -X POST http://localhost:8000/api/events/<EVENT_ID>/scan \
  -H "Authorization: Bearer <JWT_ORGANISATEUR>" -H "Content-Type: application/json" \
  -d "{\"code\":\"$CODE\"}"
```

Premier appel :

```text
{"result":"admitted","message":"Entrée validée.","ticket":{"code":"...","status":"used",...}}
```

Deuxième appel, même code :

```text
{"result":"already_used","message":"Billet DÉJÀ UTILISÉ.","ticket":{...,"status":"used","usedAt":"..."}}
```

Ajoute `-i` à `curl` pour voir le statut `HTTP/1.1 409 Conflict`.

## 9. Tester ce qu'on a construit

### 9.1 Les commandes gratuites, raccourci de test

Pour avoir de vrais billets sans passer par le paiement, `TicketTest` utilise des commandes **gratuites**, payées immédiatement par `OrderPlacer` :

```php
    /**
     * A free order is paid at once: quickest way to get real tickets.
     *
     * @return array<string, mixed>
     */
    private function paidOrder(User $customer, TicketType $ticketType, int $quantity): array
    {
        self::assertSame(0, $ticketType->getPriceCents(), 'use a free ticket type');
        $order = static::clientAs($customer)
            ->request('POST', '/api/orders', ['json' => self::cart([[$ticketType, $quantity]])])
            ->toArray();
        self::assertSame('paid', $order['status']);

        return $order;
    }
```

Le test hérite de `CheckoutTestCase` : il dispose de `runWorker()`, `dbValue()`, `onSale()`, `organizerOf()`, `eventOf()` (Module 6).

### 9.2 L'e-mail avec son PDF

```php
    public function testPaidOrderSendsTheTicketsByEmailAsPdf(): void
    {
        $customer = UserFactory::createOne(['email' => 'rado@example.com', 'firstName' => 'Rado']);
        $order = $this->paidOrder($customer, self::onSale(['priceCents' => 0, 'name' => 'Invitation']), 2);

        self::assertSame([SendOrderConfirmation::class, SendEmailMessage::class], self::runWorker());

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        \assert($email instanceof Email);
        self::assertEmailAddressContains($email, 'To', 'rado@example.com');
        self::assertEmailHeaderSame($email, 'Subject', \sprintf('Vos billets — %s (%s)', $order['event']['title'], $order['reference']));
        self::assertEmailHtmlBodyContains($email, 'Vos billets sont prêts, Rado');
        self::assertEmailHtmlBodyContains($email, '2 × Invitation');
        self::assertEmailAttachmentCount($email, 1);

        $pdf = $email->getAttachments()[0];
        self::assertSame('billets-'.$order['reference'].'.pdf', $pdf->getFilename());
        self::assertStringStartsWith('%PDF-', $pdf->getBody());
    }
```

- `runWorker()` renvoie exactement deux messages : notre message, puis le `SendEmailMessage` que Mailer a mis en file. Le second est traité par la boucle `while` de `runWorker()`, donc l'e-mail est réellement « envoyé » au transport `null://`.
- `assertEmailCount()`, `getMailerMessage()`… sont fournis par `MailerAssertionsTrait` (inclus dans les tests web de Symfony). Ils lisent les e-mails enregistrés pendant la requête… ou pendant `runWorker()`.
- `%PDF-` : tout fichier PDF commence par ces 5 octets (le **nombre magique**). Tester le contenu visuel d'un PDF est difficile ; vérifier que c'est bien un PDF et qu'il a le bon nom est le bon niveau de test.

### 9.3 Le scan, une seule fois

```php
    public function testDoorScanAdmitsATicketOnlyOnce(): void
    {
        $ticketType = self::onSale(['priceCents' => 0, 'name' => 'VIP']);
        $this->paidOrder(UserFactory::createOne(['firstName' => 'Mialy', 'lastName' => 'R.']), $ticketType, 1);
        $code = (string) self::dbValue('SELECT code FROM tickets');
        $staff = static::clientAs(self::organizerOf($ticketType));
        $scanUrl = '/api/events/'.self::eventOf($ticketType)->getId().'/scan';

        $staff->request('POST', $scanUrl, ['json' => ['code' => ' '.strtolower($code).' ']]);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonContains(['result' => 'admitted', 'ticket' => ['holderName' => 'Mialy R.', 'ticketType' => 'VIP']]);

        // Same QR code shown again (screenshot shared with a friend...).
        $staff->request('POST', $scanUrl, ['json' => ['code' => $code]]);
        self::assertResponseStatusCodeSame(409);
        self::assertJsonContains(['result' => 'already_used', 'ticket' => ['status' => 'used']]);
        self::assertNotNull(self::dbValue('SELECT scanned_by_id FROM tickets'));
    }
```

Le premier scan envoie le code en minuscules entouré d'espaces : il teste en passant la normalisation.

Les autres tests du fichier : `testTheCustomerDownloadsTheirPdfTickets` (200 pour le client, 403 pour un inconnu **et pour l'organisateur**), `testNoPdfBeforePayment` (409), `testMyTicketsListsOnlyMine` (2 billets à moi, 1 à un autre : je n'en vois que 2 ; code au format `/^[0-9A-F]{20}$/`), `testDoorScanRefusals` (404 inconnu, 422 autre événement avec `ticket: null`, 422 code vide, 403 non-organisateur) et `testRefundedTicketsAreRefusedAtTheDoor` (remboursement puis scan → 409 `cancelled`).

> [!NOTE]
> Ce commit modifie aussi `api/tests/Api/Payment/PaymentTest.php` : la transition `pay` émet désormais un `SendOrderConfirmation`, donc dans les deux premiers tests du Module 6 l'assertion devient `self::assertSame([ProcessPaymentEvent::class, SendOrderConfirmation::class, SendEmailMessage::class], self::runWorker());`. Compare avec `git diff e7c2391~1 e7c2391 -- api/tests/Api/Payment/PaymentTest.php`.

### 9.4 Lancer les tests

```bash
cd D:/Projects/fety-tuto/api
docker compose exec php bin/phpunit tests/Api/Ticket
```

Résultat attendu :

```text
.......                                                             7 / 7 (100%)

OK (7 tests, ...)
```

Puis toute la suite et PHPStan :

```bash
docker compose exec php bin/phpunit
docker compose exec php vendor/bin/phpstan analyse
```

Si un test de `PaymentTest` échoue avec une liste du type `[ProcessPaymentEvent, SendOrderConfirmation, SendEmailMessage]` au lieu de `[ProcessPaymentEvent]`, c'est la note ci-dessus : mets à jour l'assertion.

### 9.5 Dépannage : les erreurs que tu risques de rencontrer

**`Unable to find template "ticket/tickets.pdf.twig"`** : le fichier n'est pas dans `api/templates/ticket/`, ou tu as écrit `tickets.pdf.html.twig`. Le nom passé à `render()` doit correspondre exactement au chemin sous `templates/`.

**`Unknown "inline_css" filter`** : `twig/cssinliner-extra` est installé mais pas `twig/extra-bundle`, ou le bundle n'est pas dans `config/bundles.php`. C'est le bundle qui enregistre les extensions « extra » auprès de Twig. Vide le cache après coup : `docker compose exec php bin/console cache:clear`.

**Le PDF affiche des `?` à la place des accents ou du symbole euro** : la police n'est pas DejaVu. Vérifie `setDefaultFont('DejaVu Sans')` et le `font-family` du template. Une police Google Fonts liée par URL ne marcherait pas ici, puisque les ressources distantes sont interdites (et c'est voulu).

**Le PDF est une seule page avec tout empilé, ou le QR code sort de la page** : tu as utilisé `display: flex` ou `grid`. Dompdf les ignore. Reviens aux tableaux, et donne des tailles en `mm` à l'image du QR code.

**Aucun e-mail dans Mailpit** : dans l'ordre, vérifie que (1) le worker tourne (`docker compose ps`), (2) il consomme `async`, (3) `SendOrderConfirmation` est bien routé vers `async` dans `messenger.yaml`, (4) aucun message n'est en échec (`messenger:failed:show`), (5) tu regardes le bon port Mailpit (`MAILPIT_PORT`).

**Les tests envoient de vrais e-mails dans Mailpit** : il manque `<server name="MAILER_DSN" value="null://null" force="true" />` dans `phpunit.dist.xml`, ou `force="true"`. La variable du conteneur l'emporte sinon.

**`assertEmailCount(1)` échoue avec 0** : tu as appelé `runWorker()` après une autre requête (le kernel a redémarré, le transport en mémoire est vide), ou tu n'as pas appelé `runWorker()` du tout. Rappel du Module 6 : `runWorker()` juste après la requête qui a mis les messages en file.

**Le second scan renvoie `admitted` au lieu de `already_used` dans un test** : tu as oublié le `refresh()` de `TicketScanner`, ou ton `admit()` ne filtre pas sur `t.status = :valid`. Relis la condition du `WHERE`.

**`403` au scan alors que tu es l'organisateur** : le client de test est partagé (piège du Module 3). Si tu as appelé `clientAs($autre)` entre-temps, toutes tes variables `Client` ont changé d'identité. Reconnecte l'organisateur juste avant le scan.

**`422` avec `This value should not be blank.` alors que tu envoies un code** : le corps n'est pas du JSON (oubli de `Content-Type: application/json` avec `curl`), donc `MapRequestPayload` ne trouve pas `code` et garde la valeur par défaut `''`.

## 10. Les choix de conception, discutés

Un recruteur ne te demandera pas seulement *ce que* fait le code, mais *pourquoi pas autrement*. Cette section passe en revue les alternatives qu'on a écartées, pour que tu puisses en parler avec assurance.

### 10.1 Quand le SMTP tombe : suivre un e-mail dans la tuyauterie

Reprenons le chemin d'un e-mail quand tout va mal, étape par étape :

```text
 Worker                               PostgreSQL (messenger_messages)      SMTP
  prend SendOrderConfirmation #1
  rend le PDF (300 ms)
  mailer->send()  ---> INSERT SendEmailMessage #2 (avec PDF)
  ack #1
  prend SendEmailMessage #2
  connexion SMTP  ------------------------------------------------------> X panne
  exception -> retry #1 dans 1 s
  ... retry #2 dans 3 s, retry #3 dans 9 s ...
  toujours en panne -> #2 part dans le transport "failed"
                                                     (l'équipe est alertée, rejoue
                                                      avec messenger:failed:retry)
```

Ce qu'il faut voir : le **paiement n'a jamais été en danger**. La commande est payée, les billets existent, le client peut les télécharger dans l'appli (`/api/me/tickets`, `tickets.pdf`). Seul l'e-mail est retardé. C'est l'intérêt de découper : chaque étape échoue **seule**, sans entraîner les autres.

Compare avec une version où le webhook Stripe enverrait l'e-mail lui-même : la panne SMTP ferait échouer le webhook (500), Stripe réessaierait, l'inbox dirait « doublon »… et l'e-mail ne partirait jamais. Ou pire, sans inbox, chaque réessai retraiterait le paiement.

### 10.2 Générer le PDF à l'avance ou à la demande ?

Fety génère le PDF **à la demande** : à chaque téléchargement et à chaque e-mail. Alternative : le générer une fois après paiement et le stocker (disque, S3).

| Critère | À la demande (Fety) | Pré-généré |
|---|---|---|
| Stockage | aucun | un fichier par commande, à sauvegarder |
| Billet annulé ou utilisé | disparaît du PDF suivant | le fichier stocké reste « faux » |
| Changement de design | immédiat pour tous | régénérer tous les fichiers |
| Coût CPU | quelques centaines de ms par téléchargement | une fois |
| Pic de téléchargements la veille d'un gros concert | charge serveur | fichiers statiques, très rapide |

Pour une billetterie de taille modeste, le calcul à la demande est plus simple et toujours juste. Si la charge le justifiait, on ajouterait un **cache** avec une clé qui change quand les billets changent (Module 8 : cache taggé), plutôt qu'un stockage permanent.

### 10.3 Scanner hors ligne ?

Dans une salle en sous-sol, le réseau mobile est mauvais. Faut-il un scanner hors ligne ? Il faudrait alors que le téléphone de l'agent connaisse **la liste des codes valides** (téléchargée avant l'ouverture des portes) et synchronise les scans plus tard. Mais deux téléphones hors ligne ne savent pas ce que l'autre a admis : la double admission redevient possible.

```text
  Porte A (hors ligne)         Porte B (hors ligne)
  code 3F9A -> liste locale    code 3F9A -> liste locale
  -> valide, ADMIS             -> valide, ADMIS     (!!)
  ... resynchronisation plus tard : conflit détecté trop tard
```

C'est un compromis classique entre **disponibilité** et **cohérence** (tu croiseras le nom « théorème CAP »). Fety choisit la cohérence : le scan exige le serveur. Une solution intermédiaire, parfois utilisée par les grands festivals : répartir les billets par porte (portes A pour les codes pairs, B pour les impairs) pour que chaque appareil soit seul responsable de sa partie.

### 10.4 Contre la capture d'écran partagée

Le test `testDoorScanAdmitsATicketOnlyOnce` le dit en commentaire : *« Same QR code shown again (screenshot shared with a friend...) »*. Fety ne peut pas empêcher la copie d'une image ; il garantit seulement qu'**une seule** copie entre. Le premier arrivé gagne. C'est pourquoi l'e-mail et le PDF disent « Ne les publiez pas sur les réseaux sociaux » : un billet posté sur Facebook peut être utilisé par un inconnu avant son propriétaire.

Les solutions plus poussées existent : QR codes qui changent toutes les 30 secondes dans l'appli (un code signé avec l'heure, comme une appli d'authentification), nom du titulaire affiché à l'agent avec contrôle d'identité (« Une pièce d'identité peut vous être demandée », dit le PDF). Fety affiche déjà `holderName` dans la réponse du scan : l'agent peut comparer.

### 10.5 Pourquoi un `UPDATE` DQL et pas `markUsed()` + verrou ?

La classe `Ticket` possède une méthode `markUsed()` qui refuse un billet non valide. On aurait pu écrire, dans une transaction : `refresh($ticket, PESSIMISTIC_WRITE)` puis `markUsed()` puis `flush()`, comme `OrderLifecycle` au Module 5. Ce serait correct aussi. Le choix de l'`UPDATE` conditionnel tient à trois raisons :

1. **Une seule requête** au lieu de quatre (`BEGIN`, `SELECT FOR UPDATE`, `UPDATE`, `COMMIT`) : à 20 h, 3 000 personnes passent les portes en 30 minutes.
2. **Aucun objet chargé** pour décider : impossible de travailler sur une donnée périmée.
3. **Aucun workflow à déclencher** : le scan ne déclenche pas de listener (contrairement au paiement, qui émet billets et e-mail). Quand il faut des effets de bord, le verrou + workflow d'`OrderLifecycle` est préférable ; quand c'est une simple bascule d'état, l'UPDATE conditionnel suffit.

Retiens la règle : **décider dans la base** dès que la décision tient dans un `WHERE`.

## Ce qu'un recruteur peut te demander

**1. Que contient ton QR code, et pourquoi ?**
Uniquement un code aléatoire de 80 bits. Rien de personnel, rien à falsifier ; le serveur décide de la validité, ce qui permet de révoquer un billet (remboursement) instantanément. Inconvénient assumé : le scanner a besoin du réseau.

**2. Comment empêches-tu qu'un billet soit admis deux fois ?**
Un seul `UPDATE … SET status='used' WHERE code=? AND event=? AND status='valid'` ; le nombre de lignes modifiées dit si on a admis. La base sérialise les deux scans simultanés ; pas de lecture-puis-écriture.

**3. Pourquoi l'e-mail est-il asynchrone, et pourquoi déclenché sur la transition ?**
Le rendu PDF est lent et le SMTP peut tomber : on ne bloque pas le webhook. Le message est émis dans la transaction de `pay` (transport en base) : pas d'e-mail pour un paiement annulé, et un seul point de déclenchement quel que soit le chemin de paiement.

**4. Pourquoi un contrôleur Symfony plutôt qu'une opération API Platform pour le PDF ?**
La réponse est un binaire, pas une ressource JSON-LD. Un contrôleur fin avec `MapEntity`, `IsGranted`, `MapRequestPayload` est plus simple ; la logique reste dans des services.

**5. Quelles précautions avec Dompdf ?**
Pas de ressources distantes (`setIsRemoteEnabled(false)`, anti-SSRF), un chroot, une police Unicode (DejaVu), du CSS 2.1 avec des tableaux. Les images en data URI.

**6. Pourquoi l'organisateur ne peut-il pas télécharger le PDF ?**
Moindre privilège : il peut voir la commande pour le service client, mais les QR codes sont des droits d'entrée du client.

**7. Pourquoi des codes HTTP différents pour les refus de scan ?**
Chaque cas appelle une action différente de l'agent ; une appli peut colorer l'écran selon le code. 409 pour un état incompatible, 422 pour un autre événement, 404 pour un code inconnu.

## Résumé du module

- `QrCodeGenerator` encode le code du billet (aléatoire, 80 bits) en PNG *data URI*, correction d'erreur moyenne.
- `TicketPdfRenderer` rend `tickets.pdf.twig` (une page par billet valide, tableaux, DejaVu Sans) avec Dompdf configuré de façon sûre ; le même PDF sert au téléchargement et à l'e-mail.
- La transition `pay` émet `SendOrderConfirmation` dans sa transaction ; le handler relit la commande, construit un `TemplatedEmail` (CSS inliné) avec le PDF en pièce jointe ; Mailer le met en file à son tour. En dev, on le voit dans Mailpit.
- `Ticket` est une ressource en lecture seule ; `GET /api/me/tickets` est filtré par `TicketOwnerExtension`.
- Le scan est atomique : `TicketRepository::admit()` (UPDATE conditionnel), puis `TicketScanner` explique un refus via `ScanResult`, enum qui porte code HTTP et message.
- `TicketController` regroupe le PDF et le scan : contrôleur fin, attributs `MapEntity`, `IsGranted`, `MapRequestPayload`, `CurrentUser`. Voter `ORDER_TICKETS` : client ou admin.
- Tests : commandes gratuites pour obtenir des billets, `runWorker()`, assertions Mailer, `%PDF-`.

## Mémo des commandes

| Commande (depuis `api/`) | Rôle |
|---|---|
| `docker compose exec php composer require twig/extra-bundle twig/cssinliner-extra` | extensions Twig (inline CSS) |
| `docker compose --profile worker up -d` | lancer le worker (e-mails) |
| `docker compose logs -f worker` | suivre les messages traités |
| `MAILPIT_PORT=8026 docker compose up -d` | Mailpit sur un autre port |
| `http://localhost:8025` | interface Mailpit |
| `docker compose exec php bin/console debug:router api_event_scan` | détail de la route de scan |
| `docker compose exec php bin/phpunit tests/Api/Ticket` | tests du module |

## Exercices

### Exercice 7.1 — Personnaliser le billet ⭐

**Objectif** : modifier un template PDF en respectant les limites de Dompdf.

**Consignes** : branche `exo/7-1`. Ajoute sur chaque billet le prix payé pour ce type de billet (`ticket.orderItem`), formaté à la française, sous le libellé « Billet ». Télécharge le PDF pour vérifier.

**Vérification** : le PDF affiche « 25,00 EUR » ; les tests passent toujours.

### Exercice 7.2 — Une version texte de l'e-mail ⭐

**Objectif** : améliorer la délivrabilité.

**Consignes** : crée `templates/emails/order_confirmation.txt.twig` et branche-le avec `->textTemplate()`. Ajoute une assertion `assertEmailTextBodyContains()` au test.

**Vérification** : Mailpit montre l'onglet « Text » rempli.

### Exercice 7.3 — Lire le QR code dans un test ⭐⭐

**Objectif** : vérifier que l'image encode bien le code.

**Consignes** : écris un test unitaire de `QrCodeGenerator` qui vérifie que `dataUri('ABC')` commence par `data:image/png;base64,` et que les données décodées commencent par la signature PNG (`\x89PNG`).

**Vérification** : `bin/phpunit tests/Unit` (ou le dossier que tu choisis) est vert.

### Exercice 7.4 — Scans simultanés, pour de vrai ⭐⭐

**Objectif** : constater l'atomicité de `admit()`.

**Consignes** : avec deux terminaux Git Bash, lance en même temps (`&` puis `wait`) dix requêtes de scan du même code. Compte les réponses 200.

**Indice** : une boucle `for i in $(seq 10); do curl ... & done; wait`.

**Vérification** : exactement une réponse `admitted`, neuf `already_used`.

### Exercice 7.5 — Ne pas envoyer deux fois l'e-mail ⭐⭐

**Objectif** : rendre `SendOrderConfirmationHandler` idempotent.

**Consignes** : ajoute à `Order` une colonne `confirmationSentAt` (nullable) et une migration ; le handler ne fait rien si elle est remplie, et la remplit après l'envoi. Discute la fenêtre qui reste.

**Vérification** : dispatcher deux fois le même message ne produit qu'un e-mail.

### Exercice 7.6 — Statistique d'entrée ⭐⭐

**Objectif** : écrire une requête d'agrégat sur les billets.

**Consignes** : ajoute à `TicketRepository` une méthode `countByStatus(Event $event): array` qui renvoie `['valid' => n, 'used' => n, 'cancelled' => n]` en une requête, en profitant de l'index `idx_ticket_event_status`. Teste-la.

**Vérification** : après un scan, `used` vaut 1.

### Exercice 7.7 — Renvoyer les billets ⭐⭐⭐

**Objectif** : construire un endpoint complet de bout en bout.

**Consignes** : crée `POST /api/orders/{id}/resend-tickets` (client uniquement, commande payée sinon 409) qui remet un `SendOrderConfirmation` en file et répond 202. Limite-le à 3 appels par heure et par utilisateur avec le RateLimiter (Module 3). Écris les tests : 202 + e-mail, 403 pour un autre client, 409 non payée, 429 à la 4e tentative.

**Indice** : un contrôleur dans `TicketController` suffit ; `RateLimiterFactory` s'injecte avec `#[Target('resend_tickets.limiter')]` si tu nommes le limiteur `resend_tickets`.

**Vérification** : les quatre tests passent.

## Corrigés

### Corrigé 7.1

Dans `api/templates/ticket/tickets.pdf.twig`, après la valeur du billet :

```twig
                            <div class="label">Billet</div>
                            <div class="value">{{ ticket.orderItem.label }}</div>
                            <div>{{ (ticket.orderItem.unitPriceCents / 100)|number_format(2, ',', ' ') }} {{ order.currency }}</div>
```

`unitPriceCents` correspond au getter `OrderItem::getUnitPriceCents()` : c'est le prix figé au moment de la commande (Module 5), pas le prix actuel du type de billet. Aucun CSS moderne : un simple `<div>` suffit, Dompdf le rend sans souci.

### Corrigé 7.2

```twig
{# templates/emails/order_confirmation.txt.twig #}
Vos billets sont prêts, {{ order.customer.firstName }} !

{{ event.title }} — {{ event.startsAt|date('d/m/Y H:i', event.timezone) }}
Commande {{ order.reference }}

{% for item in order.items %}
- {{ item.quantity }} × {{ item.label }}
{% endfor %}
Total payé : {{ (order.totalCents / 100)|number_format(2, ',', ' ') }} {{ order.currency }}

Vos billets sont en pièce jointe (PDF). Chaque QR code n'est valable qu'une fois.
```

Dans le handler : `->textTemplate('emails/order_confirmation.txt.twig')` après `->htmlTemplate(...)`. Dans le test : `self::assertEmailTextBodyContains($email, '2 × Invitation');`. Un e-mail avec une partie texte est moins souvent classé en spam.

### Corrigé 7.3

```php
<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ticketing;

use App\Ticketing\QrCodeGenerator;
use PHPUnit\Framework\TestCase;

final class QrCodeGeneratorTest extends TestCase
{
    public function testItProducesAPngDataUri(): void
    {
        $uri = (new QrCodeGenerator())->dataUri('ABC');

        self::assertStringStartsWith('data:image/png;base64,', $uri);
        $png = base64_decode(substr($uri, \strlen('data:image/png;base64,')), true);
        self::assertIsString($png);
        self::assertStringStartsWith("\x89PNG", $png);
    }
}
```

C'est un test **unitaire** pur (`TestCase`, pas de kernel) : la classe n'a aucune dépendance. Pour décoder réellement le contenu du QR, il faudrait une bibliothèque de lecture (ex. `khanamiryan/qrcode-detector-decoder`) : utile mais lourd pour un test.

### Corrigé 7.4

```bash
URL=http://localhost:8000/api/events/<EVENT_ID>/scan
for i in $(seq 10); do
  curl -s -o /dev/null -w "%{http_code}\n" -X POST "$URL" \
    -H "Authorization: Bearer $JWT" -H "Content-Type: application/json" \
    -d "{\"code\":\"$CODE\"}" &
done; wait
```

Résultat attendu (ordre variable) :

```text
409
200
409
...
```

Un seul `200`. Si tu remplaces temporairement `admit()` par la version naïve (section 7.1), tu peux obtenir plusieurs `200` : c'est la démonstration la plus parlante de l'intérêt de l'UPDATE conditionnel. (Avec FrankenPHP, les requêtes sont réellement traitées en parallèle par plusieurs workers.)

### Corrigé 7.5

Entité `Order` :

```php
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $confirmationSentAt = null;

    public function getConfirmationSentAt(): ?\DateTimeImmutable { return $this->confirmationSentAt; }

    public function markConfirmationSent(\DateTimeImmutable $at): void { $this->confirmationSentAt = $at; }
```

Migration : `doctrine:migrations:diff` puis `migrate`. Handler :

```php
        if (null === $order || null === $order->getPaidAt() || null !== $order->getConfirmationSentAt()) {
            return;
        }
        // ... construction de l'e-mail
        $this->mailer->send($email);
        $order->markConfirmationSent($this->clock->now());
        $this->entityManager->flush();
```

(injecter `ClockInterface`). Fenêtre restante : un crash **entre** `send()` et `flush()` produit encore un doublon au rejeu. On ne peut pas rendre atomiques un envoi SMTP et une écriture en base : on choisit « au moins une fois » (doublon possible) plutôt que « au plus une fois » (e-mail perdu). Pour des billets, le doublon est le moindre mal. Comme `send()` ne fait que mettre en file (`SendEmailMessage` routé vers `async`, dans la même base), la fenêtre est en pratique minuscule.

### Corrigé 7.6

```php
    /**
     * @return array{valid: int, used: int, cancelled: int}
     */
    public function countByStatus(Event $event): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select('t.status AS status, COUNT(t.id) AS n')
            ->where('t.event = :event')
            ->setParameter('event', $event->getId(), UuidType::NAME)
            ->groupBy('t.status')
            ->getQuery()
            ->getArrayResult();

        $counts = ['valid' => 0, 'used' => 0, 'cancelled' => 0];
        foreach ($rows as $row) {
            $status = $row['status'] instanceof TicketStatus ? $row['status']->value : (string) $row['status'];
            $counts[$status] = (int) $row['n'];
        }

        return $counts;
    }
```

L'index `(event_id, status)` couvre exactement le `WHERE` et le `GROUP BY`. On initialise les trois clés à 0 : un statut sans billet n'apparaît pas dans le résultat SQL. (Au Module 8, ce genre d'agrégat passera en SQL DBAL avec `FILTER`.)

### Corrigé 7.7

Limiteur (à ajouter sous `framework.rate_limiter`) :

```yaml
framework:
    rate_limiter:
        resend_tickets:
            policy: fixed_window
            limit: 3
            interval: '1 hour'
```

Dans `OrderVoter`, réutilise `ORDER_PAY` (client uniquement) ou crée `ORDER_RESEND`. Contrôleur (dans `TicketController`) :

```php
    #[Route('/api/orders/{id}/resend-tickets', name: 'api_order_resend_tickets', methods: ['POST'])]
    #[IsGranted('ORDER_PAY', 'order')]
    public function resend(
        #[MapEntity(id: 'id')] Order $order,
        #[CurrentUser] User $user,
        #[Target('resend_tickets.limiter')] RateLimiterFactory $limiter,
        MessageBusInterface $bus,
    ): JsonResponse {
        if (!$limiter->create((string) $user->getId())->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException(3600, 'Trop de demandes, réessayez plus tard.');
        }
        if (null === $order->getPaidAt()) {
            throw new ConflictHttpException('Les billets sont disponibles une fois la commande payée.');
        }

        $bus->dispatch(new SendOrderConfirmation($order->getId()));

        return $this->json(['queued' => true], Response::HTTP_ACCEPTED);
    }
```

Tests :

```php
    public function testTheCustomerCanAskForTheTicketsAgain(): void
    {
        $customer = UserFactory::createOne();
        $order = $this->paidOrder($customer, self::onSale(['priceCents' => 0]), 1);
        $client = static::clientAs($customer);
        $url = '/api/orders/'.$order['id'].'/resend-tickets';

        $client->request('POST', $url);
        self::assertResponseStatusCodeSame(202);
        self::assertContains(SendOrderConfirmation::class, self::runWorker());

        $client->request('POST', $url);
        $client->request('POST', $url);
        $client->request('POST', $url);
        self::assertResponseStatusCodeSame(429);

        static::clientAs(UserFactory::createOne())->request('POST', $url);
        self::assertResponseStatusCodeSame(403);
    }
```

Le test 409 se fait avec une commande payante non payée (`self::onSale()` avec un prix > 0). Ajoute ta configuration dans le fichier existant `api/config/packages/rate_limiter.yaml` (celui du Module 3). Attention à l'état partagé entre tests : le limiteur stocke ses compteurs dans le cache ; si un test précédent a consommé des jetons, vide le cache en `setUp` (`cache.global_clearer`), comme pour le piège du cache `array` évoqué au Module 8.
