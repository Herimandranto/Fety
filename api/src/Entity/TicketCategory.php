<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Entity\Trait\TimestampableTrait;
use App\Repository\TicketCategoryRepository;
use App\State\AssignOwnerProcessor;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A reusable ticket category of an organizer ("VIP", "Or", "Fan zone"...), with
 * its display color. Each event prices it through a TicketType.
 *
 * A category used by a ticket type cannot be deleted (sales history keeps
 * pointing at it): it is archived instead, which hides it from new events.
 */
#[ORM\Entity(repositoryClass: TicketCategoryRepository::class)]
#[ORM\Table(name: 'ticket_categories')]
#[ORM\UniqueConstraint(name: 'uniq_ticket_category_organizer_name', columns: ['organizer_id', 'name'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['organizer', 'name'], message: 'Vous avez déjà une catégorie « {{ value }} ».', errorPath: 'name')]
#[ApiResource(
    operations: [
        new GetCollection(
            description: 'Les catégories de billets de l\'organisateur connecté (toutes pour un admin).',
            security: "is_granted('ROLE_ORGANIZER')",
            order: ['position' => 'ASC', 'name' => 'ASC'],
            parameters: [
                'archived' => new QueryParameter(filter: new ExactFilter(), property: 'archived'),
            ],
        ),
        new Get(security: "is_granted('TICKET_CATEGORY_EDIT', object)"),
        new Post(security: "is_granted('ROLE_ORGANIZER')", processor: AssignOwnerProcessor::class),
        new Patch(security: "is_granted('TICKET_CATEGORY_EDIT', object)"),
        new Delete(security: "is_granted('TICKET_CATEGORY_DELETE', object)"),
    ],
    normalizationContext: ['groups' => ['ticket_category:read']],
    denormalizationContext: ['groups' => ['ticket_category:write']],
)]
class TicketCategory
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['ticket_category:read', 'ticket_type:read', 'event:list'])]
    private Uuid $id;

    /** Set server-side from the authenticated organizer (AssignOwnerProcessor). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $organizer = null;

    #[ORM\Column(length: 40)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 40)]
    #[Groups(['ticket_category:read', 'ticket_category:write', 'ticket_type:read', 'event:list'])]
    private string $name = '';

    /** Hex color used on the seat map, cards and tickets. */
    #[ORM\Column(length: 7)]
    #[Assert\NotBlank]
    #[Assert\CssColor(formats: Assert\CssColor::HEX_LONG, message: 'Couleur attendue au format #RRGGBB.')]
    #[Groups(['ticket_category:read', 'ticket_category:write', 'ticket_type:read', 'event:list'])]
    private string $color = '#ff3d7f';

    #[ORM\Column(length: 300, nullable: true)]
    #[Assert\Length(max: 300)]
    #[Groups(['ticket_category:read', 'ticket_category:write'])]
    private ?string $description = null;

    #[ORM\Column]
    #[Groups(['ticket_category:read', 'ticket_category:write'])]
    private int $position = 0;

    /** Archived categories stay on past events but are not offered for new ones. */
    #[ORM\Column]
    #[Groups(['ticket_category:read', 'ticket_category:write'])]
    private bool $archived = false;

    public function __construct()
    {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOrganizer(): ?User
    {
        return $this->organizer;
    }

    public function setOrganizer(User $organizer): static
    {
        $this->organizer = $organizer;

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

    public function getColor(): string
    {
        return $this->color;
    }

    public function setColor(string $color): static
    {
        $this->color = strtolower($color);

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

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

    public function isArchived(): bool
    {
        return $this->archived;
    }

    public function setArchived(bool $archived): static
    {
        $this->archived = $archived;

        return $this;
    }
}
