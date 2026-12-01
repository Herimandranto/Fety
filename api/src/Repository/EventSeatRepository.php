<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Event;
use App\Entity\EventSeat;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Seat;
use App\Entity\VenueSection;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * Seats on sale for an event. Holding a seat is a single conditional UPDATE
 * ("… WHERE order_item_id IS NULL"): under concurrency, exactly one order wins.
 *
 * @extends ServiceEntityRepository<EventSeat>
 */
class EventSeatRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EventSeat::class);
    }

    /**
     * @param list<string> $ids event seat ids (RFC 4122)
     *
     * @return list<EventSeat> with their seat, block and ticket type
     */
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<EventSeat> */
        return $this->createQueryBuilder('es')
            ->addSelect('s', 'section', 'tt')
            ->innerJoin('es.seat', 's')
            ->innerJoin('s.section', 'section')
            ->innerJoin('es.ticketType', 'tt')
            ->andWhere('es.id IN (:ids)')
            ->setParameter('ids', array_map(static fn (string $id): string => Uuid::fromString($id)->toRfc4122(), $ids))
            ->getQuery()
            ->getResult();
    }

    /**
     * Holds the seats for an order line, all or nothing (the caller's transaction
     * is rolled back on false).
     *
     * @param list<EventSeat> $seats
     */
    public function claim(OrderItem $item, array $seats): bool
    {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE event_seats SET order_item_id = :item WHERE id IN (:ids) AND order_item_id IS NULL',
            ['item' => $item->getId()->toRfc4122(), 'ids' => array_map(static fn (EventSeat $s): string => $s->getId()->toRfc4122(), $seats)],
            ['ids' => ArrayParameterType::STRING],
        );

        return $affected === \count($seats);
    }

    /** Gives back every seat held by the order (cancelled, expired, refunded). */
    public function release(Order $order): void
    {
        $items = array_map(static fn (OrderItem $i): string => $i->getId()->toRfc4122(), $order->getItems()->toArray());
        if ([] === $items) {
            return;
        }

        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE event_seats SET order_item_id = NULL WHERE order_item_id IN (:items)',
            ['items' => $items],
            ['items' => ArrayParameterType::STRING],
        );
    }

    /**
     * Labels of the seats among $seats taken by someone else than $claimer
     * (after a partial claim(), its own rows are already marked within the transaction).
     *
     * @param list<EventSeat> $seats
     *
     * @return list<string>
     */
    public function takenLabels(array $seats, OrderItem $claimer): array
    {
        /** @var list<string> */
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            <<<'SQL'
                SELECT vs.name || ' · Rang ' || s.row_label || ' · Siège ' || s.number
                FROM event_seats es
                JOIN seats s ON s.id = es.seat_id
                JOIN venue_sections vs ON vs.id = s.section_id
                WHERE es.id IN (:ids) AND es.order_item_id IS NOT NULL AND es.order_item_id <> :claimer
                ORDER BY vs.position, s.row_index, s.number
                SQL,
            ['ids' => array_map(static fn (EventSeat $s): string => $s->getId()->toRfc4122(), $seats), 'claimer' => $claimer->getId()->toRfc4122()],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    /** Is any event plan using this seat? (then it cannot be toggled any more) */
    public function isSeatUsed(Seat $seat): bool
    {
        return $this->count(['seat' => $seat]) > 0;
    }

    /** Is any event plan using a seat of this block? (then it cannot be deleted) */
    public function isSectionUsed(VenueSection $section): bool
    {
        return (bool) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM event_seats es JOIN seats s ON s.id = es.seat_id WHERE s.section_id = :section)',
            ['section' => $section->getId()->toRfc4122()],
        );
    }

    public function hasSeatsForEvent(Event $event): bool
    {
        return $this->count(['event' => $event]) > 0;
    }
}
