<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\TicketStatus;
use App\Repository\TicketRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One admission. The QR code printed on the PDF encodes $code;
 * scanning it at the entrance marks the ticket as used (only once).
 */
#[ORM\Entity(repositoryClass: TicketRepository::class)]
#[ORM\Table(name: 'tickets')]
#[ORM\Index(name: 'idx_ticket_event_status', columns: ['event_id', 'status'])]
class Ticket
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'tickets')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OrderItem $orderItem;

    /** Denormalized from orderItem → order → event: scanning queries stay a single indexed lookup. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Event $event;

    /** 20 random hex chars (80 bits): impossible to guess. */
    #[ORM\Column(length: 32, unique: true)]
    private string $code;

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $holderName = null;

    #[ORM\Column(length: 20, enumType: TicketStatus::class)]
    private TicketStatus $status = TicketStatus::Valid;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $scannedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $issuedAt;

    public function __construct(OrderItem $orderItem)
    {
        $this->id = Uuid::v7();
        $this->orderItem = $orderItem;
        $this->event = $orderItem->getOrder()->getEvent();
        $this->code = strtoupper(bin2hex(random_bytes(10)));
        $this->holderName = $orderItem->getOrder()->getCustomer()->getFullName();
        $this->issuedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOrderItem(): OrderItem
    {
        return $this->orderItem;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getHolderName(): ?string
    {
        return $this->holderName;
    }

    public function setHolderName(?string $holderName): static
    {
        $this->holderName = $holderName;

        return $this;
    }

    public function getStatus(): TicketStatus
    {
        return $this->status;
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }

    public function getScannedBy(): ?User
    {
        return $this->scannedBy;
    }

    public function getIssuedAt(): \DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function markUsed(User $scannedBy, \DateTimeImmutable $at): void
    {
        if (TicketStatus::Valid !== $this->status) {
            throw new \LogicException(\sprintf('Ticket %s is %s, it cannot be used.', $this->code, $this->status->value));
        }

        $this->status = TicketStatus::Used;
        $this->usedAt = $at;
        $this->scannedBy = $scannedBy;
    }

    public function cancel(): void
    {
        $this->status = TicketStatus::Cancelled;
    }
}
