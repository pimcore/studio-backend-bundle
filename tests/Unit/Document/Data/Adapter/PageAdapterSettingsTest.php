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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Data\Adapter;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Adapter\PageAdapter;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Cache;
use Pimcore\Cache\Core\CoreCacheHandler;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Document\StaticPageGenerator;
use Pimcore\Model\Document\Folder;
use Pimcore\Model\Document\Page;
use Pimcore\Model\UserInterface;
use ReflectionProperty;

final class PageAdapterSettingsTest extends Unit
{
    private function createAdapter(?string $deniedPermission = null): PageAdapter
    {
        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('hasElementPermission')->willReturnCallback(
            static function ($element, $user, string $permission) use ($deniedPermission): void {
                if ($permission === $deniedPermission) {
                    throw new ForbiddenException('denied');
                }
            }
        );

        return new PageAdapter($security, $this->createMock(StaticPageGenerator::class));
    }

    public function testAllowListedSettingsAreApplied(): void
    {
        $page = new Page();
        $this->createAdapter()->setData($page, [
            'settingsData' => ['title' => 'New title', 'description' => 'Desc', 'prettyUrl' => '/a&b'],
        ], $this->createMock(UserInterface::class));

        $this->assertSame('New title', $page->getTitle());
        $this->assertSame('Desc', $page->getDescription());
        $this->assertSame('/a&amp;b', $page->getPrettyUrl());
    }

    public function testIdentityAndStateKeysAreNotApplied(): void
    {
        $page = new Page();
        $page->setId(5);
        $page->setParentId(1);
        $page->setKey('original');
        $page->setUserOwner(7);
        $page->setPublished(true);

        $this->createAdapter()->setData($page, [
            'settingsData' => [
                'title' => 'ok',
                'id' => 999,
                'parentId' => 42,
                'key' => 'hijacked',
                'userOwner' => 1,
            ],
        ], $this->createMock(UserInterface::class));

        $this->assertSame('ok', $page->getTitle());
        $this->assertSame(5, $page->getId());
        $this->assertSame(1, $page->getParentId());
        $this->assertSame('original', $page->getKey());
        $this->assertSame(7, $page->getUserOwner());
    }

    public function testUnpublishWithoutPermissionKeepsPagePublished(): void
    {
        $page = new Page();
        $page->setPublished(true);

        try {
            $this->createAdapter('unpublish')->setData($page, [
                'settingsData' => ['published' => false],
            ], $this->createMock(UserInterface::class));
        } catch (ForbiddenException) {
            // rejecting is acceptable
        }

        $this->assertTrue($page->isPublished());
    }

    public function testPublishWithoutPermissionKeepsPageUnpublished(): void
    {
        $page = new Page();
        $page->setPublished(false);

        try {
            $this->createAdapter('publish')->setData($page, [
                'settingsData' => ['published' => true],
            ], $this->createMock(UserInterface::class));
        } catch (ForbiddenException) {
            // rejecting is acceptable
        }

        $this->assertFalse($page->isPublished());
    }

    public function testMainDocumentChangeRequiresSavePermission(): void
    {
        $main = new Page();
        $main->setId(321);
        RuntimeCache::set('document_321', $main);

        $page = new Page();
        $page->setId(322);

        try {
            $this->createAdapter('save')->setData($page, [
                'settingsData' => ['contentMainDocumentId' => 321],
            ], $this->createMock(UserInterface::class));
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertNull($page->getContentMainDocumentId());
        }
    }

    public function testClearingMainDocumentRequiresSavePermission(): void
    {
        $main = new Page();
        $main->setId(351);
        RuntimeCache::set('document_351', $main);

        $page = new Page();
        $page->setId(352);
        $page->setContentMainDocumentId(351, true);

        try {
            $this->createAdapter('save')->setData($page, [
                'settingsData' => ['contentMainDocumentId' => null],
            ], $this->createMock(UserInterface::class));
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertSame(351, $page->getContentMainDocumentId());
        }
    }

    public function testClearingMainDocumentWithSavePermissionWorks(): void
    {
        $main = new Page();
        $main->setId(361);
        RuntimeCache::set('document_361', $main);

        $page = new Page();
        $page->setId(362);
        $page->setContentMainDocumentId(361, true);

        $this->createAdapter()->setData($page, [
            'settingsData' => ['contentMainDocumentId' => null],
        ], $this->createMock(UserInterface::class));

        $this->assertNull($page->getContentMainDocumentId());
    }

    public function testMainDocumentCreatingChainCycleIsRejected(): void
    {
        $page = new Page();
        $page->setId(342);
        RuntimeCache::set('document_342', $page);

        $main = new Page();
        $main->setId(341);
        $main->setContentMainDocumentId(342);
        RuntimeCache::set('document_341', $main);

        try {
            $this->createAdapter()->setData($page, [
                'settingsData' => ['contentMainDocumentId' => 341],
            ], $this->createMock(UserInterface::class));
            $this->fail('Expected the chain cycle to be rejected');
        } catch (ForbiddenException) {
            $this->fail('Unexpected permission failure');
        } catch (Exception) {
            $this->assertNull($page->getContentMainDocumentId());
        }
    }

    private function useCacheReturningFolder(int $id): void
    {
        $folder = new Folder();
        $folder->setId($id);
        $handler = $this->createMock(CoreCacheHandler::class);
        $handler->method('load')->willReturn($folder);
        $property = new ReflectionProperty(Cache::class, 'handler');
        $property->setValue(null, $handler);
    }

    protected function _after(): void
    {
        (new ReflectionProperty(Cache::class, 'handler'))->setValue(null, null);
    }

    public function testInvalidMainDocumentWithoutSavePermissionIsForbidden(): void
    {
        $this->useCacheReturningFolder(371);

        $page = new Page();
        $page->setId(372);

        $this->expectException(ForbiddenException::class);
        $this->createAdapter('save')->setData($page, [
            'settingsData' => ['contentMainDocumentId' => 371],
        ], $this->createMock(UserInterface::class));
    }

    public function testInvalidMainDocumentWithSavePermissionIsNotFound(): void
    {
        $this->useCacheReturningFolder(381);

        $page = new Page();
        $page->setId(382);

        $this->expectException(NotFoundException::class);
        $this->createAdapter()->setData($page, [
            'settingsData' => ['contentMainDocumentId' => 381],
        ], $this->createMock(UserInterface::class));
    }

    public function testMainDocumentWithoutViewPermissionIsRejected(): void
    {
        $main = new Page();
        $main->setId(391);
        RuntimeCache::set('document_391', $main);

        $page = new Page();
        $page->setId(392);

        try {
            $this->createAdapter('view')->setData($page, [
                'settingsData' => ['contentMainDocumentId' => 391],
            ], $this->createMock(UserInterface::class));
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertNull($page->getContentMainDocumentId());
        }
    }

    public function testMainDocumentChangeIsAppliedWithPermissions(): void
    {
        $main = new Page();
        $main->setId(331);
        RuntimeCache::set('document_331', $main);

        $page = new Page();
        $page->setId(332);

        $this->createAdapter()->setData($page, [
            'settingsData' => ['contentMainDocumentId' => 331],
        ], $this->createMock(UserInterface::class));

        $this->assertSame(331, $page->getContentMainDocumentId());
    }
}
