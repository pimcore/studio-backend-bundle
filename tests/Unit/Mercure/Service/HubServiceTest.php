<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Mercure\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Model\TopicCollection;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\AccessTokenFactory;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\AudienceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\ClientTokenService;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\HubService;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\Loader\TopicLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\UrlServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Mercure\Jwt\TokenProviderInterface;
use function array_slice;

final class HubServiceTest extends Unit
{
    private const int CUSTOM_LIFETIME = 900;

    private const string JWT_KEY = 'a-test-secret-that-is-long-enough-for-hmac-sha256';

    public function testGetCookieLifetimeReturnsConfiguredValue(): void
    {
        $this->assertSame(
            self::CUSTOM_LIFETIME,
            $this->createHubService(self::CUSTOM_LIFETIME)->getCookieLifetime()
        );
    }

    public function testGetCookieLifetimeDefaultsToOneHour(): void
    {
        $service = new HubService(
            $this->makeEmpty(TokenProviderInterface::class, ['getJwt' => 'jwt']),
            $this->makeEmpty(UrlServiceInterface::class, ['getClientSideUrl' => 'https://example.com/hub']),
        );

        $this->assertSame(3600, $service->getCookieLifetime());
    }

    /**
     * The lifetime a client renews on and the lifetime the cookie actually expires on must be the
     * same number. If they drift apart, a client that renews "in time" still reconnects with an
     * expired cookie, which the hub accepts as anonymous, silently dropping every private update.
     */
    public function testCookieExpiryMatchesTheAdvertisedLifetime(): void
    {
        $service = $this->createHubService(self::CUSTOM_LIFETIME);

        $before = time();
        $expiresAt = $service->createCookie()->getExpiresTime();
        $after = time();

        $this->assertGreaterThanOrEqual($before + $service->getCookieLifetime(), $expiresAt);
        $this->assertLessThanOrEqual($after + $service->getCookieLifetime(), $expiresAt);
    }

    /**
     * The cookie carries a JWT with its own `exp`, and the hub rejects the subscription as soon as
     * that claim has passed - regardless of how long the browser keeps sending the cookie. So the
     * advertised lifetime has to match the TOKEN, not just the outer cookie: `LcobucciFactory`
     * otherwise derives `exp` from `session.cookie_lifetime` (or 3600), and a `cookie_lifetime`
     * configured above that would leave the client renewing long after the hub stopped accepting
     * its token.
     */
    public function testAdvertisedLifetimeMatchesTheTokenExpiry(): void
    {
        $lifetime = 7200;
        $service = new HubService(
            new ClientTokenService(
                $this->makeEmpty(TopicLoaderInterface::class, [
                    'loadTopics' => new TopicCollection([], [], [], ['studio-backend-default']),
                ]),
                new AccessTokenFactory(self::JWT_KEY, 'https://example.com'),
                $this->makeEmpty(AudienceServiceInterface::class, [
                    'getSubscriberAudience' => ['http://mercure/.well-known/mercure'],
                ]),
                $this->makeEmpty(SecurityServiceInterface::class, ['isLoggedIn' => false]),
                $lifetime
            ),
            $this->makeEmpty(UrlServiceInterface::class, ['getClientSideUrl' => 'https://example.com/hub']),
            $lifetime
        );

        $cookie = $service->createCookie();
        $claims = $this->decodeClaims((string) $cookie->getValue());

        $this->assertSame($lifetime, $service->getCookieLifetime());
        $this->assertEqualsWithDelta($lifetime, $claims['exp'] - time(), 5);
        $this->assertEqualsWithDelta($claims['exp'], $cookie->getExpiresTime(), 5);
    }

    public function testCookieNameIsSecurePrefixedOverHttps(): void
    {
        $cookie = $this->createHubService(self::CUSTOM_LIFETIME)->createCookie();

        $this->assertSame('__Secure-mercure_access_token', $cookie->getName());
        $this->assertTrue($cookie->isSecure());
    }

