<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use App\Money\Currency;
use App\Repository\PlatformSettingsRepository;
use App\State\Settings\PlatformSettingsProvider;
use App\State\Settings\UpdatePlatformSettingsProcessor;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Platform-wide settings: a single row (id 1), read by everyone, changed by
 * admins only at /api/settings.
 *
 * The currency is the one new events are created in. Changing it also moves
 * the events that have no order yet; events with orders keep theirs (paid
 * amounts never change currency).
 */
#[ORM\Entity(repositoryClass: PlatformSettingsRepository::class)]
#[ORM\Table(name: 'platform_settings')]
#[ApiResource(
    shortName: 'Settings',
    operations: [
        new Get(uriTemplate: '/settings'),
        new Patch(uriTemplate: '/settings', security: "is_granted('ROLE_ADMIN')", processor: UpdatePlatformSettingsProcessor::class),
    ],
    provider: PlatformSettingsProvider::class,
    normalizationContext: ['groups' => ['settings:read']],
    denormalizationContext: ['groups' => ['settings:write']],
)]
class PlatformSettings
{
    public const int ID = 1;

    #[ORM\Id]
    #[ORM\Column]
    #[ApiProperty(identifier: true, readable: false)]
    private int $id = self::ID;

    #[ORM\Column(length: 3, options: ['default' => Currency::DEFAULT])]
    #[Assert\Choice(callback: [Currency::class, 'codes'], message: 'Devise non prise en charge.')]
    #[Groups(['settings:read', 'settings:write'])]
    private string $currency = Currency::DEFAULT;

    /** After a currency change: events moved to the new currency / kept (they have orders). Not stored. */
    #[Groups(['settings:read'])]
    public ?int $switchedEvents = null;

    #[Groups(['settings:read'])]
    public ?int $keptEvents = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): static
    {
        $this->currency = strtoupper(trim($currency));

        return $this;
    }

    /**
     * Currencies an admin can pick, with their label and symbol.
     *
     * @return list<array{code: string, label: string, symbol: string}>
     */
    #[Groups(['settings:read'])]
    public function getCurrencies(): array
    {
        return array_map(
            static fn (string $code): array => ['code' => $code, 'label' => Currency::SUPPORTED[$code][0], 'symbol' => Currency::SUPPORTED[$code][1]],
            Currency::codes(),
        );
    }
}
