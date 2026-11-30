<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Dto\Auth\ChangePasswordRequest;
use App\Dto\Auth\RegistrationRequest;
use App\Entity\Trait\TimestampableTrait;
use App\Repository\UserRepository;
use App\State\Auth\ChangePasswordProcessor;
use App\State\Auth\CurrentUserProvider;
use App\State\Auth\RegisterUserProcessor;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['email'], message: 'Un compte existe déjà avec cet e-mail.')]
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/auth/register',
            status: 201,
            description: 'Crée un compte client ou organisateur.',
            input: RegistrationRequest::class,
            processor: RegisterUserProcessor::class,
            name: 'auth_register',
        ),
        // Canonical IRI of a user: readable by the user themself or an admin only.
        // Must be the FIRST Get: API Platform builds the @id of every User
        // (e.g. an event's organizer) from the first item operation; /me first
        // made every user's IRI "/api/me".
        new Get(security: "is_granted('ROLE_ADMIN') or object == user"),
        new Get(
            uriTemplate: '/me',
            description: 'Profil de l\'utilisateur connecté.',
            security: "is_granted('ROLE_USER')",
            provider: CurrentUserProvider::class,
            name: 'me_get',
        ),
        new Patch(
            uriTemplate: '/me',
            description: 'Modifie le profil de l\'utilisateur connecté.',
            security: "is_granted('ROLE_USER')",
            denormalizationContext: ['groups' => ['me:update']],
            provider: CurrentUserProvider::class,
            // No {id} in the URI: API Platform would skip the provider by default.
            read: true,
            name: 'me_update',
        ),
        new Post(
            uriTemplate: '/me/password',
            status: 204,
            description: 'Change le mot de passe puis déconnecte toutes les sessions.',
            security: "is_granted('ROLE_USER')",
            input: ChangePasswordRequest::class,
            output: false,
            processor: ChangePasswordProcessor::class,
            name: 'me_password',
        ),
    ],
    normalizationContext: ['groups' => ['user:read']],
)]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    use TimestampableTrait;

    public const string ROLE_CUSTOMER = 'ROLE_USER';
    public const string ROLE_ORGANIZER = 'ROLE_ORGANIZER';
    public const string ROLE_ADMIN = 'ROLE_ADMIN';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['user:read'])]
    private Uuid $id;

    #[ORM\Column(length: 180, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    #[Groups(['user:read'])]
    private string $email = '';

    /** @var list<string> */
    #[ORM\Column]
    #[Groups(['user:read'])]
    private array $roles = [];

    /** Hashed password (never the plain one, never serialized). */
    #[ORM\Column]
    private string $password = '';

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    #[Groups(['user:read', 'me:update'])]
    private string $firstName = '';

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    #[Groups(['user:read', 'me:update'])]
    private string $lastName = '';

    /** Public name shown on events (organizers only). */
    #[ORM\Column(length: 120, nullable: true)]
    #[Assert\Length(max: 120)]
    #[Groups(['user:read', 'me:update'])]
    private ?string $organizationName = null;

    public function __construct()
    {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = mb_strtolower(trim($email));

        return $this;
    }

    public function getUserIdentifier(): string
    {
        \assert('' !== $this->email, 'A persisted user always has an e-mail.');

        return $this->email;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        // Every account is at least a customer.
        return array_values(array_unique([...$this->roles, self::ROLE_CUSTOMER]));
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = array_values(array_unique($roles));

        return $this;
    }

    public function isOrganizer(): bool
    {
        return \in_array(self::ROLE_ORGANIZER, $this->getRoles(), true);
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $hashedPassword): static
    {
        $this->password = $hashedPassword;

        return $this;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): static
    {
        $this->firstName = trim($firstName);

        return $this;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): static
    {
        $this->lastName = trim($lastName);

        return $this;
    }

    public function getFullName(): string
    {
        return trim($this->firstName.' '.$this->lastName);
    }

    public function getOrganizationName(): ?string
    {
        return $this->organizationName;
    }

    public function setOrganizationName(?string $organizationName): static
    {
        $this->organizationName = $organizationName;

        return $this;
    }

    /** Name displayed publicly as the organizer of an event. */
    #[Groups(['event:list'])]
    public function getDisplayName(): string
    {
        return $this->organizationName ?? $this->getFullName();
    }
}
