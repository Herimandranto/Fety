<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use App\Repository\SeatRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;

/**
 * One physical seat of a venue block: row "C", number 12.
 *
 * Only "active" can change (a pillar, an aisle, a broken seat): an inactive seat
 * is never offered. Toggling is refused once an event plan uses the seat.
 */
#[ORM\Entity(repositoryClass: SeatRepository::class)]
#[ORM\Table(name: 'seats')]
#[ORM\UniqueConstraint(name: 'uniq_seat_section_row_number', columns: ['section_id', 'row_label', 'number'])]
#[ApiResource(
    operations: [
        new Get(),
        new Patch(security: "is_granted('SEAT_EDIT', object)"),
    ],
    normalizationContext: ['groups' => ['seat:read']],
    denormalizationContext: ['groups' => ['seat:write']],
)]
class Seat
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['seat:read'])]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'seats')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private VenueSection $section;

    #[ORM\Column(length: 3)]
    #[Groups(['seat:read'])]
    private string $rowLabel;

    /** 0 for the first row of the block: vertical position on the plan. */
    #[ORM\Column]
    private int $rowIndex;

    #[ORM\Column]
    #[Groups(['seat:read'])]
    private int $number;

    #[ORM\Column]
    #[Groups(['seat:read', 'seat:write'])]
    private bool $active = true;

    public function __construct(VenueSection $section, string $rowLabel, int $rowIndex, int $number)
    {
        $this->id = Uuid::v7();
        $this->section = $section;
        $this->rowLabel = $rowLabel;
        $this->rowIndex = $rowIndex;
        $this->number = $number;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getSection(): VenueSection
    {
        return $this->section;
    }

    public function getRowLabel(): string
    {
        return $this->rowLabel;
    }

    public function getRowIndex(): int
    {
        return $this->rowIndex;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    /** "Parterre · Rang C · Siège 12": printed on the ticket. */
    #[Groups(['seat:read'])]
    public function getLabel(): string
    {
        return self::label($this->section->getName(), $this->rowLabel, $this->number);
    }

    public static function label(string $section, string $row, int $number): string
    {
        return \sprintf('%s · Rang %s · Siège %d', $section, $row, $number);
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
}
