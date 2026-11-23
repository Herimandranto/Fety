<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Doctrine\Common\State\PersistProcessor;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Event;
use App\Entity\User;
use App\Entity\Venue;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * On creation, the owner of an Event/Venue is the authenticated user — never a
 * value taken from the request body. Then delegates to API Platform's Doctrine
 * persist processor (decoration by composition).
 *
 * @implements ProcessorInterface<Event|Venue, Event|Venue>
 */
final readonly class AssignOwnerProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<Event|Venue, Event|Venue> $persistProcessor
     */
    public function __construct(
        #[Autowire(service: PersistProcessor::class)]
        private ProcessorInterface $persistProcessor,
        private Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Event|Venue
    {
        $user = $this->security->getUser();
        \assert($user instanceof User);

        match (true) {
            $data instanceof Event => $data->setOrganizer($user),
            $data instanceof Venue => $data->setCreatedBy($user),
        };

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
