<?php

declare(strict_types=1);

namespace App\Tests\Api\Auth;

use App\Factory\UserFactory;
use App\Tests\Api\ApiTestCase;

final class AuthenticationTest extends ApiTestCase
{
    public function testLoginReturnsAJwtTheUserAndARefreshCookie(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com', 'firstName' => 'Lova']);

        $response = static::client()->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]]);

        self::assertResponseIsSuccessful();
        $data = $response->toArray();
        self::assertMatchesRegularExpression('/^[\w-]+\.[\w-]+\.[\w-]+$/', $data['token']);
        self::assertSame('Lova', $data['user']['firstName']);
        self::assertArrayNotHasKey('refresh_token', $data, 'refresh token only travels in the httpOnly cookie');

        $cookie = $response->getHeaders()['set-cookie'][0];
        self::assertStringContainsString('refresh_token=', $cookie);
        self::assertStringContainsStringIgnoringCase('httponly', $cookie);
        self::assertStringContainsStringIgnoringCase('path=/api/auth', $cookie);
    }

    public function testWrongPasswordIsRejected(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com']);

        static::client()->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => 'wrong']]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testLoginIsThrottledAfterFiveFailures(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com']);
        $client = static::client();

        for ($i = 0; $i < 5; ++$i) {
            $client->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => 'wrong']]);
        }
        // Even the right password is refused while throttled.
        $response = $client->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]]);

        self::assertResponseStatusCodeSame(401);
        self::assertStringStartsWith('Too many failed login attempts', $response->toArray(false)['message']);
    }

    public function testMeRequiresAToken(): void
    {
        static::client()->request('GET', '/api/me');

        self::assertResponseStatusCodeSame(401);
    }

    public function testMeReturnsTheAuthenticatedUser(): void
    {
        $user = UserFactory::createOne(['email' => 'lova@example.com']);

        static::clientAs($user)->request('GET', '/api/me');

        self::assertResponseIsSuccessful();
        self::assertJsonContains(['id' => $user->getId()->toRfc4122(), 'email' => 'lova@example.com']);
    }

    public function testRefreshRotatesTheTokenAndDetectsReuse(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com']);
        $client = static::client();
        $login = $client->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]]);
        $firstRefreshToken = $this->cookieValue($login->getHeaders()['set-cookie'][0]);

        // The browser sends the cookie automatically.
        $refresh = $client->request('POST', '/api/auth/refresh');
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', $refresh->toArray());
        $secondRefreshToken = $this->cookieValue($refresh->getHeaders()['set-cookie'][0]);
        self::assertNotSame($firstRefreshToken, $secondRefreshToken, 'single use: a new refresh token is issued');

        // An attacker replays the first (already used) token...
        $attacker = static::client();
        $attacker->request('POST', '/api/auth/refresh', ['headers' => ['Cookie' => 'refresh_token='.$firstRefreshToken]]);
        self::assertResponseStatusCodeSame(401);

        // ...which revokes the whole session: the legitimate token is dead too.
        $client->request('POST', '/api/auth/refresh');
        self::assertResponseStatusCodeSame(401);
    }

    public function testLogoutInvalidatesTheRefreshToken(): void
    {
        UserFactory::createOne(['email' => 'lova@example.com']);
        $client = static::client();
        $client->request('POST', '/api/auth/login', ['json' => ['email' => 'lova@example.com', 'password' => UserFactory::DEFAULT_PASSWORD]]);

        $client->request('POST', '/api/auth/logout');
        self::assertResponseIsSuccessful();

        $client->request('POST', '/api/auth/refresh');
        self::assertResponseStatusCodeSame(401);
    }

    private function cookieValue(string $setCookieHeader): string
    {
        if (1 !== preg_match('/refresh_token=([^;]+)/', $setCookieHeader, $matches)) {
            self::fail('No refresh_token in Set-Cookie: '.$setCookieHeader);
        }

        return $matches[1];
    }
}
