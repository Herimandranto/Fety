<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Doctrine\Common\State\PersistProcessor;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\ValidatorInterface;
use App\Entity\Event;
use App\Entity\TicketCategory;
use App\Entity\User;
use App\Entity\Venue;
use App\Repository\PlatformSettingsRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * On creation, the owner of an Event/Venue/TicketCategory is the authenticated user — never a
 * value taken from the request body. Then delegates to API Platform's Doctrine
 * persist processor (decoration by composition).
 *
 * @implements ProcessorInterface<Event|Venue|TicketCategory, Event|Venue|TicketCategory>
 */
final readonly class AssignOwnerProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<Event|Venue|TicketCategory, Event|Venue|TicketCategory> $persistProcessor
     */
    public function __construct(
        #[Autowire(service: PersistProcessor::class)]
        private ProcessorInterface $persistProcessor,
        private Security $security,
        private ValidatorInterface $validator,
        private PlatformSettingsRepository $settings,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Event|Venue|TicketCategory
    {
        $user = $this->security->getUser();
        \assert($user instanceof User);

        match (true) {
            // New events sell in the platform currency, chosen by the admins.
            $data instanceof Event => $data->setOrganizer($user)->setCurrency($this->settings->currency()),
            $data instanceof Venue => $data->setCreatedBy($user),
            $data instanceof TicketCategory => $data->setOrganizer($user),
        };

        // Uniqueness per owner ("one VIP category per organizer") can only be
        // checked once the owner is known: API Platform validated before this.
        if ($data instanceof TicketCategory) {
            $this->validator->validate($data);
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
