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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Patcher\Service;

use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementIndexServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\AdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\PatchService;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\Asset\Image;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder as ObjectFolder;
use Pimcore\Model\Document\Folder as DocumentFolder;
use Pimcore\Model\Document\Page as DocumentPage;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use function in_array;

final class PatchServiceTest extends Unit
{
    private MockObject&AdapterLoaderInterface $adapterLoader;

    private MockObject&ElementServiceInterface $elementService;

    private MockObject&ElementSaveServiceInterface $saveService;

    private MockObject&SecurityServiceInterface $securityService;

    private MockObject&UserInterface $user;

    private PatchService $service;

    /**
     * @var array<string>
     */
    private array $denied = [];

    /**
     * @var array<string>
     */
    private array $checked = [];

    protected function setUp(): void
    {
        $this->denied = [];
        $this->checked = [];
        $this->adapterLoader = $this->createMock(AdapterLoaderInterface::class);
        $this->elementService = $this->createMock(ElementServiceInterface::class);
        $this->saveService = $this->createMock(ElementSaveServiceInterface::class);
        $this->securityService = $this->createMock(SecurityServiceInterface::class);
        $this->user = $this->createMock(UserInterface::class);

        $this->securityService->method('hasElementPermission')->willReturnCallback(
            function (ElementInterface $element, UserInterface $user, string $permission): void {
                $this->checked[] = $permission;
                if (in_array($permission, $this->denied, true)) {
                    throw new ForbiddenException('denied');
                }
            }
        );

        $this->service = new PatchService(
            $this->adapterLoader,
            $this->createMock(DataAdapterServiceInterface::class),
            $this->elementService,
            $this->createMock(JobExecutionAgentInterface::class),
            $this->createMock(ElementIndexServiceInterface::class),
            $this->saveService,
            $this->securityService,
        );
    }

