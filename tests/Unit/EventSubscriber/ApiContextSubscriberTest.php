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

    private PimcoreResolverInterface&MockObject $pimcoreResolver;

    private DataObjectResolverInterface&MockObject $dataObjectResolver;

    private DocumentResolverInterface&MockObject $documentResolver;

    private LocalizedFieldResolverInterface&MockObject $localizedFieldResolver;

    protected function _before(): void
    {
        $this->pimcoreResolver = $this->createMock(PimcoreResolverInterface::class);
        $this->dataObjectResolver = $this->createMock(DataObjectResolverInterface::class);
        $this->documentResolver = $this->createMock(DocumentResolverInterface::class);
        $this->localizedFieldResolver = $this->createMock(LocalizedFieldResolverInterface::class);
    }

    public function testStudioPathSetsTheDataContext(): void
    {
        $this->expectContextToBeSet();

        $this->createSubscriber()->onKernelRequest($this->createEvent('/pimcore-studio/api/data-objects/1'));
    }

    /**
     * The router matches the decoded path, so an encoded prefix still reaches the Studio API.
     */
    public function testPercentEncodedPrefixSetsTheDataContext(): void
    {
        $this->expectContextToBeSet();

        $this->createSubscriber()->onKernelRequest($this->createEvent('/pimcore-studio/%61pi/data-objects/1'));
    }

    public function testFullyEncodedPrefixSetsTheDataContext(): void
    {
        $this->expectContextToBeSet();

        $this->createSubscriber()->onKernelRequest($this->createEvent('/%70imcore-studio/api/data-objects/1'));
    }

    public function testMcpPathSetsTheDataContext(): void
    {
        $this->expectContextToBeSet();

        $this->createSubscriber()->onKernelRequest($this->createEvent('/pimcore-mcp/studio/objects-read'));
    }

    public function testPercentEncodedMcpPathSetsTheDataContext(): void
    {
        $this->expectContextToBeSet();

        $this->createSubscriber()->onKernelRequest($this->createEvent('/%70imcore-mcp/studio/x'));
    }

    public function testSimilarMcpPathLeavesTheContextAlone(): void
    {
        $this->expectContextNotToBeSet();

        $this->createSubscriber()->onKernelRequest($this->createEvent('/pimcore-mcp-something-else/x'));
    }

    public function testDoubleEncodedPrefixIsNotClaimed(): void
    {
        $this->expectContextNotToBeSet();

        $this->createSubscriber()->onKernelRequest($this->createEvent('/pimcore-studio/%2561pi/data-objects/1'));
    }

    public function testOtherPathLeavesTheContextAlone(): void
    {
        $this->expectContextNotToBeSet();

        $this->createSubscriber()->onKernelRequest($this->createEvent('/some/%61pi/page'));
    }

    public function testSubRequestLeavesTheContextAlone(): void
    {
        $this->expectContextNotToBeSet();

        $this->createSubscriber()->onKernelRequest(
            $this->createEvent('/pimcore-studio/api/data-objects/1', HttpKernelInterface::SUB_REQUEST)
        );
    }

    private function expectContextToBeSet(): void
    {
        $this->pimcoreResolver->expects($this->once())->method('setAdminMode');
        $this->dataObjectResolver->expects($this->once())->method('setHideUnpublished')->with(false);
        $this->documentResolver->expects($this->once())->method('setHideUnpublished')->with(false);
        $this->localizedFieldResolver->expects($this->once())->method('setGetFallbackValues')->with(false);
    }

    private function expectContextNotToBeSet(): void
    {
        $this->pimcoreResolver->expects($this->never())->method('setAdminMode');
        $this->dataObjectResolver->expects($this->never())->method('setHideUnpublished');
        $this->documentResolver->expects($this->never())->method('setHideUnpublished');
        $this->localizedFieldResolver->expects($this->never())->method('setGetFallbackValues');
    }

    private function createSubscriber(): ApiContextSubscriber
    {
        return new ApiContextSubscriber(
            self::URL_PREFIX,
            $this->dataObjectResolver,
            $this->documentResolver,
            $this->localizedFieldResolver,
            $this->pimcoreResolver,
        );
    }

    private function createEvent(string $path, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        return new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create($path),
            $type
        );
    }
}
