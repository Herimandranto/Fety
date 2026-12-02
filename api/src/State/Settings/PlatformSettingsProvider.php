<?php

declare(strict_types=1);

namespace App\State\Settings;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\PlatformSettings;
use App\Repository\PlatformSettingsRepository;

/**
 * @implements ProviderInterface<PlatformSettings>
 */
final readonly class PlatformSettingsProvider implements ProviderInterface
{
    public function __construct(private PlatformSettingsRepository $settings)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): PlatformSettings
    {
        return $this->settings->current();
    }
}
