<?php

declare(strict_types=1);

namespace App\Stats;

use App\Entity\Event;
use App\Entity\User;
use App\Enum\EventStatus;
use App\Enum\OrderStatus;
use App\Enum\TicketStatus;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Read side of the back-office: plain SQL aggregates (GROUP BY, FILTER,
 * generate_series), one round trip per block, whatever the number of orders.
 * Loading entities to count them in PHP would hydrate thousands of objects.
 *
 * Status values are inlined from the enums (constants of the code, never user
 * input); every user value goes through a bound parameter.
 */
final readonly class StatsQueries
{
    private const string PAID = OrderStatus::Paid->value;
    private const string PENDING = OrderStatus::Pending->value;
    private const string REFUNDED = OrderStatus::Refunded->value;

    public function __construct(
        private Connection $db,
        private ClockInterface $clock,
    ) {
    }

    public function salesFigures(Event $event): SalesFigures
    {
        $eventId = $event->getId()->toRfc4122();
        $ticketTypes = $this->ticketTypeSales($eventId);

        return new SalesFigures(
            summary: $this->summary($eventId, $ticketTypes),
            ticketTypes: $ticketTypes,
            salesByDay: $this->salesByDay($eventId, $event->getTimezone()),
            computedAt: $this->clock->now(),
        );
    }

    public function attendance(Event $event): Attendance
    {
        $eventId = $event->getId()->toRfc4122();
        $used = TicketStatus::Used->value;
        $valid = TicketStatus::Valid->value;

        /** @var array{issued: int, checked_in: int, last_check_in: ?string} $row */
        $row = $this->db->fetchAssociative(
            "SELECT COUNT(*) FILTER (WHERE status IN ('{$valid}', '{$used}')) AS issued,
                    COUNT(*) FILTER (WHERE status = '{$used}') AS checked_in,
                    MAX(used_at) AS last_check_in
             FROM tickets WHERE event_id = :event",
            ['event' => $eventId],
        );

        $slots = $this->db->fetchAllAssociative(
            "SELECT date_bin('15 minutes', used_at, TIMESTAMP '2000-01-01') AS slot, COUNT(*) AS entries
             FROM tickets
             WHERE event_id = :event AND status = '{$used}'
             GROUP BY slot ORDER BY slot",
            ['event' => $eventId],
        );

        $issued = (int) $row['issued'];
        $checkedIn = (int) $row['checked_in'];

        return new Attendance(
            ticketsIssued: $issued,
            checkedIn: $checkedIn,
            notYetArrived: $issued - $checkedIn,
            checkInRate: Ratio::of($checkedIn, $issued),
            lastCheckInAt: null === $row['last_check_in'] ? null : self::utc($row['last_check_in']),
            checkInsBySlot: array_map(
                static fn (array $slot): CheckInSlot => new CheckInSlot(self::utc((string) $slot['slot']), (int) $slot['entries']),
                $slots,
            ),
        );
    }

    /**
     * @return array{eventsByStatus: array<string, int>, ticketsSold: int, revenue: list<RevenueByCurrency>, upcomingEvents: list<UpcomingEvent>}
     */
    public function organizerOverview(User $organizer): array
    {
        $organizerId = $organizer->getId()->toRfc4122();
        $paid = self::PAID;
        $refunded = self::REFUNDED;

        $eventsByStatus = array_fill_keys(array_map(static fn (EventStatus $s): string => $s->value, EventStatus::cases()), 0);
        foreach ($this->db->fetchAllKeyValue(
            'SELECT status, COUNT(*) FROM events WHERE organizer_id = :organizer GROUP BY status',
            ['organizer' => $organizerId],
        ) as $status => $count) {
            $eventsByStatus[(string) $status] = (int) $count;
        }

        $ticketsSold = (int) $this->db->fetchOne(
            "SELECT COALESCE(SUM(oi.quantity), 0)
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             JOIN events e ON e.id = o.event_id
             WHERE e.organizer_id = :organizer AND o.status = '{$paid}'",
            ['organizer' => $organizerId],
        );

        $revenue = array_map(
            static fn (array $row): RevenueByCurrency => new RevenueByCurrency(
                currency: (string) $row['currency'],
                paidOrders: (int) $row['paid_orders'],
                netCents: (int) $row['net_cents'],
                refundedCents: (int) $row['refunded_cents'],
            ),
            $this->db->fetchAllAssociative(
                "SELECT o.currency,
                        COUNT(*) FILTER (WHERE o.status = '{$paid}') AS paid_orders,
                        COALESCE(SUM(o.total_cents) FILTER (WHERE o.status = '{$paid}'), 0) AS net_cents,
                        COALESCE(SUM(o.total_cents) FILTER (WHERE o.status = '{$refunded}'), 0) AS refunded_cents
                 FROM orders o
                 JOIN events e ON e.id = o.event_id
                 WHERE e.organizer_id = :organizer AND o.status IN ('{$paid}', '{$refunded}')
                 GROUP BY o.currency
                 ORDER BY o.currency",
                ['organizer' => $organizerId],
            ),
        );

        $published = EventStatus::Published->value;
        $upcoming = array_map(
            static fn (array $row): UpcomingEvent => new UpcomingEvent(
                id: (string) $row['id'],
                title: (string) $row['title'],
                startsAt: self::utc((string) $row['starts_at']),
                capacity: (int) $row['capacity'],
                sold: (int) $row['sold'],
                fillRate: Ratio::of((int) $row['sold'], (int) $row['capacity']),
            ),
            $this->db->fetchAllAssociative(
                "SELECT e.id, e.title, e.starts_at,
                        (SELECT COALESCE(SUM(tt.quota), 0) FROM ticket_types tt WHERE tt.event_id = e.id) AS capacity,
                        (SELECT COALESCE(SUM(oi.quantity), 0)
                           FROM order_items oi JOIN orders o ON o.id = oi.order_id
                          WHERE o.event_id = e.id AND o.status = '{$paid}') AS sold
                 FROM events e
                 WHERE e.organizer_id = :organizer AND e.status = '{$published}' AND e.ends_at > :now
                 ORDER BY e.starts_at, e.id
                 LIMIT 5",
                ['organizer' => $organizerId, 'now' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
            ),
        );

        return [
            'eventsByStatus' => $eventsByStatus,
            'ticketsSold' => $ticketsSold,
            'revenue' => $revenue,
            'upcomingEvents' => $upcoming,
        ];
    }

    /**
     * One row per ticket type. ticket_types.sold counts paid AND held seats
     * (it is the anti-oversell counter); the split comes from the orders.
     *
     * @return list<TicketTypeSales>
     */
    private function ticketTypeSales(string $eventId): array
    {
        $paid = self::PAID;
        $pending = self::PENDING;

        $rows = $this->db->fetchAllAssociative(
            "SELECT tt.id, tt.name, tt.price_cents, tt.quota,
                    COALESCE(SUM(oi.quantity) FILTER (WHERE o.status = '{$paid}'), 0) AS sold,
                    COALESCE(SUM(oi.quantity) FILTER (WHERE o.status = '{$pending}'), 0) AS held,
                    COALESCE(SUM(oi.quantity * oi.unit_price_cents) FILTER (WHERE o.status = '{$paid}'), 0) AS revenue_cents
             FROM ticket_types tt
             LEFT JOIN order_items oi ON oi.ticket_type_id = tt.id
             LEFT JOIN orders o ON o.id = oi.order_id
             WHERE tt.event_id = :event
             GROUP BY tt.id
             ORDER BY tt.position, tt.name",
            ['event' => $eventId],
        );

        return array_map(static function (array $row): TicketTypeSales {
            $quota = (int) $row['quota'];
            $sold = (int) $row['sold'];
            $held = (int) $row['held'];

            return new TicketTypeSales(
                id: (string) $row['id'],
                name: (string) $row['name'],
                priceCents: (int) $row['price_cents'],
                quota: $quota,
                sold: $sold,
                held: $held,
                available: max(0, $quota - $sold - $held),
                fillRate: Ratio::of($sold, $quota),
                revenueCents: (int) $row['revenue_cents'],
            );
        }, $rows);
    }

    /**
     * @param list<TicketTypeSales> $ticketTypes
     */
    private function summary(string $eventId, array $ticketTypes): SalesSummary
    {
        $orders = array_fill_keys(array_map(static fn (OrderStatus $s): string => $s->value, OrderStatus::cases()), 0);
        $totals = $discounts = [];

        foreach ($this->db->fetchAllAssociative(
            'SELECT status, COUNT(*) AS orders, SUM(total_cents) AS total_cents, SUM(discount_cents) AS discount_cents
             FROM orders WHERE event_id = :event GROUP BY status',
            ['event' => $eventId],
        ) as $row) {
            $status = (string) $row['status'];
            $orders[$status] = (int) $row['orders'];
            $totals[$status] = (int) $row['total_cents'];
            $discounts[$status] = (int) $row['discount_cents'];
        }

        $capacity = $sold = $held = 0;
        foreach ($ticketTypes as $ticketType) {
            $capacity += $ticketType->quota;
            $sold += $ticketType->sold;
            $held += $ticketType->held;
        }

        $net = $totals[self::PAID] ?? 0;
        $refunded = $totals[self::REFUNDED] ?? 0;

        return new SalesSummary(
            capacity: $capacity,
            sold: $sold,
            held: $held,
            available: max(0, $capacity - $sold - $held),
            fillRate: Ratio::of($sold, $capacity),
            orders: $orders,
            grossCents: $net + $refunded,
            refundedCents: $refunded,
            netCents: $net,
            discountCents: $discounts[self::PAID] ?? 0,
            averageOrderCents: $orders[self::PAID] > 0 ? intdiv($net, $orders[self::PAID]) : 0,
        );
    }

    /**
     * Paid orders grouped by day of payment in the event's time zone (a sale
     * at 23:30 in Paris belongs to that evening, not to the next UTC day).
     * generate_series fills the days without sales.
     *
     * @return list<DailySales>
     */
    private function salesByDay(string $eventId, string $timezone): array
    {
        $paid = self::PAID;

        $rows = $this->db->fetchAllAssociative(
            "WITH daily AS (
                SELECT (o.paid_at AT TIME ZONE 'UTC' AT TIME ZONE :tz)::date AS day,
                       COUNT(*) AS orders,
                       SUM((SELECT SUM(oi.quantity) FROM order_items oi WHERE oi.order_id = o.id)) AS tickets,
                       SUM(o.total_cents) AS revenue_cents
                FROM orders o
                WHERE o.event_id = :event AND o.status = '{$paid}'
                GROUP BY day
            )
            SELECT d::date AS day,
                   COALESCE(daily.orders, 0) AS orders,
                   COALESCE(daily.tickets, 0) AS tickets,
                   COALESCE(daily.revenue_cents, 0) AS revenue_cents
            FROM generate_series((SELECT MIN(day) FROM daily), (SELECT MAX(day) FROM daily), INTERVAL '1 day') AS d
            LEFT JOIN daily ON daily.day = d::date
            ORDER BY d",
            ['event' => $eventId, 'tz' => $timezone],
        );

        return array_map(static fn (array $row): DailySales => new DailySales(
            date: (string) $row['day'],
            orders: (int) $row['orders'],
            tickets: (int) $row['tickets'],
            revenueCents: (int) $row['revenue_cents'],
        ), $rows);
    }

    /** Dates are stored as UTC without time zone (UtcDateTimeImmutableType). */
    private static function utc(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
