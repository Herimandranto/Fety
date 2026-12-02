<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ComparisonFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\FreeTextQueryFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Doctrine\Extension\EventVisibilityExtension;
use App\Dto\Event\CancelEventRequest;
use App\Entity\Trait\TimestampableTrait;
use App\Enum\EventCategory;
use App\Enum\EventStatus;
use App\Repository\EventRepository;
use App\State\AssignOwnerProcessor;
use App\State\Event\EventTransitionProcessor;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Serialization groups:
 *  - event:list   fields of the catalog cards
 *  - event:item   + details of the event page
 *  - event:owner  + figures only the organizer sees (quotas, sales)
 *  - event:write  what the organizer may send
 */
#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ORM\Table(name: 'events')]
#[ORM\Index(name: 'idx_event_status_starts', columns: ['status', 'starts_at'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    operations: [
        new GetCollection(
            description: 'Catalogue public : événements publiés.',
            normalizationContext: ['groups' => ['event:list']],
            order: ['startsAt' => 'ASC'],
            parameters: [
                'q' => new QueryParameter(
                    filter: new FreeTextQueryFilter(new OrFilter(new PartialSearchFilter())),
                    properties: ['title', 'venue.name', 'venue.city'],
                    description: 'Recherche dans le titre, la salle et la ville.',
                ),
                'category' => new QueryParameter(filter: new ExactFilter(), property: 'category'),
                'city' => new QueryParameter(filter: new PartialSearchFilter(), property: 'venue.city'),
                'slug' => new QueryParameter(filter: new ExactFilter(), property: 'slug'),
                'startsAt' => new QueryParameter(
                    filter: new ComparisonFilter(new ExactFilter()),
                    property: 'startsAt',
                    description: 'Ex. startsAt[gte]=2026-12-01T00:00:00Z',
                ),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['startsAt', 'title', 'publishedAt']),
            ],
        ),
        new Get(),
        new Post(
            description: 'Crée un événement (brouillon).',
            security: "is_granted('ROLE_ORGANIZER')",
            validationContext: ['groups' => ['Default', 'event:create']],
            processor: AssignOwnerProcessor::class,
        ),
        new Patch(security: "is_granted('EVENT_EDIT', object)"),
        new Delete(security: "is_granted('EVENT_DELETE', object)"),
        new Post(
            uriTemplate: '/events/{id}/publish',
            status: 200,
            description: 'Publie l\'événement : il apparaît au catalogue et les ventes ouvrent.',
            security: "is_granted('EVENT_MANAGE', object)",
            read: true,
            deserialize: false,
            validate: false,
            processor: EventTransitionProcessor::class,
            extraProperties: ['transition' => 'publish'],
            name: 'event_publish',
        ),
        new Post(
            uriTemplate: '/events/{id}/cancel',
            status: 200,
            description: 'Annule l\'événement (les acheteurs seront remboursés).',
            security: "is_granted('EVENT_MANAGE', object)",
            denormalizationContext: ['groups' => ['event:cancel']],
            input: CancelEventRequest::class,
            read: true,
            processor: EventTransitionProcessor::class,
            extraProperties: ['transition' => 'cancel'],
            name: 'event_cancel',
        ),
        new GetCollection(
            uriTemplate: '/organizer/events',
            description: 'Back-office : les événements de l\'organisateur connecté, tous statuts.',
            security: "is_granted('ROLE_ORGANIZER')",
            normalizationContext: ['groups' => ['event:list', 'event:owner']],
            order: ['startsAt' => 'DESC'],
            parameters: [
                'status' => new QueryParameter(filter: new ExactFilter(), property: 'status'),
                'q' => new QueryParameter(filter: new PartialSearchFilter(), property: 'title'),
            ],
            name: EventVisibilityExtension::ORGANIZER_COLLECTION,
        ),
        new Get(
            uriTemplate: '/organizer/events/{id}',
            security: "is_granted('EVENT_MANAGE', object)",
            normalizationContext: ['groups' => ['event:list', 'event:item', 'event:owner']],
            name: 'organizer_event',
        ),
    ],
    normalizationContext: ['groups' => ['event:list', 'event:item']],
    denormalizationContext: ['groups' => ['event:write']],
)]
class Event
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['event:list', 'order:read'])]
    private Uuid $id;

    /** Set server-side from the authenticated organizer (AssignOwnerProcessor). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['event:list'])]
    private ?User $organizer = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    #[Groups(['event:list', 'event:write'])]
    private ?Venue $venue = null;

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank]
    #[Assert\Length(min: 3, max: 150)]
    #[Groups(['event:list', 'order:read', 'event:write'])]
    private string $title = '';

    /** Generated from the title on creation (see EventSlugListener). */
    #[ORM\Column(length: 180, unique: true)]
    #[Groups(['event:list', 'order:read'])]
    private string $slug = '';

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 10000)]
    #[Groups(['event:item', 'event:write'])]
    private string $description = '';

    #[ORM\Column(length: 20, enumType: EventCategory::class)]
    #[Groups(['event:list', 'event:write'])]
    private EventCategory $category = EventCategory::Other;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Assert\NotNull]
    #[Assert\GreaterThan('now', message: 'L\'événement doit commencer dans le futur.', groups: ['event:create'])]
    #[Groups(['event:list', 'order:read', 'event:write'])]
    private ?\DateTimeImmutable $startsAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Assert\NotNull]
    #[Assert\GreaterThan(propertyPath: 'startsAt', message: 'La fin doit être postérieure au début.')]
    #[Groups(['event:list', 'order:read', 'event:write'])]
    private ?\DateTimeImmutable $endsAt = null;

    /** IANA time zone used to display dates to attendees. */
    #[ORM\Column(length: 64)]
    #[Assert\Timezone]
    #[Groups(['event:list', 'order:read', 'event:write'])]
    private string $timezone = 'Europe/Paris';

    /**
     * ISO 4217 code. All ticket prices of the event use this currency. Set by
     * the platform (PlatformSettings), never by the organizer.
     */
    #[ORM\Column(length: 3)]
    #[Assert\Currency]
    #[Groups(['event:list'])]
    private string $currency = 'EUR';

    #[ORM\Column(length: 500, nullable: true)]
    #[Assert\Url(requireTld: true)]
    #[Assert\Length(max: 500)]
    #[Groups(['event:list', 'order:read', 'event:write'])]
    private ?string $coverImageUrl = null;

    /** Managed only by the "event_publishing" workflow. */
    #[ORM\Column(length: 20, enumType: EventStatus::class)]
    #[Groups(['event:list'])]
    private EventStatus $status = EventStatus::Draft;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups(['event:item'])]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    #[Groups(['event:list'])]
    private ?string $cancellationReason = null;

    /**
     * Last ticket number handed out for this event. Only ever incremented in SQL
     * by TicketNumberAllocator (never written from PHP: no setter).
     */
    #[ORM\Column(options: ['default' => 0])]
    private int $lastTicketNumber = 0;

    /**
     * Seats of the venue plan put on sale (SeatingAssigner). Only counted here.
     *
     * @var Collection<int, EventSeat>
     */
    #[ORM\OneToMany(targetEntity: EventSeat::class, mappedBy: 'event', fetch: 'EXTRA_LAZY')]
    private Collection $eventSeats;

    /** Venue when loaded from the database: detects a venue change. */
    private ?string $loadedVenueId = null;

    /** @var Collection<int, TicketType> */
    #[ORM\OneToMany(targetEntity: TicketType::class, mappedBy: 'event', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    #[Groups(['event:list'])]
    private Collection $ticketTypes;

    public function __construct()
    {
        $this->id = Uuid::v7();
        $this->ticketTypes = new ArrayCollection();
        $this->eventSeats = new ArrayCollection();
    }

    #[ORM\PostLoad]
    public function rememberLoadedVenue(): void
    {
        $this->loadedVenueId = $this->venue?->getId()->toRfc4122();
    }

    /** Its seats are on another venue's plan: moving the event would orphan them. */
    #[Assert\Callback]
    public function validateVenueChange(ExecutionContextInterface $context): void
    {
        if (null !== $this->loadedVenueId
            && $this->venue?->getId()->toRfc4122() !== $this->loadedVenueId
            && $this->eventSeats->count() > 0) {
            $context->buildViolation('Des places du plan de salle sont déjà attribuées : retirez-les avant de changer de salle.')
                ->atPath('venue')
                ->addViolation();
        }
    }

    /**
     * Changing the venue of an event must keep the ticket quotas within its capacity.
     */
    #[Assert\Callback]
    public function validateCapacity(ExecutionContextInterface $context): void
    {
        $capacity = $this->venue?->getCapacity();
        if (null !== $capacity && $this->getTotalQuota() > $capacity) {
            $context->buildViolation('Cette salle ({{ capacity }} places) est trop petite pour les {{ total }} billets déjà prévus.')
                ->atPath('venue')
                ->setParameter('{{ capacity }}', (string) $capacity)
                ->setParameter('{{ total }}', (string) $this->getTotalQuota())
                ->addViolation();
        }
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

    public function getVenue(): ?Venue
    {
        return $this->venue;
    }

    public function setVenue(?Venue $venue): static
    {
        $this->venue = $venue;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = trim($title);

        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setDescription(string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getCategory(): EventCategory
    {
        return $this->category;
    }

    public function setCategory(EventCategory $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getStartsAt(): ?\DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function setStartsAt(?\DateTimeImmutable $startsAt): static
    {
        $this->startsAt = $startsAt;

        return $this;
    }

    public function getEndsAt(): ?\DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function setEndsAt(?\DateTimeImmutable $endsAt): static
    {
        $this->endsAt = $endsAt;

        return $this;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): static
    {
        $this->currency = strtoupper($currency);

        return $this;
    }

    public function getCoverImageUrl(): ?string
    {
        return $this->coverImageUrl;
    }

    public function setCoverImageUrl(?string $coverImageUrl): static
    {
        $this->coverImageUrl = $coverImageUrl;

        return $this;
    }

    public function getStatus(): EventStatus
    {
        return $this->status;
    }

    /**
     * Called by the workflow marking store only. Use WorkflowInterface::apply() instead.
     *
     * @param array<string, mixed> $context
     */
    public function setStatus(EventStatus $status, array $context = []): void
    {
        $this->status = $status;

        if (EventStatus::Published === $status) {
            $this->publishedAt ??= new \DateTimeImmutable();
        }
    }

    public function isPublished(): bool
    {
        return EventStatus::Published === $this->status;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getCancellationReason(): ?string
    {
        return $this->cancellationReason;
    }

    public function setCancellationReason(?string $cancellationReason): static
    {
        $this->cancellationReason = $cancellationReason;

        return $this;
    }

    /**
     * @return Collection<int, TicketType>
     */
    public function getTicketTypes(): Collection
    {
        return $this->ticketTypes;
    }

    public function addTicketType(TicketType $ticketType): static
    {
        if (!$this->ticketTypes->contains($ticketType)) {
            $this->ticketTypes->add($ticketType);
            $ticketType->setEvent($this);
        }

        return $this;
    }

    public function removeTicketType(TicketType $ticketType): static
    {
        $this->ticketTypes->removeElement($ticketType);

        return $this;
    }

    /** Sum of all ticket type quotas: must stay within the venue capacity. */
    public function getTotalQuota(): int
    {
        $total = 0;
        foreach ($this->ticketTypes as $ticketType) {
            $total += $ticketType->getQuota();
        }

        return $total;
    }

    #[Groups(['event:owner'])]
    public function getTotalSold(): int
    {
        $total = 0;
        foreach ($this->ticketTypes as $ticketType) {
            $total += $ticketType->getSold();
        }

        return $total;
    }

    /** Cheapest ticket ("à partir de" on catalog cards), null when no ticket type yet. */
    #[Groups(['event:list'])]
    public function getMinPriceCents(): ?int
    {
        $prices = $this->ticketTypes->map(static fn (TicketType $t): int => $t->getPriceCents())->toArray();

        return [] === $prices ? null : min($prices);
    }

    #[Groups(['event:list'])]
    public function isSoldOut(): bool
    {
        return !$this->ticketTypes->isEmpty() && $this->ticketTypes->forAll(static fn (int $i, TicketType $t): bool => $t->isSoldOut());
    }

    public function hasStarted(\DateTimeImmutable $now): bool
    {
        return null !== $this->startsAt && $this->startsAt <= $now;
    }
}
