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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\EventSubscriber;

use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Bundle\StaticResolverBundle\Lib\PimcoreResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\LocalizedFieldResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\EventSubscriber\ApiContextSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
final class ApiContextSubscriberTest extends Unit
{
    private const string URL_PREFIX = '/pimcore-studio/api';

    /**
     * @return array<string, array{string}>
     */
    public static function matchingPaths(): array
    {
        return [
            'mcp' => ['/pimcore-mcp/studio/objects-read'],
            'mcp encoded' => ['/%70imcore-mcp/studio/x'],
            'studio' => ['/pimcore-studio/api/data-objects/1'],
            'studio encoded' => ['/%70imcore-studio/api/data-objects/1'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherPaths(): array
    {
        return [
            'similar mcp' => ['/pimcore-mcp-something-else/x'],
            'frontend' => ['/en/page'],
        ];
    }

    /**
     * @dataProvider matchingPaths
     */
    public function testContextIsAppliedOnMainRequest(string $path): void
    {
        [$subscriber, $pimcore, $object, $document, $localized] = $this->build();
        $pimcore->expects($this->once())->method('setAdminMode');
        $object->expects($this->once())->method('setHideUnpublished')->with(false);
        $document->expects($this->once())->method('setHideUnpublished')->with(false);
        $localized->expects($this->once())->method('setGetFallbackValues')->with(false);

        $subscriber->onKernelRequest($this->event($path, HttpKernelInterface::MAIN_REQUEST));
    }

    /**
     * @dataProvider otherPaths
     */
    public function testContextIsNotAppliedOnOtherPaths(string $path): void
    {
        [$subscriber, $pimcore, $object, $document, $localized] = $this->build();
        $pimcore->expects($this->never())->method('setAdminMode');
        $object->expects($this->never())->method('setHideUnpublished');
        $document->expects($this->never())->method('setHideUnpublished');
        $localized->expects($this->never())->method('setGetFallbackValues');

        $subscriber->onKernelRequest($this->event($path, HttpKernelInterface::MAIN_REQUEST));
    }

    public function testContextIsNotAppliedOnSubRequest(): void
    {
        [$subscriber, $pimcore, $object, $document, $localized] = $this->build();
        $pimcore->expects($this->never())->method('setAdminMode');
        $object->expects($this->never())->method('setHideUnpublished');
        $document->expects($this->never())->method('setHideUnpublished');
        $localized->expects($this->never())->method('setGetFallbackValues');

        $subscriber->onKernelRequest($this->event('/pimcore-mcp/studio/x', HttpKernelInterface::SUB_REQUEST));
    }

    /**
     * @return array{ApiContextSubscriber, MockObject, MockObject, MockObject, MockObject}
     */
    private function build(): array
    {
        $object = $this->createMock(DataObjectResolverInterface::class);
        $document = $this->createMock(DocumentResolverInterface::class);
        $localized = $this->createMock(LocalizedFieldResolverInterface::class);
        $pimcore = $this->createMock(PimcoreResolverInterface::class);

        return [
            new ApiContextSubscriber(self::URL_PREFIX, $object, $document, $localized, $pimcore),
            $pimcore,
            $object,
            $document,
            $localized,
        ];
    }

    private function event(string $path, int $type): RequestEvent
    {
        $kernel = $this->createMock(HttpKernelInterface::class);

        return new RequestEvent($kernel, Request::create($path), $type);
    }
}
