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
use Pimcore\Model\Document\Editable\Input;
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

    public function testPagePropertiesDeniedKeepsTargetProperties(): void
    {
        $target = $this->createMock(Page::class);
        $target->method('getProperties')->willReturn(['t']);
        $rec = $this->newRecord();
        $record = $this->runReplace($this->recordingPage($rec), $target, ['properties'], $rec);

        $this->assertSame([['t']], $record['setProperties']);
        $this->assertNotContains($record['sourceId'], $record['receivers']);
    }

    public function testPageSettingsDeniedKeepsTargetSettings(): void
    {
        $target = $this->createMock(Page::class);
        $target->method('getTemplate')->willReturn('tt');
        $target->method('getController')->willReturn('tc');
        $target->method('getTitle')->willReturn('ttitle');
        $target->method('getDescription')->willReturn('tdesc');
        $rec = $this->newRecord();
        $record = $this->runReplace($this->recordingPage($rec), $target, ['settings'], $rec);

        $this->assertSame(['tt'], $record['setTemplate']);
        $this->assertSame(['tc'], $record['setController']);
        $this->assertSame(['ttitle'], $record['setTitle']);
        $this->assertSame(['tdesc'], $record['setDescription']);
        $this->assertSame([], $record['setProperties']);
        $this->assertNotContains($record['sourceId'], $record['receivers']);
    }

    public function testLinkSettingsDeniedKeepsTargetLinkSettings(): void
    {
        $target = $this->createMock(Link::class);
        $target->method('getInternalType')->willReturn('document');
        $target->method('getInternal')->willReturn(5);
        $target->method('getDirect')->willReturn('/x');
        $target->method('getLinktype')->willReturn('direct');
        $rec = $this->newRecord();
        $record = $this->runReplace($this->recordingLink($rec), $target, ['settings'], $rec);

        $this->assertSame(['document'], $record['setInternalType']);
        $this->assertSame([5], $record['setInternal']);
        $this->assertSame(['/x'], $record['setDirect']);
        $this->assertSame(['direct'], $record['setLinktype']);
        $this->assertNotContains($record['sourceId'], $record['receivers']);
    }

    public function testPropertiesAndSettingsAllowedApplySource(): void
    {
        $target = $this->createMock(Page::class);
        $rec = $this->newRecord();
        $record = $this->runReplace($this->recordingPage($rec), $target, [], $rec);

        foreach (['setProperties', 'setTemplate', 'setController', 'setTitle', 'setDescription'] as $key) {
            $this->assertSame([], $record[$key], $key);
        }
    }

    public function testSourceCopyDoesNotShareEditablesWithLiveSource(): void
    {
        $target = $this->createMock(Page::class);
        $rec = $this->newRecord();
        $source = $this->recordingPage($rec);
        $editable = new Input();
        $editable->setName('headline');
        $source->setEditables(['headline' => $editable]);

        $record = $this->runReplace($source, $target, ['properties'], $rec);

        $this->assertNotSame([], $record['editableIds']);
        $this->assertNotContains(spl_object_id($editable), $record['editableIds']);
    }

    public function testLiveSourceFieldsAreLoadedBeforeCloning(): void
    {
        $target = $this->createMock(Page::class);
        $rec = $this->newRecord();
        $source = $this->recordingPage($rec);

        $record = $this->runReplace($source, $target, [], $rec);

        // cloneMe() clears the copy's id, so lazy properties/editables must be loaded on the live source first
        $this->assertContains($record['sourceId'], $record['propertiesLoadedOn']);
        $this->assertContains($record['sourceId'], $record['editablesLoadedOn']);
    }

    private function newRecord(): ArrayObject
    {
        return new ArrayObject([
            'sourceId' => 0, 'receivers' => [], 'setProperties' => [], 'setTemplate' => [],
            'setController' => [], 'setTitle' => [], 'setDescription' => [], 'setInternalType' => [],
            'setInternal' => [], 'setDirect' => [], 'setLinktype' => [], 'editableIds' => [],
            'propertiesLoadedOn' => [], 'editablesLoadedOn' => [],
        ]);
    }

    private function recordingPage(ArrayObject $record): Page
    {
        $page = new class($record) extends Page {
            public function __construct(private readonly ArrayObject $record)
            {
            }

            public function getLatestVersion(...$arguments): mixed
            {
                return null;
            }

            public function getProperties(): array
            {
                $this->record['propertiesLoadedOn'] = [...$this->record['propertiesLoadedOn'], spl_object_id($this)];

                return $this->properties ?? [];
            }

            public function getEditables(): array
            {
                $this->record['editablesLoadedOn'] = [...$this->record['editablesLoadedOn'], spl_object_id($this)];

                return $this->editables ?? [];
            }

            public function setProperties(?array $properties): static
            {
                $ids = [];
                foreach ($this->editables ?? [] as $editable) {
                    $ids[] = spl_object_id($editable);
                }
                $this->record['editableIds'] = $ids;

                return $this->rec('setProperties', $properties);
            }

            public function setTemplate(?string $template): static
            {
                return $this->rec('setTemplate', $template);
            }

            public function setController(?string $controller): static
            {
                return $this->rec('setController', $controller);
            }

            public function setTitle(string $title): static
            {
                return $this->rec('setTitle', $title);
            }

            public function setDescription(string $description): static
            {
                return $this->rec('setDescription', $description);
            }

            private function rec(string $key, mixed $value): static
            {
                $list = $this->record[$key];
                $list[] = $value;
                $this->record[$key] = $list;
                $ids = $this->record['receivers'];
                $ids[] = spl_object_id($this);
                $this->record['receivers'] = $ids;

                return $this;
            }
        };
        $record['sourceId'] = spl_object_id($page);

        return $page;
    }

    private function recordingLink(ArrayObject $record): Link
    {
        $link = new class($record) extends Link {
            public function __construct(private readonly ArrayObject $record)
            {
            }

            public function getProperties(): array
            {
                return $this->properties ?? [];
            }

            public function setInternalType(?string $type): static
            {
                return $this->rec('setInternalType', $type);
            }

            public function setInternal(?int $internal): static
            {
                return $this->rec('setInternal', $internal);
            }

            public function setDirect(string $direct): static
            {
                return $this->rec('setDirect', $direct);
            }

            public function setLinktype(string $linktype): static
            {
                return $this->rec('setLinktype', $linktype);
            }

            private function rec(string $key, mixed $value): static
            {
                $list = $this->record[$key];
                $list[] = $value;
                $this->record[$key] = $list;
                $ids = $this->record['receivers'];
                $ids[] = spl_object_id($this);
                $this->record['receivers'] = $ids;

                return $this;
            }
        };
        $record['sourceId'] = spl_object_id($link);

        return $link;
    }

    /**
     * @param string[] $denied
     */
    private function runReplace(object $source, MockObject $target, array $denied, ArrayObject $record): ArrayObject
    {
        $target->method('isPublished')->willReturn(false);
        $documentService = $this->createMock(DocumentServiceInterface::class);
        $documentService->method('getDocumentElement')
            ->willReturnCallback(static fn ($user, int $id) => $id === 1 ? $source : $target);
        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));
        $securityService->method('hasElementPermission')
            ->willReturnCallback(static function ($element, $user, string $permission) use ($denied): void {
                if (in_array($permission, $denied, true)) {
                    throw new ForbiddenException();
                }
            });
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
