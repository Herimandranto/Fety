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
use App\Repository\EventSeatRepository;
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
 * A cart mixes general admission lines ("3 × Fan zone") and numbered seats
 * picked on the plan (grouped by their seated ticket type).
 *
 * 1. Checks that need no locking (event on sale, max per order, promo code).
 * 2. One SQL transaction: atomic stock reservation per ticket type (UPDATE …
 *    WHERE sold + n <= quota), atomic promo code use, order insert, then atomic
 *    claim of the picked seats (UPDATE … WHERE order_item_id IS NULL). Any
 *    failure rolls everything back: a customer never ends up with half a cart.
 *
 * Free orders (total 0) skip payment and are confirmed immediately.
 */
final readonly class OrderPlacer
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TicketTypeRepository $ticketTypes,
        private EventSeatRepository $eventSeats,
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
        $lines = [...$this->generalAdmissionLines($request->items), ...$this->seatLines($request->seats)];
        $event = $this->assertSingleEventOnSale($lines, $now);

        if ($this->orders->hasPendingOrder($customer, $event, $now)) {
            throw new ConflictHttpException('Vous avez déjà une commande en attente de paiement pour cet événement : finalisez-la ou annulez-la.');
        }

        $promoCode = $this->findUsablePromoCode($event, $request->promoCode, $now);

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($lines as $line) {
                if (!$this->ticketTypes->reserve($line->ticketType, $line->quantity)) {
                    $ticketType = $line->ticketType;
                    throw CheckoutViolation::at($line->quantityPath(), $ticketType->isSoldOut() ? \sprintf('« %s » est complet.', $ticketType->getName()) : \sprintf('Il ne reste que %d place(s) en « %s ».', $ticketType->getRemaining(), $ticketType->getName()));
                }
            }

            if (null !== $promoCode && !$this->promoCodes->consume($promoCode)) {
                throw CheckoutViolation::at('promoCode', 'Ce code promo a atteint sa limite d\'utilisation.');
            }

            $order = new Order($customer, $event, $this->references->generate(), $now->modify(\sprintf('+%d minutes', $this->holdMinutes)));
            $items = [];
            foreach ($lines as $key => $line) {
                $items[$key] = $order->addItem($line->ticketType, $line->quantity);
            }
            if (null !== $promoCode) {
                $order->applyPromoCode($promoCode);
            }
            $this->entityManager->persist($order);
            $this->entityManager->flush(); // the order lines must exist before seats point at them

            foreach ($lines as $key => $line) {
                if ([] === $line->seats) {
                    continue;
                }
                if (!$this->eventSeats->claim($items[$key], $line->seats)) {
                    throw CheckoutViolation::at('seats', \sprintf('Déjà réservé entre-temps : %s. Choisissez d\'autres places.', implode(', ', $this->eventSeats->takenLabels($line->seats, $items[$key]))));
                }
                foreach ($line->seats as $seat) {
                    $seat->heldBy($items[$key]);
                }
            }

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
     * @return array<string, CartLine>
     */
    private function generalAdmissionLines(array $items): array
    {
        $lines = [];
        foreach ($items as $index => $item) {
            $ticketType = $item->ticketType;
            \assert($ticketType instanceof TicketType);

            if ($ticketType->isSeated()) {
                throw CheckoutViolation::at("items[$index].ticketType", \sprintf('« %s » : choisissez vos places sur le plan de salle.', $ticketType->getName()));
            }

            $key = $ticketType->getId()->toRfc4122();
            if (isset($lines[$key])) {
                $lines[$key]->quantity += $item->quantity;
                continue;
            }
            $lines[$key] = new CartLine($ticketType, $item->quantity, "items[$index]");
        }

        return $lines;
    }

    /**
     * Picked seats, grouped by their seated ticket type (one order line each).
     *
     * @param list<string> $seatIds
     *
     * @return array<string, CartLine>
     */
    private function seatLines(array $seatIds): array
    {
        if ([] === $seatIds) {
            return [];
        }

        $seats = $this->eventSeats->findByIds($seatIds);
        if (\count($seats) !== \count($seatIds)) {
            throw CheckoutViolation::at('seats', 'Une des places choisies n\'existe pas ou n\'est plus en vente.');
        }

        $lines = [];
        foreach ($seats as $seat) {
            $ticketType = $seat->getTicketType();
            $key = 'seats:'.$ticketType->getId()->toRfc4122();
            $lines[$key] ??= new CartLine($ticketType, 0, 'seats');
            ++$lines[$key]->quantity;
            $lines[$key]->seats[] = $seat;
        }

        return $lines;
    }

    /**
     * @param array<string, CartLine> $lines
     */
    private function assertSingleEventOnSale(array $lines, \DateTimeImmutable $now): Event
    {
        $event = null;
        foreach ($lines as $line) {
            $ticketType = $line->ticketType;
            $lineEvent = $ticketType->getEvent();
            \assert($lineEvent instanceof Event);

            if (null !== $event && $lineEvent !== $event) {
                throw CheckoutViolation::at($line->ticketTypePath(), 'Une commande ne concerne qu\'un seul événement.');
            }
            $event = $lineEvent;

            if (!$ticketType->isOnSale($now)) {
                throw CheckoutViolation::at($line->ticketTypePath(), \sprintf('« %s » n\'est pas en vente actuellement.', $ticketType->getName()));
            }
            if ($line->quantity > $ticketType->getMaxPerOrder()) {
                throw CheckoutViolation::at($line->quantityPath(), \sprintf('Maximum %d billet(s) « %s » par commande.', $ticketType->getMaxPerOrder(), $ticketType->getName()));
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
