<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Enum\EventStatus;
use App\Enum\OrderStatus;
use App\Factory\EventFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\WorkflowInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class WorkflowAndSlugTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testPublishingAnEventSetsPublishedAt(): void
    {
        $event = EventFactory::new()->startingIn(10)->create();
        $workflow = $this->workflow('event_publishing');

        // Guard listener: no ticket type yet → publish is blocked.
        self::assertSame(['cancel'], array_map(static fn ($t) => $t->getName(), $workflow->getEnabledTransitions($event)));

        $event->addTicketType(TicketTypeFactory::createOne(['event' => $event, 'quota' => 10]));
        self::assertSame(['publish', 'cancel'], array_map(static fn ($t) => $t->getName(), $workflow->getEnabledTransitions($event)));

        $workflow->apply($event, 'publish');

        self::assertSame(EventStatus::Published, $event->getStatus());
        self::assertNotNull($event->getPublishedAt());
    }

    public function testADraftEventCannotBeCompleted(): void
    {
        $event = EventFactory::createOne();

        $this->expectException(NotEnabledTransitionException::class);

        $this->workflow('event_publishing')->apply($event, 'complete');
    }

    public function testAPendingOrderCannotBeRefunded(): void
    {
        $order = new Order(UserFactory::createOne(), EventFactory::createOne(), 'FT-TEST0001', new \DateTimeImmutable('+15 minutes'));
        $workflow = $this->workflow('order');

        self::assertFalse($workflow->can($order, 'refund'));

        $workflow->apply($order, 'pay');
        self::assertSame(OrderStatus::Paid, $order->getStatus());
        self::assertTrue($workflow->can($order, 'refund'));
        self::assertFalse($workflow->can($order, 'expire'), 'a paid order never expires');
    }

    public function testSlugsAreUniqueAndReadable(): void
    {
        $first = EventFactory::createOne(['title' => 'Jazz & Blues à Lyon']);
        $second = EventFactory::createOne(['title' => 'Jazz & Blues à Lyon']);

        self::assertSame('jazz-blues-a-lyon', $first->getSlug());
        self::assertSame('jazz-blues-a-lyon-2', $second->getSlug());
    }

    private function workflow(string $name): WorkflowInterface
    {
        $workflow = self::getContainer()->get('state_machine.'.$name);
        \assert($workflow instanceof WorkflowInterface);

        return $workflow;
    }
}
