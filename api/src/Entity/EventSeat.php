<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EventSeatRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * A seat of the venue put on sale for one event, at the price of a seated
 * ticket type (the organizer "paints" the plan with ticket types).
 *
 * Taken = held by an order (pending or paid): $orderItem is set. It is only
 * ever claimed by EventSeatRepository::claim() (atomic conditional UPDATE) and
 * given back by release(), never by read-modify-write in PHP: two customers
 * cannot get the same seat.
 */
#[ORM\Entity(repositoryClass: EventSeatRepository::class)]
#[ORM\Table(name: 'event_seats')]
#[ORM\UniqueConstraint(name: 'uniq_event_seat', columns: ['event_id', 'seat_id'])]
#[ORM\Index(name: 'idx_event_seat_order_item', columns: ['event_id', 'order_item_id'])]
class EventSeat
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'eventSeats')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Seat $seat;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private TicketType $ticketType;

    #[ORM\ManyToOne(inversedBy: 'eventSeats')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?OrderItem $orderItem = null;

    public function __construct(Event $event, Seat $seat, TicketType $ticketType)
    {
        $this->id = Uuid::v7();
        $this->event = $event;
        $this->seat = $seat;
        $this->ticketType = $ticketType;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getSeat(): Seat
    {
        return $this->seat;
    }

    public function getTicketType(): TicketType
    {
        return $this->ticketType;
    }

    public function getOrderItem(): ?OrderItem
    {
        return $this->orderItem;
    }

    public function isTaken(): bool
    {
        return null !== $this->orderItem;
    }

    /**
     * In-memory mirror of a claim already made in SQL (EventSeatRepository::claim()),
     * so tickets issued in the same request know their seat.
     */
    public function heldBy(OrderItem $orderItem): void
    {
        $this->orderItem = $orderItem;
        $orderItem->getEventSeats()->add($this);
    }
}
