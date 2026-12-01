<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Repository\VenueSectionRepository;
use App\Seating\RowLabels;
use App\State\Seating\CreateVenueSectionProcessor;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A block of numbered seats in a venue ("Parterre", "Balcon"...): rows from
 * $firstRow on, $seatsPerRow seats each, numbered 1… from left to right.
 *
 * The seats are generated on creation. The geometry (rows, seats per row) is
 * then fixed: to change it, delete the block and create it again, which is only
 * allowed while no event uses its seats. Admin only (venues are shared).
 *
 * $originX/$originY place the block on the plan, in seat units, so a plan can
 * show a balcony above the stalls or side stands left and right.
 */
#[ORM\Entity(repositoryClass: VenueSectionRepository::class)]
#[ORM\Table(name: 'venue_sections')]
#[ApiResource(
    operations: [
        new Get(),
        new Post(
            security: "is_granted('ROLE_ADMIN')",
            denormalizationContext: ['groups' => ['venue_section:create', 'venue_section:write']],
            processor: CreateVenueSectionProcessor::class,
        ),
        new Patch(security: "is_granted('ROLE_ADMIN')"),
        new Delete(security: "is_granted('VENUE_SECTION_DELETE', object)"),
    ],
    normalizationContext: ['groups' => ['venue_section:read']],
    denormalizationContext: ['groups' => ['venue_section:write']],
)]
class VenueSection
{
    public const string DEFAULT_COLOR = '#64748b';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['venue_section:read'])]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'sections')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['venue_section:read', 'venue_section:create'])]
    private ?Venue $venue = null;

    #[ORM\Column(length: 60)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 60)]
    #[Groups(['venue_section:read', 'venue_section:write'])]
    private string $name = '';

    #[ORM\Column]
    #[Groups(['venue_section:read', 'venue_section:write'])]
    private int $position = 0;

    #[ORM\Column]
    #[Assert\Range(min: 0, max: 500)]
    #[Groups(['venue_section:read', 'venue_section:write'])]
    private int $originX = 0;

    #[ORM\Column]
    #[Assert\Range(min: 0, max: 500)]
    #[Groups(['venue_section:read', 'venue_section:write'])]
    private int $originY = 0;

    /** Block color on the plan (background tint, label, admin seats). */
    #[ORM\Column(length: 7, options: ['default' => self::DEFAULT_COLOR])]
    #[Assert\NotBlank]
    #[Assert\CssColor(formats: Assert\CssColor::HEX_LONG, message: 'Couleur attendue au format #RRGGBB.')]
    #[Groups(['venue_section:read', 'venue_section:write'])]
    private string $color = self::DEFAULT_COLOR;

    #[ORM\Column(length: 3)]
    #[Assert\Regex('/^[A-Z]{1,2}$/', message: 'Rangée de départ : une ou deux lettres (A, AA…).')]
    #[Groups(['venue_section:read', 'venue_section:create'])]
    private string $firstRow = 'A';

    #[ORM\Column]
    #[Assert\Range(min: 1, max: 60)]
    #[Groups(['venue_section:read', 'venue_section:create'])]
    private int $rowCount = 1;

    #[ORM\Column]
    #[Assert\Range(min: 1, max: 80)]
    #[Groups(['venue_section:read', 'venue_section:create'])]
    private int $seatsPerRow = 1;

    /** @var Collection<int, Seat> */
    #[ORM\OneToMany(targetEntity: Seat::class, mappedBy: 'section', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['rowIndex' => 'ASC', 'number' => 'ASC'])]
    private Collection $seats;

    public function __construct()
    {
        $this->id = Uuid::v7();
        $this->seats = new ArrayCollection();
    }

    /** Creates the rows × seats grid. Called once, on creation. */
    public function generateSeats(): void
    {
        if (!$this->seats->isEmpty()) {
            throw new \LogicException('Seats are generated once, on creation.');
        }

        foreach (RowLabels::sequence($this->firstRow, $this->rowCount) as $rowIndex => $rowLabel) {
            for ($number = 1; $number <= $this->seatsPerRow; ++$number) {
                $this->seats->add(new Seat($this, $rowLabel, $rowIndex, $number));
            }
        }
    }

    public function getSeatCount(): int
    {
        return $this->rowCount * $this->seatsPerRow;
    }

    /**
     * Grid cells the block takes on the plan: its seats, plus the row-label
     * column on its left and the name line above. Keeping footprints apart
     * leaves an aisle between neighbouring blocks.
     *
     * @return array{x1: int, y1: int, x2: int, y2: int} exclusive upper bounds
     */
    public function getFootprint(): array
    {
        return [
            'x1' => $this->originX - 1,
            'y1' => $this->originY,
            'x2' => $this->originX + $this->seatsPerRow,
            'y2' => $this->originY + $this->rowCount + 1,
        ];
    }

    public function overlaps(self $other): bool
    {
        $a = $this->getFootprint();
        $b = $other->getFootprint();

        return $a['x1'] < $b['x2'] && $b['x1'] < $a['x2'] && $a['y1'] < $b['y2'] && $b['y1'] < $a['y2'];
    }

    #[Assert\Callback]
    public function validateNoOverlap(ExecutionContextInterface $context): void
    {
        foreach ($this->venue?->getSections() ?? [] as $other) {
            if ($other !== $this && $this->overlaps($other)) {
                $context->buildViolation(\sprintf('Ce bloc chevauche « %s » : déplacez-le.', $other->getName()))
                    ->atPath('originX')
                    ->setCode('section_overlap')
                    ->addViolation();

                return;
            }
        }
    }

    public function getColor(): string
    {
        return $this->color;
    }

    public function setColor(string $color): static
    {
        $this->color = strtolower(trim($color));

        return $this;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getVenue(): ?Venue
    {
        return $this->venue;
    }

    public function setVenue(?Venue $venue): static
    {
        $this->venue = $venue;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = trim($name);

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function getOriginX(): int
    {
        return $this->originX;
    }

    public function setOriginX(int $originX): static
    {
        $this->originX = $originX;

        return $this;
    }

    public function getOriginY(): int
    {
        return $this->originY;
    }

    public function setOriginY(int $originY): static
    {
        $this->originY = $originY;

        return $this;
    }

    public function getFirstRow(): string
    {
        return $this->firstRow;
    }

    public function setFirstRow(string $firstRow): static
    {
        $this->firstRow = strtoupper(trim($firstRow));

        return $this;
    }

    public function getRowCount(): int
    {
        return $this->rowCount;
    }

    public function setRowCount(int $rowCount): static
    {
        $this->rowCount = $rowCount;

        return $this;
    }

    public function getSeatsPerRow(): int
    {
        return $this->seatsPerRow;
    }

    public function setSeatsPerRow(int $seatsPerRow): static
    {
        $this->seatsPerRow = $seatsPerRow;

        return $this;
    }

    /**
     * @return Collection<int, Seat>
     */
    public function getSeats(): Collection
    {
        return $this->seats;
    }
}
