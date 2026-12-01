<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\OrderItemRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: OrderItemRepository::class)]
#[ORM\Table(name: 'order_items')]
class OrderItem
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['order:read'])]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Order $order;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['order:read'])]
    private TicketType $ticketType;

    /** Ticket type name at purchase time (the organizer may rename it later). */
    #[ORM\Column(length: 80)]
    #[Groups(['order:read'])]
    private string $label;

    #[ORM\Column]
    #[Groups(['order:read'])]
    private int $quantity;

    /** Unit price at purchase time, in cents. */
    #[ORM\Column]
    #[Groups(['order:read'])]
    private int $unitPriceCents;

    /** @var Collection<int, Ticket> */
    #[ORM\OneToMany(targetEntity: Ticket::class, mappedBy: 'orderItem', cascade: ['persist'])]
    private Collection $tickets;

    public function __construct(Order $order, TicketType $ticketType, int $quantity)
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('Quantity must be at least 1.');
        }

        $this->id = Uuid::v7();
        $this->order = $order;
        $this->ticketType = $ticketType;
        $this->label = $ticketType->getName();
        $this->quantity = $quantity;
        $this->unitPriceCents = $ticketType->getPriceCents();
        $this->tickets = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function getTicketType(): TicketType
    {
        return $this->ticketType;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function getUnitPriceCents(): int
    {
        return $this->unitPriceCents;
    }

    #[Groups(['order:read'])]
    public function getLineTotalCents(): int
    {
        return $this->unitPriceCents * $this->quantity;
    }

    /**
     * @return Collection<int, Ticket>
     */
    public function getTickets(): Collection
    {
        return $this->tickets;
    }

    /** Tickets still to issue: 0 once issued, so issuing twice is harmless. */
    public function getMissingTicketCount(): int
    {
        return max(0, $this->quantity - $this->tickets->count());
    }

    /**
     * Creates one ticket per seat (called once the order is paid), numbered from
     * $nextNumber on. Returns the next free number.
     */
    public function issueTickets(int $nextNumber): int
    {
        for ($i = $this->tickets->count(); $i < $this->quantity; ++$i) {
            $this->tickets->add(new Ticket($this, $nextNumber++));
        }

        return $nextNumber;
    }
}
