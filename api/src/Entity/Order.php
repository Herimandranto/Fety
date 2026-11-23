<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Trait\TimestampableTrait;
use App\Enum\OrderStatus;
use App\Repository\OrderRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * A customer's purchase for ONE event. Amounts are frozen at creation:
 * later price changes on the ticket types never alter an existing order.
 */
#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\Table(name: 'orders')] // "order" is a reserved SQL word
#[ORM\Index(name: 'idx_order_status_expires', columns: ['status', 'expires_at'])]
#[ORM\HasLifecycleCallbacks]
class Order
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    /** Human-friendly reference printed on tickets and e-mails, e.g. "FT-7K3D9QXA". */
    #[ORM\Column(length: 16, unique: true)]
    private string $reference;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $customer;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Event $event;

    /** Managed only by the "order" workflow. */
    #[ORM\Column(length: 20, enumType: OrderStatus::class)]
    private OrderStatus $status = OrderStatus::Pending;

    /** @var Collection<int, OrderItem> */
    #[ORM\OneToMany(targetEntity: OrderItem::class, mappedBy: 'order', cascade: ['persist'], orphanRemoval: true)]
    private Collection $items;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?PromoCode $promoCode = null;

    #[ORM\Column]
    private int $subtotalCents = 0;

    #[ORM\Column]
    private int $discountCents = 0;

    #[ORM\Column]
    private int $totalCents = 0;

    #[ORM\Column(length: 3)]
    private string $currency;

    /** Seats are released after this date if the order is still pending. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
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
        $this->discountCents = $this->promoCode?->discountFor($subtotal) ?? 0;
        $this->totalCents = $subtotal - $this->discountCents;
    }
}
