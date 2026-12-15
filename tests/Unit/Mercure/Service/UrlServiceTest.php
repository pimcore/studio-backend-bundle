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
use LogicException;
use Pimcore\Bundle\StudioBackendBundle\Mercure\Service\UrlService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class UrlServiceTest extends Unit
{
    public function testGetServerSideUrlWithCustomUrl(): void
    {
        $service = new UrlService('https://custom/mercure', null, new RequestStack());

        $this->assertSame('https://custom/mercure', $service->getServerSideUrl());
    }

    public function testGetResourceIdentifierDefaultsToServerSideUrl(): void
    {
        $service = new UrlService('http://mercure/.well-known/mercure', null, new RequestStack());

        $this->assertSame('http://mercure/.well-known/mercure', $service->getResourceIdentifier());
    }

    public function testGetResourceIdentifierUsesConfiguredValue(): void
    {
        $service = new UrlService(
            'http://mercure/.well-known/mercure',
            null,
            new RequestStack(),
            'https://example.com/.well-known/mercure'
        );

        $this->assertSame('https://example.com/.well-known/mercure', $service->getResourceIdentifier());
    }

    /**
     * The hub derives its identity from the host each request reaches it through: the internal one when the proxy
     * rewrites the Host header, the public one when it forwards it, often over plain HTTP.
     */
    public function testGetSubscriberAudienceCoversInternalAndPublicHosts(): void
    {
        $service = new UrlService(
            'http://mercure/.well-known/mercure',
            'https://pimcore.example.com:8443/hub',
            $this->createRequestStackWithRequest('https://pimcore.example.com:8443')
        );

        $this->assertSame([
            'http://mercure/.well-known/mercure',
            'https://pimcore.example.com:8443/.well-known/mercure',
            'http://pimcore.example.com:8443/.well-known/mercure',
        ], $service->getSubscriberAudience());
    }

    /**
     * The auth endpoint did not need hub_url_server before, so its absence must not break it.
     */
    public function testGetSubscriberAudienceWithoutServerSideUrl(): void
    {
        $service = new UrlService(
            null,
            'https://pimcore.example.com/hub',
            $this->createRequestStackWithRequest('https://pimcore.example.com')
        );

        $this->assertSame([
            'https://pimcore.example.com/.well-known/mercure',
            'http://pimcore.example.com/.well-known/mercure',
        ], $service->getSubscriberAudience());
    }

    public function testGetSubscriberAudienceUsesConfiguredResourceIdentifier(): void
    {
        $service = new UrlService(
            'http://mercure/.well-known/mercure',
            'https://pimcore.example.com/hub',
            new RequestStack(),
            'https://hub.example.com/.well-known/mercure'
        );

        $this->assertSame(['https://hub.example.com/.well-known/mercure'], $service->getSubscriberAudience());
    }

    public function testGetServerSideUrlThrowsWhenNotConfigured(): void
    {
        $service = new UrlService(null, null, new RequestStack());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Mercure server URL is not configured.');
        $service->getServerSideUrl();
    }

    public function testGetClientSideUrlWithCustomUrlReplacesPlaceholder(): void
    {
        $service = new UrlService(
            null,
            '<PIMCORE_SCHEMA_HOST>/custom-hub',
            $this->createRequestStackWithRequest('https://example.com'),
        );

        $this->assertSame('https://example.com/custom-hub', $service->getClientSideUrl());
    }

    public function testGetClientSideUrlWithDefault(): void
    {
        $service = new UrlService(
            null,
            null,
            $this->createRequestStackWithRequest('https://example.com')
        );

        $this->assertSame('https://example.com/.well-known/mercure', $service->getClientSideUrl());
    }

    public function testThrowsLogicExceptionWithoutRequest(): void
    {
        $service = new UrlService(null, null, new RequestStack());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Mercure fallback URL resolution requires an active HTTP request.');
        $service->getClientSideUrl();
    }

    public function testDefaultClientUrlIncludesNonStandardPort(): void
    {
        $service = new UrlService(
            null,
            null,
            $this->createRequestStackWithRequest('http://localhost:8080')
        );

        $this->assertSame('http://localhost:8080/.well-known/mercure', $service->getClientSideUrl());
    }

    private function createRequestStackWithRequest(string $uri): RequestStack
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create(uri: $uri));

        return $requestStack;
    }
}