    public function testDocumentFolderKeyChangeWithoutSaveIsDenied(): void
    {
        $this->denied = ['save'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'key' => 'x'],
            $this->user
        );
    }

    public function testDocumentKeyChangeWithoutRenameIsDenied(): void
    {
        $this->denied = ['rename'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'key' => 'x'],
            $this->user
        );
    }

    public function testSameKeyDoesNotRequireRename(): void
    {
        $this->denied = ['rename'];
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'same', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'key' => 'same', 'locked' => null],
            $this->user
        );
        $this->assertNotContains('rename', $this->checked);
    }

    public function testParentChangeWithoutCreateOnDestinationIsDenied(): void
    {
        $destination = $this->element(DocumentFolder::class, 'secret', 0);
        $this->elementService->method('getElementById')->willReturn($destination);
        $this->denied = ['create'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'parentId' => 3],
            $this->user
        );
    }

    public function testUnchangedParentDoesNotLoadDestination(): void
    {
        $this->elementService->expects($this->never())->method('getElementById');
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'parentId' => 1, 'locked' => null],
            $this->user
        );
    }

    public function testObjectFolderLockWithoutSettingsIsDenied(): void
    {
        $this->denied = ['settings'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(ObjectFolder::class, 'f', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'locked' => 'propagate'],
            $this->user
        );
    }

    public function testObjectFolderKeyChangeWithoutSaveIsDenied(): void
    {
        $this->denied = ['save'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(ObjectFolder::class, 'f', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'key' => 'new'],
            $this->user
        );
    }

    public function testAssetKeyChangeWithoutRenameIsDenied(): void
    {
        $this->denied = ['rename'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(Image::class, 'a', 1),
            ElementTypes::TYPE_ASSET,
            ['id' => 2, 'key' => 'new'],
            $this->user
        );
    }

    public function testPublishOnlyPatchDoesNotRequireSave(): void
    {
        $this->denied = ['save'];
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->patchElement(
            $this->element(Concrete::class, 'o', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'published' => true],
            $this->user
        );
        $this->assertNotContains('save', $this->checked);
    }

    public function testFullyAuthorisedPatchStillSaves(): void
    {
        $this->elementService->method('getElementById')
            ->willReturn($this->element(DocumentFolder::class, 'dest', 0));
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'key' => 'new', 'parentId' => 3, 'locked' => 'propagate'],
            $this->user
        );
        $this->assertContains('rename', $this->checked);
        $this->assertContains('create', $this->checked);
        $this->assertContains('settings', $this->checked);
    }

    public function testIdOnlyPatchWithoutSaveIsDenied(): void
    {
        $this->denied = ['save'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2],
            $this->user
        );
    }

    public function testIndexOnlyPatchWithoutSaveIsDenied(): void
    {
        $this->denied = ['save'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'index' => 0],
            $this->user
        );
    }

    public function testSaveTaskWithoutSaveIsDenied(): void
    {
        $this->assertWriteTaskDenied('save');
    }

    public function testAutoSaveTaskWithoutSaveIsDenied(): void
    {
        $this->assertWriteTaskDenied('autoSave');
    }

    public function testVersionTaskWithoutSaveIsDenied(): void
    {
        $this->assertWriteTaskDenied('version');
    }

    private function assertWriteTaskDenied(string $task): void
    {
        $this->denied = ['save'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(Concrete::class, 'o', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'task' => $task],
            $this->user
        );
    }

    public function testPublishTasksDoNotRequireSave(): void
    {
        $this->denied = ['save'];
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->exactly(2))->method('save');

        foreach (['publish', 'unpublish'] as $task) {
            $this->service->patchElement(
                $this->element(Concrete::class, 'o', 1),
                ElementTypes::TYPE_OBJECT,
                ['id' => 2, 'task' => $task],
                $this->user
            );
        }
        $this->assertNotContains('save', $this->checked);
    }

    public function testUnpublishDeniedIsRejectedBeforeAnyAdapterRuns(): void
    {
        $this->denied = ['unpublish'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'locked' => 'unlockPropagate', 'published' => false],
            $this->user
        );
    }

    public function testPublishDeniedIsRejectedBeforeAnyAdapterRuns(): void
    {
        $this->denied = ['publish'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(Concrete::class, 'o', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'key' => 'x', 'published' => true],
            $this->user
        );
    }

    public function testObjectFolderPublishedFlagWithoutSaveIsDenied(): void
    {
        $this->denied = ['save'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(ObjectFolder::class, 'old', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'published' => true],
            $this->user
        );
    }

    public function testObjectFolderPublishedFlagWithSaveStillSaves(): void
    {
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->patchElement(
            $this->element(ObjectFolder::class, 'old', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'published' => false],
            $this->user
        );
        $this->assertContains('save', $this->checked);
    }

    public function testPublishTaskDeniedIsRejectedBeforeAnyAdapterRuns(): void
    {
        $this->denied = ['publish'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(Concrete::class, 'o', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'locked' => 'unlockPropagate', 'task' => 'publish'],
            $this->user
        );
    }

    public function testUnpublishTaskDeniedIsRejectedBeforeAnyAdapterRuns(): void
    {
        $this->denied = ['unpublish'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'locked' => 'unlockPropagate', 'task' => 'unpublish'],
            $this->user
        );
    }

    /**
     * @dataProvider objectWriteFieldProvider
     */
    public function testObjectWriteFieldsWithoutSaveAreDenied(string $class, array $patch): void
    {
        $this->denied = ['save'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement($this->element($class, 'o', 1), ElementTypes::TYPE_OBJECT, $patch, $this->user);
    }

    public static function objectWriteFieldProvider(): array
    {
        $cases = [];
        foreach (['object' => Concrete::class, 'object folder' => ObjectFolder::class] as $name => $class) {
            $cases[$name . ' index'] = [$class, ['id' => 2, 'index' => 3]];
            $cases[$name . ' childrenSortBy'] = [$class, ['id' => 2, 'childrenSortBy' => 'key']];
            $cases[$name . ' childrenSortOrder'] = [$class, ['id' => 2, 'childrenSortOrder' => 'desc']];
        }

        return $cases;
    }

    public function testObjectIndexPatchWithSavePermissionIsSaved(): void
    {
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->patchElement(
            $this->element(Concrete::class, 'o', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'index' => 3],
            $this->user
        );
        $this->assertContains('save', $this->checked);
    }

    public function testParentChangeWithRenameInsteadOfSettingsIsSaved(): void
    {
        $this->denied = ['settings'];
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->elementService->method('getElementById')->willReturn($this->element(DocumentFolder::class, 'dest', 0));
        $this->saveService->expects($this->once())->method('save');

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'parentId' => 3],
            $this->user
        );
        $this->assertContains('rename', $this->checked);
        $this->assertContains('create', $this->checked);
    }

    public function testParentChangeWithoutSettingsOrRenameDoesNotLoadDestination(): void
    {
        $this->denied = ['settings', 'rename'];
        $this->expectNothingWritten();
        $this->elementService->expects($this->never())->method('getElementById');
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(DocumentFolder::class, 'old', 1),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'parentId' => 3],
            $this->user
        );
    }

    public function testPropertiesWithoutPropertiesPermissionAreDenied(): void
    {
        $this->denied = ['properties'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element(ObjectFolder::class, 'old', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'properties' => []],
            $this->user
        );
    }

    /**
     * @dataProvider nonBoolPublishedProvider
     */
    public function testNonBoolPublishedWithoutSaveIsDenied(string $class, string $type, mixed $published): void
    {
        $this->denied = ['save'];
        $this->expectNothingWritten();
        $this->expectException(ForbiddenException::class);

        $this->service->patchElement(
            $this->element($class, 'o', 1),
            $type,
            ['id' => 2, 'published' => $published],
            $this->user
        );
    }

    public static function nonBoolPublishedProvider(): array
    {
        $cases = [];
        $elements = [
            'object' => [Concrete::class, ElementTypes::TYPE_OBJECT],
            'document' => [DocumentPage::class, ElementTypes::TYPE_DOCUMENT],
        ];
        foreach ($elements as $name => [$class, $type]) {
            $cases[$name . ' null'] = [$class, $type, null];
            $cases[$name . ' zero'] = [$class, $type, 0];
            $cases[$name . ' string false'] = [$class, $type, 'false'];
        }

        return $cases;
    }

    /**
     * @dataProvider boolPublishedProvider
     */
    public function testBoolPublishedWithoutSaveStillSaves(
        string $class,
        string $type,
        bool $published,
        string $permission
    ): void {
        $this->denied = ['save'];
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->patchElement(
            $this->element($class, 'o', 1),
            $type,
            ['id' => 2, 'published' => $published],
            $this->user
        );
        $this->assertNotContains('save', $this->checked);
        $this->assertContains($permission, $this->checked);
    }

    public static function boolPublishedProvider(): array
    {
        $cases = [];
        $elements = [
            'object' => [Concrete::class, ElementTypes::TYPE_OBJECT],
            'document' => [DocumentPage::class, ElementTypes::TYPE_DOCUMENT],
        ];
        foreach ($elements as $name => [$class, $type]) {
            $cases[$name . ' publish'] = [$class, $type, true, 'publish'];
            $cases[$name . ' unpublish'] = [$class, $type, false, 'unpublish'];
        }

        return $cases;
    }

    public function testPublishTaskWithNullPublishedDoesNotRequireSave(): void
    {
        $this->denied = ['save'];
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->patchElement(
            $this->element(Concrete::class, 'o', 1),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'task' => 'publish', 'published' => null],
            $this->user
        );
        $this->assertNotContains('save', $this->checked);
        $this->assertContains('publish', $this->checked);
    }

    private function expectNothingWritten(): void
    {
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');
    }

    private function element(string $class, string $key, int $parentId): MockObject
    {
        $element = $this->createMock($class);
        $element->method('getKey')->willReturn($key);
        $element->method('getParentId')->willReturn($parentId);
        $element->method('getId')->willReturn(2);

        return $element;
    }
}
