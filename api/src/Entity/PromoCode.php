<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Trait\TimestampableTrait;
use App\Repository\PromoCodeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Percentage discount on an event's orders. Usage counter changed atomically
 * (PromoCodeRepository::consume()), like the ticket stock.
 */
#[ORM\Entity(repositoryClass: PromoCodeRepository::class)]
#[ORM\Table(name: 'promo_codes')]
#[ORM\UniqueConstraint(name: 'uniq_promo_event_code', columns: ['event_id', 'code'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['event', 'code'], message: 'Ce code existe déjà pour cet événement.')]
class PromoCode
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Event $event = null;

    /** Stored upper-case, letters/digits/dash only. */
    #[ORM\Column(length: 32)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[A-Z0-9-]{3,32}$/', message: 'Code : 3 à 32 caractères, lettres, chiffres ou tirets.')]
    private string $code = '';

    #[ORM\Column(type: Types::SMALLINT)]
    #[Assert\Range(min: 1, max: 100)]
    private int $percentOff = 10;

    /** null = unlimited. */
    #[ORM\Column(nullable: true)]
    #[Assert\Positive]
    private ?int $maxUses = null;

    #[ORM\Column]
    private int $usedCount = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column]
    private bool $active = true;

    public function __construct()
    {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): ?Event
    {
        return $this->event;
    }

    public function setEvent(?Event $event): static
    {
        $this->event = $event;

        return $this;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function setCode(string $code): static
    {
        $this->code = strtoupper(trim($code));

        return $this;
    }

    public function getPercentOff(): int
    {
        return $this->percentOff;
    }

    public function setPercentOff(int $percentOff): static
    {
        $this->percentOff = $percentOff;

        return $this;
    }

    public function getMaxUses(): ?int
    {
        return $this->maxUses;
    }

    public function setMaxUses(?int $maxUses): static
    {
        $this->maxUses = $maxUses;

        return $this;
    }

    public function getUsedCount(): int
    {
        return $this->usedCount;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    public function isUsable(\DateTimeImmutable $now): bool
    {
        return $this->active
            && (null === $this->expiresAt || $now < $this->expiresAt)
            && (null === $this->maxUses || $this->usedCount < $this->maxUses);
    }

    /** Discount in cents for a given subtotal (rounded down: never give more than promised). */
    public function discountFor(int $subtotalCents): int
    {
        return intdiv($subtotalCents * $this->percentOff, 100);
    }
}
