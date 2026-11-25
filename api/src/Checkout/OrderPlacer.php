<?php

declare(strict_types=1);

namespace App\Checkout;

use App\Dto\Order\CreateOrderRequest;
use App\Dto\Order\OrderLine;
use App\Entity\Event;
use App\Entity\Order;
use App\Entity\PromoCode;
use App\Entity\TicketType;
use App\Entity\User;
use App\Repository\OrderRepository;
use App\Repository\PromoCodeRepository;
use App\Repository\TicketTypeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Turns a cart into a pending order that HOLDS the seats for a few minutes.
 *
 * 1. Checks that need no locking (event on sale, max per order, promo code).
 * 2. One SQL transaction: atomic seat reservation per line (UPDATE … WHERE
 *    sold + n <= quota), atomic promo code use, order insert. Any failure rolls
 *    everything back: a customer never ends up with half a cart reserved.
 *
 * Free orders (total 0) skip payment and are confirmed immediately.
 */
final readonly class OrderPlacer
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TicketTypeRepository $ticketTypes,
        private PromoCodeRepository $promoCodes,
        private OrderRepository $orders,
        private OrderReferenceGenerator $references,
        #[Target('order')]
        private WorkflowInterface $orderWorkflow,
        private ClockInterface $clock,
        #[Autowire('%app.order_hold_minutes%')]
        private int $holdMinutes,
    ) {
    }

    public function place(User $customer, CreateOrderRequest $request): Order
    {
        $now = $this->clock->now();
        $lines = $this->mergeLines($request->items);
        $event = $this->assertSingleEventOnSale($lines, $now);

        if ($this->orders->hasPendingOrder($customer, $event, $now)) {
            throw new ConflictHttpException('Vous avez déjà une commande en attente de paiement pour cet événement : finalisez-la ou annulez-la.');
        }

        $promoCode = $this->findUsablePromoCode($event, $request->promoCode, $now);

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($lines as $index => [$ticketType, $quantity]) {
                if (!$this->ticketTypes->reserve($ticketType, $quantity)) {
                    throw CheckoutViolation::at("items[$index].quantity", $ticketType->isSoldOut() ? \sprintf('« %s » est complet.', $ticketType->getName()) : \sprintf('Il ne reste que %d place(s) en « %s ».', $ticketType->getRemaining(), $ticketType->getName()));
                }
            }

            if (null !== $promoCode && !$this->promoCodes->consume($promoCode)) {
                throw CheckoutViolation::at('promoCode', 'Ce code promo a atteint sa limite d\'utilisation.');
            }

            $order = new Order($customer, $event, $this->references->generate(), $now->modify(\sprintf('+%d minutes', $this->holdMinutes)));
            foreach ($lines as [$ticketType, $quantity]) {
                $order->addItem($ticketType, $quantity);
            }
            if (null !== $promoCode) {
                $order->applyPromoCode($promoCode);
            }
            $this->entityManager->persist($order);

            if ($order->isFree()) {
                $order->markPaid('free', null, $now);
                $this->orderWorkflow->apply($order, 'pay');
            }

            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return $order;
    }

    /**
     * Same ticket type twice in the cart → one line (quantities added up),
     * so maxPerOrder cannot be bypassed by splitting lines.
     *
     * @param list<OrderLine> $items
     *
     * @return array<int, array{TicketType, int}> keyed by the index of the first occurrence
     */
    private function mergeLines(array $items): array
    {
        /** @var array<string, int> $indexById */
        $indexById = [];
        /** @var array<int, TicketType> $ticketTypes */
        $ticketTypes = [];
        /** @var array<int, int> $quantities */
        $quantities = [];

        foreach ($items as $index => $item) {
            \assert($item->ticketType instanceof TicketType);
            $id = $item->ticketType->getId()->toRfc4122();
            if (isset($indexById[$id])) {
                $quantities[$indexById[$id]] += $item->quantity;
                continue;
            }
            $indexById[$id] = $index;
            $ticketTypes[$index] = $item->ticketType;
            $quantities[$index] = $item->quantity;
        }

        $lines = [];
        foreach ($ticketTypes as $index => $ticketType) {
            $lines[$index] = [$ticketType, $quantities[$index]];
        }

        return $lines;
    }

    /**
     * @param array<int, array{TicketType, int}> $lines
     */
    private function assertSingleEventOnSale(array $lines, \DateTimeImmutable $now): Event
    {
        $event = null;
        foreach ($lines as $index => [$ticketType, $quantity]) {
            $lineEvent = $ticketType->getEvent();
            \assert($lineEvent instanceof Event);

            if (null !== $event && $lineEvent !== $event) {
                throw CheckoutViolation::at("items[$index].ticketType", 'Une commande ne concerne qu\'un seul événement.');
            }
            $event = $lineEvent;

            if (!$ticketType->isOnSale($now)) {
                throw CheckoutViolation::at("items[$index].ticketType", \sprintf('« %s » n\'est pas en vente actuellement.', $ticketType->getName()));
            }
            if ($quantity > $ticketType->getMaxPerOrder()) {
                throw CheckoutViolation::at("items[$index].quantity", \sprintf('Maximum %d billet(s) « %s » par commande.', $ticketType->getMaxPerOrder(), $ticketType->getName()));
            }
        }
        \assert($event instanceof Event);

        return $event;
    }

    private function findUsablePromoCode(Event $event, ?string $code, \DateTimeImmutable $now): ?PromoCode
    {
        if (null === $code || '' === trim($code)) {
            return null;
        }

        $promoCode = $this->promoCodes->findOneForEvent($event, $code);
        if (null === $promoCode || !$promoCode->isUsable($now)) {
            throw CheckoutViolation::at('promoCode', 'Code promo invalide ou expiré.');
        }

        return $promoCode;
    }
}
