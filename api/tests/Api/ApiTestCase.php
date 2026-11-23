<?php

declare(strict_types=1);

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase as BaseApiTestCase;
use ApiPlatform\Test\Client;
use App\Entity\User;
use App\Factory\UserFactory;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Base class for HTTP tests: real kernel, real database (rolled back after each
 * test by DAMA), requests sent through the full Symfony stack.
 */
abstract class ApiTestCase extends BaseApiTestCase
{
    use Factories;
    use ResetDatabase;

    protected static ?bool $alwaysBootKernel = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Rate limiters, JWT blocklist and refresh token reuse detection live in
        // cache pools. They must survive kernel reboots between two requests of
        // the same test (so no array cache), but each test starts clean.
        $container = static::getContainer();
        $container->get('cache.global_clearer')->clear($container->getParameter('kernel.cache_dir'));
    }

    /**
     * HTTPS base URI: the refresh token cookie is "Secure", BrowserKit only
     * sends it back over https.
     */
    protected static function client(): Client
    {
        return static::createClient([], [
            'base_uri' => 'https://localhost',
            'headers' => ['Accept' => 'application/json'],
        ]);
    }

    /**
     * Client already carrying a valid JWT for $user.
     *
     * Careful: API Platform's test client is a shared service. Calling client()
     * or clientAs() again changes the identity of every Client variable.
     */
    protected static function clientAs(User $user): Client
    {
        $client = static::client();
        $response = $client->request('POST', '/api/auth/login', ['json' => [
            'email' => $user->getEmail(),
            'password' => UserFactory::DEFAULT_PASSWORD,
        ]]);
        self::assertResponseIsSuccessful();

        $client->setDefaultOptions([
            'base_uri' => 'https://localhost',
            'headers' => ['Accept' => 'application/json'],
            'auth_bearer' => $response->toArray()['token'],
        ]);

        return $client;
    }
}
