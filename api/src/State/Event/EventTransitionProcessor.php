<?php

declare(strict_types=1);

namespace App\State\Event;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Dto\Event\CancelEventRequest;
use App\Entity\Event;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Workflow\TransitionBlocker;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * POST /api/events/{id}/publish and POST /api/events/{id}/cancel.
 *
 * The transition name comes from the operation's extra property "transition".
 * Business rules live in the workflow (guard listeners), not here: when a
 * transition is blocked, the blockers' messages become a 422 response.
 *
 * @implements ProcessorInterface<Event|CancelEventRequest, Event>
 */
final readonly class EventTransitionProcessor implements ProcessorInterface
{
    public function __construct(
        #[Target('event_publishing')]
        private WorkflowInterface $workflow,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Event
    {
        // With an input DTO, $data is the DTO and the loaded entity is in previous_data/read_data.
        $event = $data instanceof Event ? $data : ($context['request']?->attributes->get('read_data'));
        \assert($event instanceof Event);

        $transition = $operation->getExtraProperties()['transition'] ?? throw new \LogicException('Missing "transition" extra property.');

        $blockers = $this->workflow->buildTransitionBlockerList($event, $transition);
        if (!$blockers->isEmpty()) {
            $violations = new ConstraintViolationList();
            foreach ($blockers as $blocker) {
                $message = TransitionBlocker::BLOCKED_BY_MARKING === $blocker->getCode()
                    ? \sprintf('Action « %s » impossible : l\'événement est au statut « %s ».', $transition, $event->getStatus()->value)
                    : $blocker->getMessage();
                $violations->add(new ConstraintViolation($message, null, [], $event, '', null, null, $blocker->getCode()));
            }

            throw new ValidationException($violations);
        }

        if ($data instanceof CancelEventRequest) {
            $event->setCancellationReason($data->reason);
        }

        $this->workflow->apply($event, $transition);
        $this->entityManager->flush();

        return $event;
    }
}
