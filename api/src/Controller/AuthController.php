<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * These routes only exist so the firewall can match them: the security
 * listeners (json_login, refresh_jwt, logout) answer before any controller runs.
 *
 * @see config/packages/security.yaml
 */
#[Route('/api/auth', name: 'api_auth_')]
final class AuthController extends AbstractController
{
    #[Route('/login', name: 'login', methods: ['POST'])]
    public function login(): never
    {
        throw new \LogicException('Intercepted by the "login" firewall (json_login).');
    }

    #[Route('/refresh', name: 'refresh', methods: ['POST'])]
    public function refresh(): never
    {
        throw new \LogicException('Intercepted by the "api" firewall (refresh_jwt).');
    }

    #[Route('/logout', name: 'logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepted by the "api" firewall (logout).');
    }
}
