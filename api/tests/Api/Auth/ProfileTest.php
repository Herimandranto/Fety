<?php

declare(strict_types=1);

namespace App\Tests\Api\Auth;

use App\Factory\UserFactory;
use App\Tests\Api\ApiTestCase;

final class ProfileTest extends ApiTestCase
{
    public function testUserCanUpdateTheirNameButNotTheirRolesOrEmail(): void
    {
        $user = UserFactory::createOne(['email' => 'lova@example.com', 'firstName' => 'Lova']);

        static::clientAs($user)->request('PATCH', '/api/me', [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['firstName' => 'Lovasoa', 'roles' => ['ROLE_ADMIN'], 'email' => 'hacker@example.com'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertJsonContains(['firstName' => 'Lovasoa', 'email' => 'lova@example.com', 'roles' => ['ROLE_USER']]);
    }

    public function testInvalidProfileUpdateIsRejected(): void
    {
        $user = UserFactory::createOne();

        static::clientAs($user)->request('PATCH', '/api/me', [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['lastName' => ''],
        ]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testAUserCannotReadAnotherUser(): void
    {
        $me = UserFactory::createOne();
        $other = UserFactory::createOne();

        static::clientAs($me)->request('GET', '/api/users/'.$other->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testChangingPasswordRequiresTheCurrentOneAndSignsEverythingOut(): void
    {
        $user = UserFactory::createOne(['email' => 'lova@example.com']);
        $client = static::clientAs($user);

        $client->request('POST', '/api/me/password', ['json' => ['currentPassword' => 'wrong', 'newPassword' => 'N3w-Str0ng-Passw0rd!']]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'currentPassword']]]);

        $client->request('POST', '/api/me/password', ['json' => ['currentPassword' => UserFactory::DEFAULT_PASSWORD, 'newPassword' => 'N3w-Str0ng-Passw0rd!']]);
        self::assertResponseStatusCodeSame(204);

        // Sessions are revoked: the refresh cookie of this client no longer works...
        $client->request('POST', '/api/auth/refresh');
        self::assertResponseStatusCodeSame(401);

        // ...and only the new password opens a new one.
        static::client()->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]]);
        self::assertResponseStatusCodeSame(401);
        static::client()->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => 'N3w-Str0ng-Passw0rd!']]);
        self::assertResponseIsSuccessful();
    }
}
