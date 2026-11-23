<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Entity\Trait\TimestampableTrait;
use App\Repository\TicketTypeRepository;
use App\Validator\WithinVenueCapacity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A category of ticket for an event ("Early bird", "VIP"...).
 *
 * Stock is tracked by the $sold counter, which is only ever changed through
 * TicketTypeRepository::reserve()/release() (single atomic SQL UPDATE), never
 * by read-modify-write in PHP: that is what prevents overselling.
 *
 * The public reads ticket types embedded in their event; this resource is the
 * organizer's write side.
 */
#[ORM\Entity(repositoryClass: TicketTypeRepository::class)]
#[ORM\Table(name: 'ticket_types')]
#[ORM\HasLifecycleCallbacks]
#[WithinVenueCapacity]
#[ApiResource(
    operations: [
        new Get(security: "is_granted('EVENT_MANAGE', object.getEvent())"),
        new Post(
            denormalizationContext: ['groups' => ['ticket_type:create', 'ticket_type:write']],
            securityPostDenormalize: "is_granted('EVENT_EDIT', object.getEvent())",
        ),
        new Patch(security: "is_granted('EVENT_EDIT', object.getEvent())"),
        new Delete(security: "is_granted('TICKET_TYPE_DELETE', object)"),
    ],
    normalizationContext: ['groups' => ['ticket_type:read']],
    denormalizationContext: ['groups' => ['ticket_type:write']],
)]
class TicketType
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['ticket_type:read', 'event:list'])]
    private Uuid $id;

    /** Writable on creation only: a ticket type never moves to another event. */
    #[ORM\ManyToOne(inversedBy: 'ticketTypes')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['ticket_type:read', 'ticket_type:create'])]
    private ?Event $event = null;

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:list'])]
    private string $name = '';

    #[ORM\Column(length: 500, nullable: true)]
    #[Assert\Length(max: 500)]
    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:item'])]
    private ?string $description = null;

    /** Price in minor units (cents). 0 = free ticket. */
    #[ORM\Column]
    #[Assert\PositiveOrZero]
    #[Assert\LessThanOrEqual(100000000)]
    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:list'])]
    private int $priceCents = 0;

    /** Number of tickets put on sale. */
    #[ORM\Column]
    #[Assert\Positive]
    #[Assert\GreaterThanOrEqual(propertyPath: 'sold', message: 'Le quota ne peut pas être inférieur aux {{ compared_value }} billets déjà vendus.')]
    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:owner'])]
    private int $quota = 0;

    /** Tickets held by pending or paid orders. Never > quota (also enforced by a CHECK constraint). */
    #[ORM\Column]
    #[Groups(['ticket_type:read', 'event:owner'])]
    private int $sold = 0;

    #[ORM\Column]
    #[Assert\Range(min: 1, max: 20)]
    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:item'])]
    private int $maxPerOrder = 10;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:item'])]
    private ?\DateTimeImmutable $salesStartAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Assert\GreaterThan(propertyPath: 'salesStartAt', message: 'La fin des ventes doit suivre leur ouverture.')]
    #[Groups(['ticket_type:read', 'ticket_type:write', 'event:item'])]
    private ?\DateTimeImmutable $salesEndAt = null;

    /** Display order on the event page. */
    #[ORM\Column]
    #[Groups(['ticket_type:read', 'ticket_type:write'])]
    private int $position = 0;

    public function __construct()
    {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): ?Event
    {
        return $this->event;
    }

    public function setEvent(?Event $event): static
    {
        $this->event = $event;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = trim($name);

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getPriceCents(): int
    {
        return $this->priceCents;
    }

    public function setPriceCents(int $priceCents): static
    {
        $this->priceCents = $priceCents;

        return $this;
    }

    public function isFree(): bool
    {
        return 0 === $this->priceCents;
    }

    public function getQuota(): int
    {
        return $this->quota;
    }

    public function setQuota(int $quota): static
    {
        $this->quota = $quota;

        return $this;
    }

    public function getSold(): int
    {
        return $this->sold;
    }

    #[Groups(['ticket_type:read', 'event:list'])]
    public function getRemaining(): int
    {
        return max(0, $this->quota - $this->sold);
    }

    public function isSoldOut(): bool
    {
        return 0 === $this->getRemaining();
    }

    public function getMaxPerOrder(): int
    {
        return $this->maxPerOrder;
    }

    public function setMaxPerOrder(int $maxPerOrder): static
    {
        $this->maxPerOrder = $maxPerOrder;

        return $this;
    }

    public function getSalesStartAt(): ?\DateTimeImmutable
    {
        return $this->salesStartAt;
    }

    public function setSalesStartAt(?\DateTimeImmutable $salesStartAt): static
    {
        $this->salesStartAt = $salesStartAt;

        return $this;
    }

    public function getSalesEndAt(): ?\DateTimeImmutable
    {
        return $this->salesEndAt;
    }

    public function setSalesEndAt(?\DateTimeImmutable $salesEndAt): static
    {
        $this->salesEndAt = $salesEndAt;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    /**
     * On sale = event published, inside the sales window, before the event starts.
     */
    public function isOnSale(\DateTimeImmutable $now): bool
    {
        $event = $this->event;
        if (null === $event || !$event->isPublished() || $event->hasStarted($now)) {
            return false;
        }
        if (null !== $this->salesStartAt && $now < $this->salesStartAt) {
            return false;
        }

        return null === $this->salesEndAt || $now < $this->salesEndAt;
    }

    /**
     * Can be bought right now: on sale and not sold out. Uses the global clock
     * (Symfony Clock) so tests can freeze time.
     */
    #[Groups(['ticket_type:read', 'event:list'])]
    public function isAvailable(): bool
    {
        return !$this->isSoldOut() && $this->isOnSale(Clock::get()->now());
    }
}
