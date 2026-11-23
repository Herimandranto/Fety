<?php

declare(strict_types=1);

namespace App\Dto\Auth;

use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/me/password.
 */
final readonly class ChangePasswordRequest
{
    public function __construct(
        /** Checked against the hash of the authenticated user. */
        #[UserPassword(message: 'Mot de passe actuel incorrect.')]
        public string $currentPassword = '',

        #[Assert\NotBlank]
        #[Assert\Length(min: 8, max: 4096)]
        #[Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM, message: 'Mot de passe trop faible : mélangez lettres, chiffres et symboles.')]
        #[Assert\NotCompromisedPassword(skipOnError: true)]
        #[Assert\NotEqualTo(propertyPath: 'currentPassword', message: 'Le nouveau mot de passe doit être différent de l\'ancien.')]
        public string $newPassword = '',
    ) {
    }
}
