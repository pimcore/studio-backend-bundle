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
use Pimcore\Bundle\StaticResolverBundle\Lib\Cache\RuntimeCacheResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\ReplaceService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Document\Page;
use Pimcore\Model\User;
use Pimcore\Resolver\ResolverInterface;

/**
 * @internal
 */
final class ReplaceServiceTest extends Unit
{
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
