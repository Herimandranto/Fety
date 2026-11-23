<?php

declare(strict_types=1);

namespace App\Dto\Auth;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/auth/register. Never mapped directly onto the User entity:
 * the client cannot choose its roles or send a hashed password.
 */
final readonly class RegistrationRequest
{
    public const string CUSTOMER = 'customer';
    public const string ORGANIZER = 'organizer';

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Email]
        #[Assert\Length(max: 180)]
        public string $email = '',

        #[Assert\NotBlank]
        #[Assert\Length(min: 8, max: 4096)]
        #[Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM, message: 'Mot de passe trop faible : mélangez lettres, chiffres et symboles.')]
        #[Assert\NotCompromisedPassword(message: 'Ce mot de passe a fuité lors d\'une fuite de données connue, choisissez-en un autre.', skipOnError: true)]
        public string $password = '',

        #[Assert\NotBlank]
        #[Assert\Length(max: 80)]
        public string $firstName = '',

        #[Assert\NotBlank]
        #[Assert\Length(max: 80)]
        public string $lastName = '',

        #[Assert\Choice(choices: [self::CUSTOMER, self::ORGANIZER])]
        public string $accountType = self::CUSTOMER,

        #[Assert\When(
            expression: 'this.accountType === "organizer"',
            constraints: [new Assert\NotBlank(message: 'Le nom de l\'organisation est obligatoire pour un compte organisateur.')],
        )]
        #[Assert\Length(max: 120)]
        public ?string $organizationName = null,
    ) {
    }
}
