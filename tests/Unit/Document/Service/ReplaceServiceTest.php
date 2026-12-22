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

use ArrayObject;
use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Bundle\StaticResolverBundle\Lib\Cache\RuntimeCacheResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\ReplaceService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Document\Link;
use Pimcore\Model\Document\Page;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Pimcore\Resolver\ResolverInterface;
use RuntimeException;
use Throwable;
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

    public function testDeniedPropertiesAndSettingsKeepTargetValuesOnSourceCopy(): void
    {
        $record = $this->replaceWithRecordingSource(['properties', 'settings']);

        $this->assertSame([['tgt-prop']], $record['properties']);
        $this->assertSame(['tgt.twig'], $record['template']);
        $this->assertSame(['TgtController::run'], $record['controller']);
        $this->assertSame(['tgt title'], $record['title']);
        $this->assertSame(['tgt description'], $record['description']);
        $this->assertCount(1, $record['receivers']);
        $this->assertNotSame($record['sourceId'], $record['receivers'][0]);
    }

    public function testDeniedPropertiesOnlyKeepsTargetPropertiesButCopiesSettings(): void
    {
        $record = $this->replaceWithRecordingSource(['properties']);

        $this->assertSame([['tgt-prop']], $record['properties']);
        $this->assertSame([], $record['template']);
        $this->assertSame([], $record['title']);
    }

    public function testDeniedSettingsOnlyKeepsTargetSettingsButCopiesProperties(): void
    {
        $record = $this->replaceWithRecordingSource(['settings']);

        $this->assertSame([], $record['properties']);
        $this->assertSame(['tgt.twig'], $record['template']);
        $this->assertSame(['tgt title'], $record['title']);
    }

    public function testGrantedPropertiesAndSettingsCopyEverythingFromSource(): void
    {
        $record = $this->replaceWithRecordingSource([]);

        $this->assertSame([], $record['properties']);
        $this->assertSame([], $record['template']);
        $this->assertSame([], $record['controller']);
        $this->assertSame([], $record['title']);
        $this->assertSame([], $record['description']);
    }

    /**
     * @param string[] $denied
     */
    private function replaceWithRecordingSource(array $denied): ArrayObject
    {
        $record = new ArrayObject([
            'properties' => [], 'template' => [], 'controller' => [], 'title' => [], 'description' => [],
            'receivers' => [], 'sourceId' => 0,
        ]);

        $source = new class($record) extends Page {
            public function __construct(private readonly ArrayObject $record)
            {
            }

            public function getLatestVersion(...$arguments): mixed
            {
                return null;
            }

            public function setProperties(?array $properties): static
            {
                return $this->log('properties', $properties);
            }

            public function setTemplate(?string $template): static
            {
                return $this->log('template', $template);
            }

            public function setController(?string $controller): static
            {
                return $this->log('controller', $controller);
            }

            public function setTitle(string $title): static
            {
                return $this->log('title', $title);
            }

            public function setDescription(string $description): static
            {
                return $this->log('description', $description);
            }

            private function log(string $key, mixed $value): static
            {
                $list = $this->record[$key];
                $list[] = $value;
                $this->record[$key] = $list;
                $receivers = $this->record['receivers'];
                $receivers[] = spl_object_id($this);
                $this->record['receivers'] = array_values(array_unique($receivers));

                return $this;
            }
        };
        $record['sourceId'] = spl_object_id($source);

        $target = $this->createMock(Page::class);
        $target->method('isPublished')->willReturn(false);
        $target->method('getProperties')->willReturn(['tgt-prop']);
        $target->method('getTemplate')->willReturn('tgt.twig');
        $target->method('getController')->willReturn('TgtController::run');
        $target->method('getTitle')->willReturn('tgt title');
        $target->method('getDescription')->willReturn('tgt description');

        $documentService = $this->createMock(DocumentServiceInterface::class);
        $documentService->method('getDocumentElement')
            ->willReturnCallback(static fn ($user, int $id) => $id === 1 ? $source : $target);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));
        $securityService->method('hasElementPermission')->willReturnCallback(
            static function ($element, $user, string $permission) use ($denied): void {
                if (in_array($permission, $denied, true)) {
                    throw new ForbiddenException();
                }
            }
        );

        $service = new ReplaceService(
            $documentService,
            $this->createMock(ResolverInterface::class),
            $securityService,
            $this->createMock(RuntimeCacheResolverInterface::class),
        );

        try {
            $service->replaceContents(1, 2);
        } catch (Throwable) {
            // the core copy needs a booted kernel; only what happened before it matters here
        }

        return $record;
    }

    public function testDeniedSettingsKeepTargetLinkValuesOnSourceCopy(): void
    {
        $record = $this->replaceLinkWithRecordingSource(['settings']);

        $this->assertSame(['internal'], $record['internalType']);
        $this->assertSame([42], $record['internal']);
        $this->assertSame(['1'], $record['direct']);
        $this->assertSame(['direct'], $record['linktype']);
        $this->assertCount(1, $record['receivers']);
    }

    public function testGrantedSettingsDoNotTouchLinkValuesOnSourceCopy(): void
    {
        $record = $this->replaceLinkWithRecordingSource([]);

        $this->assertSame([], $record['internalType']);
        $this->assertSame([], $record['internal']);
        $this->assertSame([], $record['direct']);
        $this->assertSame([], $record['linktype']);
    }

    /**
     * @param string[] $denied
     */
    private function replaceLinkWithRecordingSource(array $denied): ArrayObject
    {
        $record = new ArrayObject([
            'internalType' => [], 'internal' => [], 'direct' => [], 'linktype' => [], 'receivers' => [],
        ]);

        $source = new class($record) extends Link {
            public function __construct(private readonly ArrayObject $record)
            {
            }

            public function setInternalType(?string $type): static
            {
                return $this->log('internalType', $type);
            }

            public function setInternal(?int $internal): static
            {
                return $this->log('internal', $internal);
            }

            public function setDirect(string $direct): static
            {
                return $this->log('direct', $direct);
            }

            public function setLinktype(string $linktype): static
            {
                return $this->log('linktype', $linktype);
            }

            private function log(string $key, mixed $value): static
            {
                $list = $this->record[$key];
                $list[] = $value;
                $this->record[$key] = $list;
                $receivers = $this->record['receivers'];
                $receivers[] = spl_object_id($this);
                $this->record['receivers'] = array_values(array_unique($receivers));

                return $this;
            }
        };

        $target = $this->createMock(Link::class);
        $target->method('isPublished')->willReturn(false);
        $target->method('getProperties')->willReturn([]);
        $target->method('getInternalType')->willReturn('internal');
        $target->method('getInternal')->willReturn(42);
        $target->method('getDirect')->willReturn('1');
        $target->method('getLinktype')->willReturn('direct');

        $documentService = $this->createMock(DocumentServiceInterface::class);
        $documentService->method('getDocumentElement')
            ->willReturnCallback(static fn ($user, int $id) => $id === 1 ? $source : $target);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));
        $securityService->method('hasElementPermission')->willReturnCallback(
            static function ($element, $user, string $permission) use ($denied): void {
                if (in_array($permission, $denied, true)) {
                    throw new ForbiddenException();
                }
            }
        );

        $service = new ReplaceService(
            $documentService,
            $this->createMock(ResolverInterface::class),
            $securityService,
            $this->createMock(RuntimeCacheResolverInterface::class),
        );

        try {
            $service->replaceContents(1, 2);
        } catch (Throwable) {
            // the core copy needs a booted kernel; only what happened before it matters here
        }

        return $record;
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
