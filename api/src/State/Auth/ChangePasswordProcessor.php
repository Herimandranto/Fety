<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\Auth\ChangePasswordRequest;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RevokeRefreshTokenManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * POST /api/me/password. After the change every session is signed out:
 * refresh tokens are revoked and, thanks to block_jwts_on_revocation,
 * the JWTs already issued stop working too.
 *
 * @implements ProcessorInterface<ChangePasswordRequest, null>
 */
final readonly class ChangePasswordProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private UserPasswordHasherInterface $passwordHasher,
        private EntityManagerInterface $entityManager,
        private RevokeRefreshTokenManagerInterface $refreshTokens,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $user = $this->security->getUser();
        \assert($user instanceof User);

        $user->setPassword($this->passwordHasher->hashPassword($user, $data->newPassword));
        $this->entityManager->flush();

        $this->refreshTokens->revokeAllForUser($user);

        return null;
    }
}
