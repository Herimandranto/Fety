<?php

declare(strict_types=1);

namespace App\State\Seating;

use ApiPlatform\Doctrine\Common\State\PersistProcessor;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Checkout\CheckoutViolation;
use App\Entity\VenueSection;
use App\Repository\VenueSectionRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * New venue block: checks the venue can hold that many seats, generates the
 * rows × seats grid, then persists everything.
 *
 * @implements ProcessorInterface<VenueSection, VenueSection>
 */
final readonly class CreateVenueSectionProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<VenueSection, VenueSection> $persistProcessor
     */
    public function __construct(
        #[Autowire(service: PersistProcessor::class)]
        private ProcessorInterface $persistProcessor,
        private VenueSectionRepository $sections,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): VenueSection
    {
        $venue = $data->getVenue();
        \assert(null !== $venue);

        $total = $this->sections->countSeats($venue) + $data->getSeatCount();
        if ($total > $venue->getCapacity()) {
            throw CheckoutViolation::at('rowCount', \sprintf('La salle compte %d places : ce bloc porterait le plan à %d sièges.', $venue->getCapacity(), $total));
        }

        $data->generateSeats();

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
