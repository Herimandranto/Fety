<?php

declare(strict_types=1);

namespace App\State\Settings;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\PlatformSettings;
use App\Repository\PlatformSettingsRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Saves the settings and, in the same transaction, moves the events without
 * orders to the new currency (prices keep their amount: 35 € becomes 35 Ar,
 * the organizer adjusts them).
 *
 * @implements ProcessorInterface<PlatformSettings, PlatformSettings>
 */
final readonly class UpdatePlatformSettingsProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private PlatformSettingsRepository $settings,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): PlatformSettings
    {
        // $data may be a detached copy: write onto the managed row.
        $settings = $this->settings->current()->setCurrency($data->getCurrency());

        $counts = $this->em->wrapInTransaction(function () use ($settings): array {
            $this->em->flush();

            return $this->settings->switchEventsCurrency($settings->getCurrency());
        });

        $settings->switchedEvents = $counts['switched'];
        $settings->keptEvents = $counts['kept'];

        return $settings;
    }
}
