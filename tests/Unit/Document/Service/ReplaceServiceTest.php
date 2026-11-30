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
use Pimcore\Model\Document\Page;
use Pimcore\Model\User;
use Pimcore\Resolver\ResolverInterface;
use RuntimeException;
use Throwable;
use function in_array;

/**
 * @internal
 */
final class ReplaceServiceTest extends Unit
{
    public function testMissingSavePermissionIsForbidden(): void
    {
        $requested = [];
        $thrown = $this->attempt(true, ['save'], $requested);

        $this->assertInstanceOf(ForbiddenException::class, $thrown);
    }

    public function testPublishedTargetWithoutPublishPermissionIsForbidden(): void
    {
        $requested = [];
        $thrown = $this->attempt(true, ['publish'], $requested);

        $this->assertInstanceOf(ForbiddenException::class, $thrown);
        $this->assertContains('publish', $requested);
    }

    public function testUnpublishedTargetDoesNotRequirePublish(): void
    {
        $requested = [];
        $this->attempt(false, ['publish'], $requested);

        $this->assertContains('create', $requested);
        $this->assertContains('save', $requested);
        $this->assertNotContains('publish', $requested);
    }

    /**
     * @param array<string> $denied
     * @param array<string> $requested
     */
    private function attempt(bool $published, array $denied, array &$requested): ?Throwable
    {
        $user = $this->createMock(User::class);
        $source = $this->createMock(Page::class);
        $target = $this->createMock(Page::class);
        // seam: the copy step starts by reading the latest version; stop there instead of inside core
        $source->method('getLatestVersion')->willThrowException(new RuntimeException('copy reached'));
        $target->method('isPublished')->willReturn($published);

        $documentService = $this->createMock(DocumentServiceInterface::class);
        $documentService->method('getDocumentElement')->willReturnCallback(
            static fn (mixed $u, int $id) => $id === 1 ? $source : $target
        );

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);
        $security->method('hasElementPermission')->willReturnCallback(
            static function (mixed $element, mixed $u, string $permission) use ($denied, $target, &$requested): void {
                if ($element !== $target) {
                    return;
                }
                $requested[] = $permission;
                if (in_array($permission, $denied, true)) {
                    throw new ForbiddenException();
                }
            }
        );

        $service = new ReplaceService(
            $documentService,
            $this->createMock(ResolverInterface::class),
            $security,
            $this->createMock(RuntimeCacheResolverInterface::class),
        );

        try {
            $service->replaceContents(1, 2);
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }
}
