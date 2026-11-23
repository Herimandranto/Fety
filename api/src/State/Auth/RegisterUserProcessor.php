<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\ValidatorInterface;
use App\Dto\Auth\RegistrationRequest;
use App\Entity\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * POST /api/auth/register: RegistrationRequest (validated DTO) → new User.
 *
 * @implements ProcessorInterface<RegistrationRequest, User>
 */
final readonly class RegisterUserProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private ValidatorInterface $validator,
        #[Target('registration')]
        private RateLimiterFactoryInterface $registrationLimiter,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): User
    {
        $this->throttle($context['request'] ?? null);

        $user = (new User())
            ->setEmail($data->email)
            ->setFirstName($data->firstName)
            ->setLastName($data->lastName);

        if (RegistrationRequest::ORGANIZER === $data->accountType) {
            $user->setRoles([User::ROLE_ORGANIZER])->setOrganizationName($data->organizationName);
        }

        // Entity constraints (UniqueEntity on email...) → 422 with a proper violation list.
        $this->validator->validate($user);

        $user->setPassword($this->passwordHasher->hashPassword($user, $data->password));

        try {
            $this->entityManager->persist($user);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Two simultaneous sign-ups with the same e-mail: the unique index wins.
            throw new ConflictHttpException('Un compte existe déjà avec cet e-mail.');
        }

        return $user;
    }

    private function throttle(?Request $request): void
    {
        $limit = $this->registrationLimiter->create($request?->getClientIp() ?? 'unknown')->consume();

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - time(), 'Trop de créations de compte depuis cette adresse, réessayez plus tard.');
        }
    }
}
