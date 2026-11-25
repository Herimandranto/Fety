<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Factory\EventFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Proves the "no overselling" guarantee under REAL concurrency: N buyers fire
 * POST /api/orders at the same instant (parallel HTTP requests, handled by
 * parallel PHP threads, each with its own database connection) for a ticket
 * type that has fewer seats than buyers.
 *
 *   docker compose exec php bin/console app:checkout:rush --buyers=20 --seats=5
 *   docker compose exec php bin/console app:checkout:rush --clicks=2   # + double clicks
 *
 * Expected: exactly --seats orders created, the others refused, sold == quota.
 * Data is created in the dev database, then deleted.
 */
#[When(env: 'dev')]
#[AsCommand(name: 'app:checkout:rush', description: 'Simulates a ticket rush: concurrent buyers, few seats, checks nothing is oversold.')]
final readonly class CheckoutRushCommand
{
    public function __construct(
        private JWTTokenManagerInterface $jwtManager,
        private Connection $connection,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Concurrent buyers')] int $buyers = 20,
        #[Option(description: 'Seats on sale')] int $seats = 5,
        #[Option(description: 'Simultaneous requests per buyer (2 = double click)')] int $clicks = 1,
        #[Option(description: 'API base URL, seen from this container')] string $url = 'http://localhost',
    ): int {
        $io->title(\sprintf('Rush : %d acheteurs × %d clic(s) pour %d place(s)', $buyers, $clicks, $seats));

        $ticketType = TicketTypeFactory::createOne([
            'event' => EventFactory::new()->published()->startingIn(30)->with(['title' => 'Rush test '.date('H:i:s')]),
            'name' => 'Rush',
            'quota' => $seats,
            'maxPerOrder' => 1,
        ]);
        $event = $ticketType->getEvent();
        \assert(null !== $event);
        /** @var list<User> $users */
        $users = UserFactory::createMany($buyers);

        $body = ['items' => [['ticketType' => '/api/ticket_types/'.$ticketType->getId(), 'quantity' => 1]]];
        $tokens = array_map($this->jwtManager->create(...), $users);

        try {
            // All requests are started before any response is read: curl multi
            // sends them in parallel.
            $httpClient = HttpClient::create(); // dev-only dependency, not a service
            $start = microtime(true);
            $responses = [];
            foreach ($tokens as $token) {
                for ($i = 0; $i < $clicks; ++$i) {
                    $responses[] = $httpClient->request('POST', $url.'/api/orders', [
                        'auth_bearer' => $token,
                        'json' => $body,
                        'headers' => ['Accept' => 'application/json'],
                    ]);
                }
            }

            $statuses = [];
            foreach ($responses as $response) {
                $status = $response->getStatusCode();
                $statuses[$status] = ($statuses[$status] ?? 0) + 1;
            }
            ksort($statuses);
            $elapsed = microtime(true) - $start;

            $sold = (int) $this->connection->fetchOne('SELECT sold FROM ticket_types WHERE id = ?', [$ticketType->getId()->toRfc4122()]);
            $orders = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM orders WHERE event_id = ?', [$event->getId()->toRfc4122()]);

            $io->table(['HTTP', 'Réponses', 'Signification'], array_map(
                static fn (int $status, int $count): array => [$status, $count, match ($status) {
                    201 => 'commande créée, place bloquée',
                    409 => 'refusée : requête en double du même client (lock)',
                    422 => 'refusée : plus assez de places',
                    default => 'inattendu',
                }],
                array_keys($statuses),
                $statuses,
            ));
            $io->definitionList(
                ['Durée' => \sprintf('%.2f s pour %d requêtes', $elapsed, \count($responses))],
                ['Commandes en base' => $orders],
                ['Places vendues / quota' => \sprintf('%d / %d', $sold, $seats)],
            );

            $expected = min($seats, $buyers);
            if ($sold !== $orders || $orders !== $expected || ($statuses[201] ?? 0) !== $expected) {
                $io->error(\sprintf('Incohérence : %d commandes attendues.', $expected));

                return Command::FAILURE;
            }

            $io->success('Aucune survente : chaque place vendue correspond à exactement une commande.');

            return Command::SUCCESS;
        } finally {
            $this->cleanUp($event->getId()->toRfc4122(), $event->getVenue()?->getId()->toRfc4122(), $event->getOrganizer()?->getId()->toRfc4122(), $users);
        }
    }

    /**
     * @param list<User> $users
     */
    private function cleanUp(string $eventId, ?string $venueId, ?string $organizerId, array $users): void
    {
        $userIds = array_filter([$organizerId, ...array_map(static fn (User $u): string => $u->getId()->toRfc4122(), $users)]);

        $this->connection->transactional(static function (Connection $db) use ($eventId, $venueId, $userIds): void {
            $db->executeStatement('DELETE FROM tickets WHERE event_id = ?', [$eventId]);
            $db->executeStatement('DELETE FROM orders WHERE event_id = ?', [$eventId]); // items cascade
            $db->executeStatement('DELETE FROM events WHERE id = ?', [$eventId]); // ticket types cascade
            if (null !== $venueId) {
                $db->executeStatement('DELETE FROM venues WHERE id = ?', [$venueId]);
            }
            $db->executeStatement('DELETE FROM users WHERE id IN (?)', [$userIds], [ArrayParameterType::STRING]);
        });
    }
}
