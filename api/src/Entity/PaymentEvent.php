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

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getExternalId(): string
    {
        return $this->externalId;
    }

    public function getOrderId(): Uuid
    {
        return $this->orderId;
    }

    public function getPaymentReference(): string
    {
        return $this->paymentReference;
    }

    public function getAmountCents(): int
    {
        return $this->amountCents;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getReceivedAt(): \DateTimeImmutable
    {
        return $this->receivedAt;
    }

    public function isProcessed(): bool
    {
        return null !== $this->processedAt;
    }

    public function getOutcome(): ?PaymentOutcome
    {
        return $this->outcome;
    }

    public function markProcessed(PaymentOutcome $outcome, \DateTimeImmutable $at): void
    {
        $this->outcome = $outcome;
        $this->processedAt = $at;
    }
}
