<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\Doctrine\Extension\TicketOwnerExtension;
use App\Enum\TicketStatus;
use App\Repository\TicketRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;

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
#[ORM\UniqueConstraint(name: 'uniq_ticket_event_number', columns: ['event_id', 'number'])]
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
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['ticket:read'])]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'tickets')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OrderItem $orderItem;

    /** Denormalized from orderItem → order → event: scanning queries stay a single indexed lookup. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['ticket:read'])]
    private Event $event;

    /**
     * Sequential number within the event (1, 2, 3...), whatever the category:
     * printed on the ticket ("N° 000154"). Allocated by TicketNumberAllocator.
     */
    #[ORM\Column]
    #[Groups(['ticket:read'])]
    private int $number;

    /** Numbered seat, null for general admission (fan zone, standing). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Seat $seat = null;

    /** Seat label at issue time ("Parterre · Rang C · Siège 12"): what is printed. */
    #[ORM\Column(length: 120, nullable: true)]
    #[Groups(['ticket:read'])]
    private ?string $seatLabel = null;

    /** 20 random hex chars (80 bits): impossible to guess. */
    #[ORM\Column(length: 32, unique: true)]
    #[Groups(['ticket:read'])]
    private string $code;

    #[ORM\Column(length: 160, nullable: true)]
    #[Groups(['ticket:read'])]
    private ?string $holderName = null;

    #[ORM\Column(length: 20, enumType: TicketStatus::class)]
    #[Groups(['ticket:read'])]
    private TicketStatus $status = TicketStatus::Valid;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups(['ticket:read'])]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $scannedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Groups(['ticket:read'])]
    private \DateTimeImmutable $issuedAt;

    public function __construct(OrderItem $orderItem, int $number, ?Seat $seat = null)
    {
        $this->id = Uuid::v7();
        $this->orderItem = $orderItem;
        $this->number = $number;
        $this->seat = $seat;
        $this->seatLabel = $seat?->getLabel();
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

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getSeat(): ?Seat
    {
        return $this->seat;
    }

    public function getSeatLabel(): ?string
    {
        return $this->seatLabel;
    }

    /** Category of the ticket type (name and color), for the ticket list and the scan screen. */
    #[Groups(['ticket:read'])]
    public function getCategoryName(): ?string
    {
        return $this->orderItem->getTicketType()->getCategory()?->getName();
    }

    #[Groups(['ticket:read'])]
    public function getCategoryColor(): ?string
    {
        return $this->orderItem->getTicketType()->getCategory()?->getColor();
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
