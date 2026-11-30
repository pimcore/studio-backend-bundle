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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Service;

use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Bundle\StaticResolverBundle\Lib\Cache\RuntimeCacheResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\ReplaceService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Document\Page;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Pimcore\Resolver\ResolverInterface;
use RuntimeException;
use function in_array;

/**
 * @internal
 */
final class ReplaceServiceTest extends Unit
{
    private MockObject&SecurityServiceInterface $securityService;

    private MockObject&Page $source;

    private MockObject&Page $target;

    private ReplaceService $service;

    /** @var string[] */
    private array $requested = [];

    /** @var string[] */
    private array $denied = [];

    protected function setUp(): void
    {
        $this->source = $this->createMock(Page::class);
        $this->target = $this->createMock(Page::class);
        // the copy step starts with getLatestVersion() on the source (delegated through __call):
        // stop there, so the core copy logic never runs in a unit test
        $this->source->method('__call')->willThrowException(new RuntimeException('copy reached'));

        $source = $this->source;
        $target = $this->target;
        $documentService = $this->createMock(DocumentServiceInterface::class);
        $documentService->method('getDocumentElement')
            ->willReturnCallback(static fn ($user, int $id) => $id === 1 ? $source : $target);

        $this->securityService = $this->createMock(SecurityServiceInterface::class);
        $this->securityService->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(function ($element, $user, string $permission): void {
                if ($element !== $this->target) {
                    return;
                }
                $this->requested[] = $permission;
                if (in_array($permission, $this->denied, true)) {
                    throw new ForbiddenException();
                }
            });

        $this->service = new ReplaceService(
            $documentService,
            $this->createMock(ResolverInterface::class),
            $this->securityService,
            $this->createMock(RuntimeCacheResolverInterface::class),
        );
    }

    public function testMissingSavePermissionOnTargetIsForbidden(): void
    {
        $this->target->method('isPublished')->willReturn(false);
        $this->target->expects($this->never())->method('save');
        $this->denied = ['save'];

        $this->expectException(ForbiddenException::class);

        $this->service->replaceContents(1, 2);
    }

    public function testPublishedTargetWithoutPublishPermissionIsForbidden(): void
    {
        $this->target->method('isPublished')->willReturn(true);
        $this->target->expects($this->never())->method('save');
        $this->denied = ['publish'];

        $this->expectException(ForbiddenException::class);

        $this->service->replaceContents(1, 2);
    }

    public function testPublishedTargetRequestsCreateSaveAndPublish(): void
    {
        $this->target->method('isPublished')->willReturn(true);

        try {
            $this->service->replaceContents(1, 2);
        } catch (ElementSavingFailedException) {
            // the copy step was reached (stopped by the seam in setUp)
        }

        $this->assertContains('create', $this->requested);
        $this->assertContains('save', $this->requested);
        $this->assertContains('publish', $this->requested);
    }

    public function testUnpublishedTargetDoesNotRequirePublish(): void
    {
        $this->target->method('isPublished')->willReturn(false);
        $this->denied = ['publish'];

        try {
            $this->service->replaceContents(1, 2);
        } catch (ElementSavingFailedException) {
            // the copy step was reached (stopped by the seam in setUp)
        }

        $this->assertContains('create', $this->requested);
        $this->assertContains('save', $this->requested);
        $this->assertNotContains('publish', $this->requested);
    }

    public function testFullyPermittedReplaceReachesCopyStep(): void
    {
        $this->target->method('isPublished')->willReturn(true);

        $this->expectException(ElementSavingFailedException::class);

        $this->service->replaceContents(1, 2);
    }

    public function testConvertTypeDeniedWithoutSavePermission(): void
    {
        $service = $this->buildService(ElementPermissions::SAVE_PERMISSION, false);

        $this->expectException(ForbiddenException::class);
        $service->convertType(12, 'link');
    }

    public function testConvertTypeDeniedWithoutPublishPermissionOnPublishedDocument(): void
    {
        $service = $this->buildService(ElementPermissions::PUBLISH_PERMISSION, true);

        $this->expectException(ForbiddenException::class);
        $service->convertType(12, 'link');
    }

    private function buildService(string $deniedPermission, bool $published): ReplaceService
    {
        $user = new User();
        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($user);
        $securityService->method('hasElementPermission')->willReturnCallback(
            static function ($element, $user, string $permission) use ($deniedPermission): void {
                if ($permission === $deniedPermission) {
                    throw new ForbiddenException('denied');
                }
            }
        );

        $page = $this->createMock(Page::class);
        $page->method('isPublished')->willReturn($published);
        $page->method('getId')->willReturn(12);

        $documentService = $this->createMock(DocumentServiceInterface::class);
        $documentService->method('getDocumentElement')->willReturn($page);

        $cache = $this->createMock(RuntimeCacheResolverInterface::class);
        $cache->expects($this->never())->method('set');

        return new ReplaceService(
            $documentService,
            $this->createMock(ResolverInterface::class),
            $securityService,
            $cache,
        );
    }
}
