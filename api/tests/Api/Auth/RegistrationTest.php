<?php

declare(strict_types=1);

namespace App\Tests\Api\Auth;

use App\Entity\User;
use App\Factory\UserFactory;
use App\Tests\Api\ApiTestCase;

final class RegistrationTest extends ApiTestCase
{
    private const array VALID = [
        'email' => 'Nouveau@Example.com',
        'password' => 'Tr0ub4dour&3-horse',
        'firstName' => 'Mialy',
        'lastName' => 'Rabe',
    ];

    public function testACustomerCanRegister(): void
    {
        $response = static::client()->request('POST', '/api/auth/register', ['json' => self::VALID]);

        self::assertResponseStatusCodeSame(201);
        $data = $response->toArray();
        self::assertSame('nouveau@example.com', $data['email'], 'e-mail is normalized');
        self::assertSame(['ROLE_USER'], $data['roles']);
        self::assertArrayNotHasKey('password', $data);

        $user = UserFactory::repository()->findOneBy(['email' => 'nouveau@example.com']);
        self::assertNotNull($user);
        self::assertNotSame(self::VALID['password'], $user->getPassword(), 'password is hashed');
    }

    public function testAnOrganizerMustGiveAnOrganizationName(): void
    {
        static::client()->request('POST', '/api/auth/register', ['json' => [...self::VALID, 'accountType' => 'organizer']]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'organizationName']]]);

        $response = static::client()->request('POST', '/api/auth/register', ['json' => [
            ...self::VALID, 'accountType' => 'organizer', 'organizationName' => 'Tana Events',
        ]]);

        self::assertResponseStatusCodeSame(201);
        self::assertContains(User::ROLE_ORGANIZER, $response->toArray()['roles']);
    }

    public function testRolesCannotBeInjected(): void
    {
        $response = static::client()->request('POST', '/api/auth/register', ['json' => [...self::VALID, 'roles' => ['ROLE_ADMIN']]]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['ROLE_USER'], $response->toArray()['roles']);
    }

    public function testWeakPasswordAndInvalidEmailAreRejected(): void
    {
        $response = static::client()->request('POST', '/api/auth/register', ['json' => [...self::VALID, 'email' => 'not-an-email', 'password' => 'azerty']]);

        self::assertResponseStatusCodeSame(422);
        $paths = array_column($response->toArray(false)['violations'], 'propertyPath');
        self::assertContains('email', $paths);
        self::assertContains('password', $paths);
    }

    public function testEmailMustBeUnique(): void
    {
        UserFactory::createOne(['email' => 'nouveau@example.com']);

        static::client()->request('POST', '/api/auth/register', ['json' => self::VALID]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'email', 'message' => 'Un compte existe déjà avec cet e-mail.']]]);
    }

    public function testRegistrationIsRateLimitedPerIp(): void
    {
        $client = static::client();
        for ($i = 1; $i <= 5; ++$i) {
            $client->request('POST', '/api/auth/register', ['json' => [...self::VALID, 'email' => "user{$i}@example.com"]]);
            self::assertResponseStatusCodeSame(201);
        }

        $client->request('POST', '/api/auth/register', ['json' => [...self::VALID, 'email' => 'user6@example.com']]);

        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('Retry-After');
    }
}