    /**
     * Browsers drop __Secure- cookies that are not sent over HTTPS.
     */
    public function testCookieNameHasNoPrefixOverHttp(): void
    {
        $service = new HubService(
            $this->makeEmpty(TokenProviderInterface::class, ['getJwt' => 'jwt']),
            $this->makeEmpty(UrlServiceInterface::class, ['getClientSideUrl' => 'http://localhost/hub']),
        );

        $cookie = $service->createCookie();

        $this->assertSame('mercure_access_token', $cookie->getName());
        $this->assertFalse($cookie->isSecure());
    }

    public function testCookieCarriesTheTokenWithTheScopeOfTheClientUrl(): void
    {
        $service = new HubService(
            $this->makeEmpty(TokenProviderInterface::class, ['getJwt' => 'jwt']),
            $this->makeEmpty(UrlServiceInterface::class, [
                'getClientSideUrl' => 'https://example.com/.well-known/mercure',
            ]),
            jwtCookieHost: '.example.com'
        );

        $cookie = $service->createCookie();

        $this->assertSame('jwt', $cookie->getValue());
        $this->assertSame('/.well-known/mercure', $cookie->getPath());
        $this->assertSame('.example.com', $cookie->getDomain());
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
    }

    public function testCookieIsMintedFromOneToken(): void
    {
        $tokenProvider = $this->createMock(TokenProviderInterface::class);
        $tokenProvider->expects($this->once())->method('getJwt')->willReturn('jwt');
        $service = new HubService(
            $tokenProvider,
            $this->makeEmpty(UrlServiceInterface::class, ['getClientSideUrl' => 'http://localhost/hub']),
        );

        $this->assertSame('jwt', $service->createCookie()->getValue());
    }

    /**
     * 1.x hubs accept exactly one kind of token: an RFC 9068 access token. The 0.x "mercure" claim is gone.
     */
    public function testCookieCarriesAnAccessTokenWithoutTheLegacyClaim(): void
    {
        $service = new HubService(
            new ClientTokenService(
                $this->makeEmpty(TopicLoaderInterface::class, [
                    'loadTopics' => new TopicCollection([], [], [], ['studio-backend-default/user/2']),
                ]),
                new AccessTokenFactory(self::JWT_KEY, 'https://example.com'),
                $this->makeEmpty(AudienceServiceInterface::class, [
                    'getSubscriberAudience' => ['http://localhost/.well-known/mercure'],
                ]),
                $this->makeEmpty(SecurityServiceInterface::class, ['isLoggedIn' => false])
            ),
            $this->makeEmpty(UrlServiceInterface::class, ['getClientSideUrl' => 'http://localhost/hub']),
        );

        [$header, $claims] = $this->decode((string) $service->createCookie()->getValue());

        $this->assertSame('at+jwt', $header['typ']);
        $this->assertArrayNotHasKey('mercure', $claims);
        $this->assertSame('https://example.com', $claims['iss']);
        $this->assertSame('http://localhost/.well-known/mercure', $claims['aud']);
        $this->assertSame(
            [['type' => 'https://mercure.rocks/authorization-detail', 'actions' => ['subscribe'], 'topics' => [
                ['match' => 'studio-backend-default/user/2'],
            ]]],
            $claims['authorization_details']
        );
    }

    public function testConfiguredCookieNameIsUsed(): void
    {
        $service = new HubService(
            $this->makeEmpty(TokenProviderInterface::class, ['getJwt' => 'jwt']),
            $this->makeEmpty(UrlServiceInterface::class, ['getClientSideUrl' => 'https://example.com/hub']),
            cookieName: 'custom_mercure_cookie'
        );

        $this->assertSame('custom_mercure_cookie', $service->createCookie()->getName());
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeClaims(string $jwt): array
    {
        return $this->decode($jwt)[1];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function decode(string $jwt): array
    {
        return array_map(
            static fn (string $part): array => json_decode(
                base64_decode(strtr($part, '-_', '+/')),
                true,
                512,
                JSON_THROW_ON_ERROR
            ),
            array_slice(explode('.', $jwt), 0, 2)
        );
    }

    private function createHubService(int $cookieLifetime): HubService
    {
        return new HubService(
            $this->makeEmpty(TokenProviderInterface::class, ['getJwt' => 'jwt']),
            $this->makeEmpty(UrlServiceInterface::class, ['getClientSideUrl' => 'https://example.com/hub']),
            $cookieLifetime
        );
    }
}
