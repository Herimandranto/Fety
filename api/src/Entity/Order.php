<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Doctrine\Extension\OrderOwnerExtension;
use App\Dto\Order\CreateOrderRequest;
use App\Entity\Trait\TimestampableTrait;
use App\Enum\OrderStatus;
use App\Money\Currency;
use App\Payment\CheckoutRedirect;
use App\Repository\OrderRepository;
use App\State\Order\CancelOrderProcessor;
use App\State\Order\FakePaymentProcessor;
use App\State\Order\PlaceOrderProcessor;
use App\State\Order\RefundOrderProcessor;
use App\State\Order\StartCheckoutProcessor;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Uid\Uuid;

/**
 * A customer's purchase for ONE event. Amounts are frozen at creation:
 * later price changes on the ticket types never alter an existing order.
 *
 * Never written by the client directly: POST /orders takes a cart
 * (CreateOrderRequest), every amount is computed server-side.
 */
#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\Table(name: 'orders')] // "order" is a reserved SQL word
#[ORM\Index(name: 'idx_order_status_expires', columns: ['status', 'expires_at'])]
#[ORM\Index(name: 'idx_order_customer_created', columns: ['customer_id', 'created_at'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/orders',
            description: 'Crée une commande à partir d\'un panier : les places sont bloquées pendant le délai de paiement.',
            security: "is_granted('ROLE_USER')",
            input: CreateOrderRequest::class,
            processor: PlaceOrderProcessor::class,
            name: 'order_create',
        ),
        new GetCollection(
            uriTemplate: '/me/orders',
            description: 'Les commandes de l\'utilisateur connecté, les plus récentes d\'abord.',
            security: "is_granted('ROLE_USER')",
            // createdAt has second precision; UUID v7 ids are time-ordered too.
            order: ['createdAt' => 'DESC', 'id' => 'DESC'],
            name: OrderOwnerExtension::MY_ORDERS,
        ),
        new Get(security: "is_granted('ORDER_VIEW', object)"),
        new Post(
            uriTemplate: '/orders/{id}/cancel',
            status: 200,
            description: 'Annule une commande en attente de paiement : les places sont remises en vente.',
            security: "is_granted('ORDER_CANCEL', object)",
            read: true,
            deserialize: false,
            validate: false,
            processor: CancelOrderProcessor::class,
            name: 'order_cancel',
        ),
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
    ],
    normalizationContext: ['groups' => ['order:read']],
)]
class Order
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['order:read'])]
    private Uuid $id;

    /** Human-friendly reference printed on tickets and e-mails, e.g. "FT-7K3D9QXA". */
    #[ORM\Column(length: 16, unique: true)]
    #[Groups(['order:read'])]
    private string $reference;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $customer;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['order:read'])]
    private Event $event;

    /** Managed only by the "order" workflow. */
    #[ORM\Column(length: 20, enumType: OrderStatus::class)]
    #[Groups(['order:read'])]
    private OrderStatus $status = OrderStatus::Pending;

    /** @var Collection<int, OrderItem> */
    #[ORM\OneToMany(targetEntity: OrderItem::class, mappedBy: 'order', cascade: ['persist'], orphanRemoval: true)]
    #[Groups(['order:read'])]
    private Collection $items;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?PromoCode $promoCode = null;

    #[ORM\Column]
    #[Groups(['order:read'])]
    private int $subtotalCents = 0;

    #[ORM\Column]
    #[Groups(['order:read'])]
    private int $discountCents = 0;

    #[ORM\Column]
    #[Groups(['order:read'])]
    private int $totalCents = 0;

    #[ORM\Column(length: 3)]
    #[Groups(['order:read'])]
    private string $currency;

    /** Seats are released after this date if the order is still pending. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Groups(['order:read'])]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups(['order:read'])]
    private ?\DateTimeImmutable $paidAt = null;

    /** "stripe", "fake", "free"... */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $paymentProvider = null;

    /** Provider-side identifier (checkout session id...). Unique: webhooks are idempotent. */
    #[ORM\Column(length: 255, unique: true, nullable: true)]
    private ?string $paymentReference = null;

    public function __construct(User $customer, Event $event, string $reference, \DateTimeImmutable $expiresAt)
    {
        $this->id = Uuid::v7();
        $this->customer = $customer;
        $this->event = $event;
        $this->reference = $reference;
        $this->expiresAt = $expiresAt;
        $this->currency = $event->getCurrency();
        $this->items = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    public function getCustomer(): User
    {
        return $this->customer;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    #[Groups(['order:read'])]
    public function getOrderedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStatus(): OrderStatus
    {
        return $this->status;
    }

    /**
     * Called by the workflow marking store only. Use WorkflowInterface::apply() instead.
     *
     * @param array<string, mixed> $context
     */
    public function setStatus(OrderStatus $status, array $context = []): void
    {
        $this->status = $status;
    }

    public function isPending(): bool
    {
        return OrderStatus::Pending === $this->status;
    }

    /**
     * @return Collection<int, OrderItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    public function addItem(TicketType $ticketType, int $quantity): OrderItem
    {
        $item = new OrderItem($this, $ticketType, $quantity);
        $this->items->add($item);
        $this->recalculate();

        return $item;
    }

    public function getTicketCount(): int
    {
        $count = 0;
        foreach ($this->items as $item) {
            $count += $item->getQuantity();
        }

        return $count;
    }

    public function getPromoCode(): ?PromoCode
    {
        return $this->promoCode;
    }

    /** The code as typed by the customer, the PromoCode resource itself is organizer-only. */
    #[Groups(['order:read'])]
    #[SerializedName('promoCode')]
    public function getPromoCodeLabel(): ?string
    {
        return $this->promoCode?->getCode();
    }

    public function applyPromoCode(PromoCode $promoCode): void
    {
        $this->promoCode = $promoCode;
        $this->recalculate();
    }

    public function getSubtotalCents(): int
    {
        return $this->subtotalCents;
    }

    public function getDiscountCents(): int
    {
        return $this->discountCents;
    }

    public function getTotalCents(): int
    {
        return $this->totalCents;
    }

    public function isFree(): bool
    {
        return 0 === $this->totalCents;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getPaidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function markPaid(string $provider, ?string $reference, \DateTimeImmutable $paidAt): void
    {
        $this->paymentProvider = $provider;
        $this->paymentReference = $reference ?? $this->paymentReference;
        $this->paidAt = $paidAt;
    }

    public function getPaymentProvider(): ?string
    {
        return $this->paymentProvider;
    }

    public function getPaymentReference(): ?string
    {
        return $this->paymentReference;
    }

    public function setPaymentReference(string $provider, string $reference): void
    {
        $this->paymentProvider = $provider;
        $this->paymentReference = $reference;
    }

    /**
     * @return list<Ticket>
     */
    public function getTickets(): array
    {
        $tickets = [];
        foreach ($this->items as $item) {
            array_push($tickets, ...$item->getTickets()->toArray());
        }

        return $tickets;
    }

    private function recalculate(): void
    {
        $subtotal = 0;
        foreach ($this->items as $item) {
            $subtotal += $item->getLineTotalCents();
        }

        $this->subtotalCents = $subtotal;
        $discount = $this->promoCode?->discountFor($subtotal) ?? 0;
        // Whole ariary only: the discount is rounded down to the currency step.
        $this->discountCents = $discount - $discount % Currency::step($this->currency);
        $this->totalCents = $subtotal - $this->discountCents;
    }
}
