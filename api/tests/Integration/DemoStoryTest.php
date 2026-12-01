<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Factory\EventFactory;
use App\Seating\SeatPlanQueries;
use App\Story\DemoStory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * The demo dataset (doctrine:fixtures:load, live demo) must keep loading and
 * stay consistent with the business rules as the model evolves.
 */
final class DemoStoryTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testTheDemoDatasetLoadsWithSeatPlansAndGeneralAdmission(): void
    {
        DemoStory::load();
        $db = self::getContainer()->get(Connection::class);

        // Seated quotas match the painted seats, and every event fits its venue.
        self::assertSame(0, (int) $db->fetchOne(<<<'SQL'
            SELECT COUNT(*) FROM ticket_types tt
            WHERE tt.kind = 'seated' AND tt.quota <> (SELECT COUNT(*) FROM event_seats es WHERE es.ticket_type_id = tt.id)
            SQL));
        self::assertSame(0, (int) $db->fetchOne(<<<'SQL'
            SELECT COUNT(*) FROM events e JOIN venues v ON v.id = e.venue_id
            WHERE (SELECT SUM(quota) FROM ticket_types WHERE event_id = e.id) > v.capacity
            SQL));

        $festival = EventFactory::find(['title' => 'Festival des Lumières Électro']);
        $kinds = array_map(static fn ($tt) => [$tt->getName(), $tt->getKind()->value, $tt->getQuota()], $festival->getTicketTypes()->toArray());
        self::assertContains(['Fan zone', 'general', 2000], $kinds);
        self::assertContains(['VIP', 'seated', 120], $kinds, 'Parterre rows A–D × 30 seats');

        $map = self::getContainer()->get(SeatPlanQueries::class)->eventSeatMap($festival);
        self::assertSame(['Tribune Gauche', 'Parterre', 'Tribune Droite'], array_column($map['sections'], 'name'));
        self::assertSame('#f59e0b', array_column($map['ticketTypes'], 'color', 'name')['VIP']);
    }
}
