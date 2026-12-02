<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\FreeTextQueryFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Entity\Trait\TimestampableTrait;
use App\Repository\VenueRepository;
use App\State\AssignOwnerProcessor;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: VenueRepository::class)]
#[ORM\Table(name: 'venues')]
#[ORM\Index(name: 'idx_venue_city', columns: ['city'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    operations: [
        new GetCollection(
            order: ['name' => 'ASC'],
            parameters: [
                'q' => new QueryParameter(filter: new FreeTextQueryFilter(new OrFilter(new PartialSearchFilter())), properties: ['name', 'city']),
                'city' => new QueryParameter(filter: new PartialSearchFilter(), property: 'city'),
            ],
        ),
        new Get(),
        // Venues and their seat plans are shared by all organizers: admins manage them.
        new Post(security: "is_granted('ROLE_ADMIN')", processor: AssignOwnerProcessor::class),
        new Patch(security: "is_granted('ROLE_ADMIN')"),
        // Blocks and seats go with it (ON DELETE CASCADE); refused once an event is held there.
        new Delete(security: "is_granted('VENUE_DELETE', object)"),
    ],
    normalizationContext: ['groups' => ['venue:read']],
    denormalizationContext: ['groups' => ['venue:write']],
)]
class Venue
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['venue:read'])]
    private Uuid $id;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    #[Groups(['venue:read', 'venue:write', 'event:list'])]
    private string $name = '';

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Groups(['venue:read', 'venue:write', 'event:item'])]
    private string $address = '';

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    #[Groups(['venue:read', 'venue:write', 'event:list'])]
    private string $city = '';

    /** ISO 3166-1 alpha-2 code, e.g. "MG", "FR". */
    #[ORM\Column(length: 2)]
    #[Assert\NotBlank]
    #[Assert\Country]
    #[Groups(['venue:read', 'venue:write', 'event:list'])]
    private string $country = 'FR';

    /** Maximum number of people: the sum of ticket quotas of an event can't exceed it. */
    #[ORM\Column]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(200000)]
    #[Groups(['venue:read', 'venue:write', 'event:owner'])]
    private int $capacity = 0;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: -90, max: 90)]
    #[Groups(['venue:read', 'venue:write', 'event:item'])]
    private ?float $latitude = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: -180, max: 180)]
    #[Groups(['venue:read', 'venue:write', 'event:item'])]
    private ?float $longitude = null;

    /** Drawn at the top of the seat plan ("SCÈNE", "RING", "ÉCRAN"). */
    #[ORM\Column(length: 40, nullable: true)]
    #[Assert\Length(max: 40)]
    #[Groups(['venue:read', 'venue:write'])]
    private ?string $stageLabel = null;

    /** Admin who registered the venue. Set server-side, never from the payload. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $createdBy = null;

    /** @var Collection<int, VenueSection> */
    #[ORM\OneToMany(targetEntity: VenueSection::class, mappedBy: 'venue')]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $sections;

    public function __construct()
    {
        $this->id = Uuid::v7();
        $this->sections = new ArrayCollection();
    }

    /**
     * @return Collection<int, VenueSection>
     */
    public function getSections(): Collection
    {
        return $this->sections;
    }

    /** Numbered seats laid out on the plan (0 = no seat plan: general admission only). */
    #[Groups(['venue:read', 'event:item'])]
    public function getSeatCount(): int
    {
        $count = 0;
        foreach ($this->sections as $section) {
            $count += $section->getSeatCount();
        }

        return $count;
    }

    public function getStageLabel(): ?string
    {
        return $this->stageLabel;
    }

    public function setStageLabel(?string $stageLabel): static
    {
        $this->stageLabel = $stageLabel;

        return $this;
    }

    public function getId(): Uuid
    {
        return $this->id;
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

    public function getAddress(): string
    {
        return $this->address;
    }

    public function setAddress(string $address): static
    {
        $this->address = trim($address);

        return $this;
    }

    public function getCity(): string
    {
        return $this->city;
    }

    public function setCity(string $city): static
    {
        $this->city = trim($city);

        return $this;
    }

    public function getCountry(): string
    {
        return $this->country;
    }

    public function setCountry(string $country): static
    {
        $this->country = strtoupper($country);

        return $this;
    }

    public function getCapacity(): int
    {
        return $this->capacity;
    }

    public function setCapacity(int $capacity): static
    {
        $this->capacity = $capacity;

        return $this;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLatitude(?float $latitude): static
    {
        $this->latitude = $latitude;

        return $this;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function setLongitude(?float $longitude): static
    {
        $this->longitude = $longitude;

        return $this;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function setCreatedBy(User $createdBy): static
    {
        $this->createdBy = $createdBy;

        return $this;
    }
}
