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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Updater\Service;

use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface as DataObjectDataService;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DataServiceInterface as DocumentDataService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementIndexServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Updater\Service\AdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Updater\Service\UpdateService;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use function in_array;

final class UpdateServiceElementPermissionsTest extends Unit
{
    private MockObject&AdapterLoaderInterface $adapterLoader;

    private MockObject&SecurityServiceInterface $securityService;

    private MockObject&ServiceResolverInterface $serviceResolver;

    private MockObject&ElementSaveServiceInterface $saveService;

    private UpdateService $service;

    /** @var array<int, string> */
    private array $lookups = [];

    protected function setUp(): void
    {
        $this->lookups = [];
        $this->adapterLoader = $this->createMock(AdapterLoaderInterface::class);
        $this->securityService = $this->createMock(SecurityServiceInterface::class);
        $this->serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $this->saveService = $this->createMock(ElementSaveServiceInterface::class);
        $this->securityService->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));

        $this->service = new UpdateService(
            $this->adapterLoader,
            $this->createMock(DataObjectDataService::class),
            $this->createMock(DocumentDataService::class),
            $this->securityService,
            $this->serviceResolver,
            $this->createMock(ElementIndexServiceInterface::class),
            $this->saveService,
        );
    }

    public function testFolderUpdateWithoutAnyPermissionIsDenied(): void
    {
        $folder = $this->folder(3, 1);
        $this->resolve([3 => $folder, 2 => $this->folder(2, 1)]);
        $this->securityService->method('hasElementPermission')
            ->willThrowException(new ForbiddenException('denied'));
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('data-object', 3, ['parentId' => 2]);
    }

    public function testFolderMoveRequiresCreateOnDestination(): void
    {
        $folder = $this->folder(3, 1);
        $target = $this->folder(2, 1);
        $this->resolve([3 => $folder, 2 => $target]);
        $this->denyOn($target, 'create');
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('data-object', 3, ['parentId' => 2]);
    }

    public function testFolderMoveRequiresSettingsOrRenameOnElement(): void
    {
        $folder = $this->folder(3, 1);
        $this->resolve([3 => $folder, 2 => $this->folder(2, 1)]);
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(static function (ElementInterface $element, $user, string $permission) use ($folder): void {
                if ($element === $folder && in_array($permission, ['settings', 'rename'], true)) {
                    throw new ForbiddenException('denied');
                }
            });
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        try {
            $this->service->update('data-object', 3, ['parentId' => 2]);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            // Only the element itself was loaded, not the destination.
            $this->assertSame([3], $this->lookups);
        }
    }

    public function testFolderMoveWithRenameInsteadOfSettingsIsSaved(): void
    {
        $folder = $this->folder(3, 1);
        $this->resolve([3 => $folder, 2 => $this->folder(2, 1)]);
        $checked = [];
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(
                static function (ElementInterface $element, $user, string $permission) use ($folder, &$checked): void {
                    $checked[] = $permission;
                    if ($element === $folder && $permission === 'settings') {
                        throw new ForbiddenException('denied');
                    }
                }
            );
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('data-object', 3, ['parentId' => 2]);

        $this->assertContains('rename', $checked);
        $this->assertContains('create', $checked);
    }

    public function testFolderKeyChangeRequiresRename(): void
    {
        $folder = $this->folder(3, 1);
        $this->resolve([3 => $folder]);
        $this->denyOn($folder, 'rename');
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('data-object', 3, ['key' => 'renamed']);
    }

    public function testFolderLockedRequiresSettings(): void
    {
        $folder = $this->folder(3, 1);
        $this->resolve([3 => $folder]);
        $this->denyOn($folder, 'settings');
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('data-object', 3, ['locked' => 'self']);
    }

    /**
     * @dataProvider childrenSortingProvider
     */
    public function testChildrenSortingRequiresSettings(array $data): void
    {
        $folder = $this->folder(3, 1);
        $this->resolve([3 => $folder]);
        $this->denyOn($folder, 'settings');
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('data-object', 3, $data);
    }

    public static function childrenSortingProvider(): array
    {
        return [
            'childrenSortBy' => [['childrenSortBy' => 'index']],
            'childrenSortOrder' => [['childrenSortOrder' => 'DESC']],
        ];
    }

    public function testFolderPropertiesRequiresPropertiesPermission(): void
    {
        $folder = $this->folder(3, 1);
        $this->resolve([3 => $folder]);
        $this->denyOn($folder, 'properties');
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('data-object', 3, ['properties' => []]);
    }

    public function testConcreteMoveRequiresCreateOnDestination(): void
    {
        $object = $this->createMock(Concrete::class);
        $object->method('getParentId')->willReturn(1);
        $target = $this->folder(2, 1);
        $this->resolve([3 => $object, 2 => $target]);
        $this->denyOn($target, 'create');
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('data-object', 3, ['parentId' => 2, 'task' => 'save']);
    }

    public function testAssetMoveRequiresCreateOnDestination(): void
    {
        $asset = $this->createMock(Asset::class);
        $asset->method('getParentId')->willReturn(1);
        $target = $this->createMock(Asset\Folder::class);
        $this->resolve([4 => $asset, 2 => $target]);
        $this->denyOn($target, 'create');
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('asset', 4, ['parentId' => 2]);
    }

    /**
     * @dataProvider folderWriteFieldProvider
     */
    public function testFolderWriteFieldsRequireSave(array $data): void
    {
        $folder = $this->folder(3, 1);
        $this->resolve([3 => $folder]);
        $this->denyOn($folder, 'save');
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('data-object', 3, $data);
    }

    public static function folderWriteFieldProvider(): array
    {
        return [
            'index' => [['index' => 3]],
            'childrenSortBy' => [['childrenSortBy' => 'index']],
            'childrenSortOrder' => [['childrenSortOrder' => 'DESC']],
            'index with publish task' => [['index' => 3, 'task' => 'publish']],
        ];
    }

    public function testFolderWithUnchangedFieldsIsSavedWithoutDestinationLookup(): void
    {
        $folder = $this->folder(3, 1);
        $this->resolve([3 => $folder]);
        $permissions = [];
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(static function ($element, $user, string $permission) use (&$permissions): void {
                $permissions[] = $permission;
            });
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->exactly(2))->method('save');

        $this->service->update('data-object', 3, ['parentId' => 1, 'key' => 'folder']);
        $this->service->update('data-object', 3, ['parentId' => null]);

        $this->assertSame([3, 3], $this->lookups);
        $this->assertNotContains('create', $permissions);
        $this->assertNotContains('rename', $permissions);
    }

    private function denyOn(ElementInterface $denied, string $permission): void
    {
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(
                static function (ElementInterface $element, $user, string $perm) use ($denied, $permission): void {
                    if ($element === $denied && $perm === $permission) {
                        throw new ForbiddenException('denied');
                    }
                }
            );
    }

    private function folder(int $id, int $parentId): MockObject&Folder
    {
        $folder = $this->createMock(Folder::class);
        $folder->method('getId')->willReturn($id);
        $folder->method('getParentId')->willReturn($parentId);
        $folder->method('getKey')->willReturn('folder');

        return $folder;
    }

    private function resolve(array $elements): void
    {
        $this->serviceResolver->method('getElementById')
            ->willReturnCallback(function (string $type, int $id) use ($elements) {
                $this->lookups[] = $id;

                return $elements[$id] ?? null;
            });
    }
}
