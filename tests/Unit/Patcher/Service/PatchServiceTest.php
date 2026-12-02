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
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\RemoteStorageDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerWriteQueue;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\CoauthorService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementIndexServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementPlacementPermissionService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementPlacementPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\FieldValidationFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\PatchFolderParameter;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Context\McpCallContext;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\AdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\PatchService;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Asset\SubTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementSaveTasks;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseErrorKeys;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\VersionCoauthor;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Image;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder as DataObjectFolder;
use Pimcore\Model\Document\Folder as DocumentFolder;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version\CoauthorContext;
use RuntimeException;
use function array_column;
use function array_map;
use function in_array;
use function str_repeat;

/**
 * @internal
 */
final class PatchServiceTest extends Unit
{
    private Asset $element;

    private UserInterface $user;

    private CoauthorContext $coauthorContext;

    private McpCallContext $mcpCallContext;

    protected function _before(): void
    {
        $this->element = $this->makeEmpty(Asset::class);
        $this->user = $this->makeEmpty(UserInterface::class);
        $this->coauthorContext = new CoauthorContext();
        $this->mcpCallContext = new McpCallContext();
    }

    public function testPatchRejectsAnEmptyList(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createService(static fn () => null)->patch(ElementTypes::TYPE_DOCUMENT, [], $this->user);
    }

    public function testPatchRejectsAnEntryWithoutId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createService(static fn () => null)->patch(ElementTypes::TYPE_DOCUMENT, [[]], $this->user);
    }

    public function testPatchRejectsANonIntegerId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createService(static fn () => null)->patch(ElementTypes::TYPE_DOCUMENT, [['id' => '83']], $this->user);
    }

    public function testPatchRejectsAnInvalidEntryInAList(): void
    {
        // a batch must not start a job when one of its entries cannot be processed
        $this->expectException(InvalidArgumentException::class);

        $this->createService(static fn () => null)->patch(
            ElementTypes::TYPE_DOCUMENT,
            [['id' => 1], ['key' => 'no-id']],
            $this->user
        );
    }

    public function testPatchInsideMcpCallIgnoresPayloadCoauthorAndKeepsTheMcpCoauthor(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = [$this->coauthorContext->getType(), $this->coauthorContext->getCoauthor()];
        });

        $this->coauthorContext->withCoauthor('mcp-server', 'pme-test', function () use ($service): void {
            $this->mcpCallContext->run(fn () => $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [
                'coauthorType' => 'agent',
                'coauthor' => 'claimed-by-the-payload',
            ], $this->user));
        });

        $this->assertSame([['mcp-server', 'pme-test']], $captured);
    }

    public function testAsyncBatchPatchInsideMcpCallDropsThePayloadCoauthorBeforeTheWorkerSeesIt(): void
    {
        $job = null;
        $service = $this->createService(static fn () => null, jobCapture: $job);

        $this->mcpCallContext->run(fn () => $service->patch(ElementTypes::TYPE_ASSET, [
            ['id' => 1, 'coauthorType' => 'agent', 'coauthor' => 'claimed', 'key' => 'a'],
            ['id' => 2, 'key' => 'b'],
        ], $this->user));

        $this->assertInstanceOf(Job::class, $job);
        $this->assertSame([1 => ['id' => 1, 'key' => 'a'], 2 => ['id' => 2, 'key' => 'b']], $job->getEnvironmentData());
    }

    public function testAsyncBatchPatchOutsideMcpKeepsThePayloadCoauthor(): void
    {
        $job = null;
        $service = $this->createService(static fn () => null, jobCapture: $job);

        $service->patch(ElementTypes::TYPE_ASSET, [
            ['id' => 1, 'coauthorType' => 'agent', 'coauthor' => 'claimed'],
            ['id' => 2],
        ], $this->user);

        $this->assertSame('claimed', $job->getEnvironmentData()[1]['coauthor']);
    }

    public function testFolderPatchInsideMcpCallDropsThePayloadCoauthorBeforeTheWorkerSeesIt(): void
    {
        $job = null;
        $service = $this->createService(static fn () => null, jobCapture: $job);

        $this->mcpCallContext->run(fn () => $service->patchFolder(
            5,
            ElementTypes::TYPE_ASSET,
            new PatchFolderParameter(['coauthorType' => 'agent', 'coauthor' => 'claimed', 'key' => 'a'], null),
            $this->user
        ));

        $this->assertSame([5 => ['key' => 'a']], $job->getEnvironmentData());
    }

    public function testPatchInsideMcpCallWithoutStampSavesWithoutCoauthor(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = $this->coauthorContext->isActive();
        });

        $this->mcpCallContext->run(fn () => $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [
            'coauthorType' => 'agent',
            'coauthor' => 'claimed-by-the-payload',
        ], $this->user));

        $this->assertSame([false], $captured);
    }

    public function testPatchActivatesCoauthorContextDuringSaveAndRestoresAfter(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = [
                'active' => $this->coauthorContext->isActive(),
                'type' => $this->coauthorContext->getType(),
                'coauthor' => $this->coauthorContext->getCoauthor(),
            ];
        });

        $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [
            'coauthorType' => 'agent',
            'coauthor' => 'product-data-agent',
        ], $this->user);

        $this->assertSame(
            ['active' => true, 'type' => 'agent', 'coauthor' => 'product-data-agent'],
            $captured[0]
        );
        $this->assertFalse($this->coauthorContext->isActive());
        $this->assertNull($this->coauthorContext->getType());
        $this->assertNull($this->coauthorContext->getCoauthor());
    }

    /**
     * An auto-save must not write the owners of a reverse relation; an explicit save (also Save draft) does.
     *
     * @dataProvider remoteChangeTasksProvider
     */
    public function testPatchAppliesRemoteChangesOnlyForExplicitSaves(?string $task, bool $expectedApplied): void
    {
        $applied = 0;
        $adapter = new class($applied) implements SetterDataInterface, RemoteStorageDataInterface {
            public function __construct(private int &$calls)
            {
            }

            public function getDataForSetter(
                Concrete $element,
                Data $fieldDefinition,
                string $key,
                array $data,
                UserInterface $user,
                ?FieldContextData $contextData = null,
                bool $isPatch = false
            ): null {
                $this->calls++;

                return null;
            }
        };
        $class = (new ClassDefinition())->setId('test')->addFieldDefinition('owners', (new Input())->setName('owners'));
        $object = $this->makeEmpty(Concrete::class, ['getId' => 1, 'getClass' => $class]);
        $service = $this->createService(
            static fn () => null,
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $adapter])
        );

        $patch = ['editableData' => ['owners' => [['id' => 7]]]];
        if ($task !== null) {
            $patch['task'] = $task;
        }
        $service->patchElement($object, ElementTypes::TYPE_OBJECT, $patch, $this->user);

        $this->assertSame($expectedApplied ? 1 : 0, $applied);
    }

    /**
     * The owners of a reverse relation are written once the patched object is saved: a refused save drops them,
     * so saving the same instance later does not write what the refused patch planned.
     */
    public function testRefusedPatchDropsTheOwnerWritesItPlanned(): void
    {
        $ownerWriteQueue = new OwnerWriteQueue();
        $written = 0;
        $adapter = new class($ownerWriteQueue, $written) implements SetterDataInterface, RemoteStorageDataInterface {
            public function __construct(private OwnerWriteQueue $queue, private int &$written)
            {
            }

            public function getDataForSetter(
                Concrete $element,
                Data $fieldDefinition,
                string $key,
                array $data,
                UserInterface $user,
                ?FieldContextData $contextData = null,
                bool $isPatch = false
            ): null {
                $this->queue->defer($element, function (): void {
                    $this->written++;
                });

                return null;
            }
        };
        $class = (new ClassDefinition())->setId('test')->addFieldDefinition('owners', (new Input())->setName('owners'));
        $object = $this->makeEmpty(Concrete::class, ['getId' => 1, 'getClass' => $class]);
        $service = $this->createService(
            static function (): void {
                throw new ValidationException('Empty mandatory field [ code ]');
            },
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $adapter]),
            ownerWriteQueue: $ownerWriteQueue
        );

        try {
            $service->patchElement(
                $object,
                ElementTypes::TYPE_OBJECT,
                ['editableData' => ['owners' => [['id' => 7]]]],
                $this->user
            );
            $this->fail('Expected FieldValidationFailedException');
        } catch (FieldValidationFailedException) {
        }
        $ownerWriteQueue->flush($object);

        $this->assertSame(0, $written);
    }

    public static function remoteChangeTasksProvider(): array
    {
        return [
            'autoSave' => [ElementSaveTasks::AUTOSAVE->value, false],
            'unknown task' => ['draft', false],
            'version' => [ElementSaveTasks::VERSION->value, true],
            'save' => [ElementSaveTasks::SAVE->value, true],
            'publish' => [ElementSaveTasks::PUBLISH->value, true],
            'unpublish' => [ElementSaveTasks::UNPUBLISH->value, true],
            'no task' => [null, true],
        ];
    }

    public function testPatchWithoutCoauthorKeysNeverActivatesContext(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = $this->coauthorContext->isActive();
        });

        $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [], $this->user);

        $this->assertSame([false], $captured);
        $this->assertFalse($this->coauthorContext->isActive());
    }

    public function testPatchWithPayloadCoauthorOverridesOuterContextAndRestoresItAfter(): void
    {
        $this->coauthorContext->set('agent', 'data-management');

        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = [
                'type' => $this->coauthorContext->getType(),
                'coauthor' => $this->coauthorContext->getCoauthor(),
            ];
        });

        $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [
            'coauthorType' => 'automation',
            'coauthor' => 'import-job',
        ], $this->user);

        $this->assertSame(['type' => 'automation', 'coauthor' => 'import-job'], $captured[0]);
        $this->assertSame('agent', $this->coauthorContext->getType());
        $this->assertSame('data-management', $this->coauthorContext->getCoauthor());
    }

    public function testPatchRestoresContextWhenSaveThrows(): void
    {
        $service = $this->createService(static function (): void {
            throw new RuntimeException('boom');
        });

        try {
            $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [
                'coauthorType' => 'agent',
                'coauthor' => 'product-data-agent',
            ], $this->user);
            $this->fail('Expected ElementSavingFailedException was not thrown');
        } catch (ElementSavingFailedException $e) {
            $this->assertStringContainsString('boom', $e->getMessage());
        }

        $this->assertFalse($this->coauthorContext->isActive());
        $this->assertNull($this->coauthorContext->getType());
        $this->assertNull($this->coauthorContext->getCoauthor());
    }

    /**
     * @dataProvider deniedPlacementProvider
     */
    public function testPatchWithoutThePermissionForKeyOrParentChangeSavesNothing(array $patch, string $denied): void
    {
        $element = $this->makeEmpty(DataObjectFolder::class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'old']);
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'hasElementPermission' => static function ($element, $user, string $permission) use ($denied): void {
                if ($permission === $denied || $denied === '*') {
                    throw new ForbiddenException('denied');
                }
            },
        ]);
        $saved = false;
        $adapterLoader = $this->createMock(AdapterLoaderInterface::class);
        $adapterLoader->expects($this->never())->method('loadAdapters');
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            placementPermissionService: new ElementPlacementPermissionService(
                $securityService,
                $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $element]),
            ),
            adapterLoader: $adapterLoader
        );

        try {
            $service->patchElement($element, ElementTypes::TYPE_OBJECT, $patch, $this->user);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertFalse($saved);
        }
    }

    public static function deniedPlacementProvider(): array
    {
        return [
            'rename without rename' => [['key' => 'new'], 'rename'],
            'move without create on the new parent' => [['parentId' => 5], 'create'],
            'move without settings or rename on the element' => [['parentId' => 5], '*'],
        ];
    }

    public function testDocumentFolderKeyChangeWithoutSaveIsDenied(): void
    {
        $this->assertPatchDenied(DocumentFolder::class, ElementTypes::TYPE_DOCUMENT, ['id' => 2, 'key' => 'x'], 'save');
    }

    public function testObjectFolderKeyChangeWithoutSaveIsDenied(): void
    {
        $this->assertPatchDenied(
            DataObjectFolder::class,
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'key' => 'new'],
            'save'
        );
    }

    public function testObjectFolderLockWithoutSettingsIsDenied(): void
    {
        $this->assertPatchDenied(
            DataObjectFolder::class,
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'locked' => 'propagate'],
            'settings'
        );
    }

    public function testChildrenSortingWithoutSettingsIsDenied(): void
    {
        $this->assertPatchDenied(
            DocumentFolder::class,
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'childrenSortBy' => 'index'],
            'settings'
        );
    }

    public function testIdOnlyPatchWithoutSaveIsDenied(): void
    {
        $this->assertPatchDenied(DocumentFolder::class, ElementTypes::TYPE_DOCUMENT, ['id' => 2], 'save');
    }

    public function testIndexOnlyPatchWithoutSaveIsDenied(): void
    {
        $this->assertPatchDenied(DocumentFolder::class, ElementTypes::TYPE_DOCUMENT, ['id' => 2, 'index' => 0], 'save');
    }

    /**
     * @dataProvider objectOrderingPatchProvider
     */
    public function testObjectOrderingPatchWithoutSaveIsDenied(string $class, array $patch): void
    {
        $this->assertPatchDenied($class, ElementTypes::TYPE_OBJECT, $patch, 'save');
    }

    public static function objectOrderingPatchProvider(): array
    {
        return [
            'object index' => [Concrete::class, ['id' => 2, 'index' => 3]],
            'object children sort' => [Concrete::class, ['id' => 2, 'childrenSortBy' => 'key']],
            'object folder index' => [DataObjectFolder::class, ['id' => 2, 'index' => 3]],
            'object folder children sort' => [DataObjectFolder::class, ['id' => 2, 'childrenSortOrder' => 'desc']],
        ];
    }

    public function testObjectIndexPatchWithSavePermissionIsSaved(): void
    {
        $checked = $this->patchWithDenied(Concrete::class, ElementTypes::TYPE_OBJECT, ['id' => 2, 'index' => 3], []);

        $this->assertContains('save', $checked);
    }

    /**
     * @dataProvider writeTaskProvider
     */
    public function testWriteTaskWithoutSaveIsDenied(string $task): void
    {
        $this->assertPatchDenied(Concrete::class, ElementTypes::TYPE_OBJECT, ['id' => 2, 'task' => $task], 'save');
    }

    public static function writeTaskProvider(): array
    {
        return [
            'save' => ['save'],
            'autoSave' => ['autoSave'],
            'version' => ['version'],
        ];
    }

    public function testUnpublishDeniedIsRejectedBeforeAnyAdapterRuns(): void
    {
        $this->assertPatchDenied(
            DocumentFolder::class,
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'locked' => 'unlockPropagate', 'published' => false],
            'unpublish'
        );
    }

    public function testPublishDeniedIsRejectedBeforeAnyAdapterRuns(): void
    {
        $this->assertPatchDenied(
            Concrete::class,
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'key' => 'x', 'published' => true],
            'publish'
        );
    }

    public function testObjectIdOnlyPatchWithoutSaveIsDenied(): void
    {
        $this->assertPatchDenied(Concrete::class, ElementTypes::TYPE_OBJECT, ['id' => 2], 'save');
    }

    public function testObjectCoauthorOnlyPatchWithoutSaveIsDenied(): void
    {
        $this->assertPatchDenied(
            Concrete::class,
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'coauthorType' => 'agent', 'coauthor' => 'product-data-agent'],
            'save'
        );
    }

    public function testObjectFolderPublishedFlagWithoutSaveIsDenied(): void
    {
        $this->assertPatchDenied(
            DataObjectFolder::class,
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'published' => true],
            'save'
        );
    }

    public function testObjectFolderPublishedFlagWithSaveStillSaves(): void
    {
        $checked = $this->patchWithDenied(
            DataObjectFolder::class,
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'published' => false],
            []
        );

        $this->assertContains('save', $checked);
    }

    public function testPublishTaskDeniedIsRejectedBeforeAnyAdapterRuns(): void
    {
        $this->assertPatchDenied(
            Concrete::class,
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'locked' => 'unlockPropagate', 'task' => 'publish'],
            'publish'
        );
    }

    public function testUnpublishTaskDeniedIsRejectedBeforeAnyAdapterRuns(): void
    {
        $this->assertPatchDenied(
            DocumentFolder::class,
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'locked' => 'unlockPropagate', 'task' => 'unpublish'],
            'unpublish'
        );
    }

    public function testAssetKeyChangeWithoutRenameIsDenied(): void
    {
        $element = $this->makeEmpty(Image::class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'a']);
        $securityService = $this->deniedSecurityService(['rename'], $checked);
        $this->assertPatchOfElementDenied(
            $element,
            ElementTypes::TYPE_ASSET,
            ['id' => 2, 'key' => 'new'],
            $securityService,
            new ElementPlacementPermissionService(
                $securityService,
                $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $element]),
            )
        );
    }

    public function testPublishOnlyPatchDoesNotRequireSave(): void
    {
        $checked = $this->patchWithDenied(Concrete::class, ElementTypes::TYPE_OBJECT, ['id' => 2, 'published' => true]);

        $this->assertNotContains('save', $checked);
        $this->assertContains('publish', $checked);
    }

    public function testPublishTasksDoNotRequireSave(): void
    {
        foreach (['publish', 'unpublish'] as $task) {
            $checked = $this->patchWithDenied(Concrete::class, ElementTypes::TYPE_OBJECT, ['id' => 2, 'task' => $task]);
            $this->assertNotContains('save', $checked);
        }
    }

    public function testFullyAuthorisedPatchStillSaves(): void
    {
        $checked = $this->patchWithDenied(
            DocumentFolder::class,
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'key' => 'new', 'parentId' => 3, 'locked' => 'propagate'],
            []
        );

        $this->assertContains('save', $checked);
        $this->assertContains('settings', $checked);
    }

    /**
     * Patches an element with the permissions in $denied refused, asserts it was saved once and
     * returns the permissions that were checked.
     */
    private function patchWithDenied(string $class, string $elementType, array $patch, array $denied = ['save']): array
    {
        $checked = [];
        $saved = 0;
        $element = $this->makeEmpty($class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'old']);
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved++;
            },
            securityService: $this->deniedSecurityService($denied, $checked)
        );

        $service->patchElement($element, $elementType, $patch, $this->user);
        $this->assertSame(1, $saved);

        return $checked;
    }

    private function assertPatchDenied(string $class, string $elementType, array $patch, string $denied): void
    {
        $securityService = $this->deniedSecurityService([$denied], $checked);
        $this->assertPatchOfElementDenied(
            $this->makeEmpty($class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'old']),
            $elementType,
            $patch,
            $securityService
        );
    }

    private function assertPatchOfElementDenied(
        object $element,
        string $elementType,
        array $patch,
        SecurityServiceInterface $securityService,
        ?ElementPlacementPermissionServiceInterface $placementPermissionService = null
    ): void {
        $saved = false;
        $adapterLoader = $this->createMock(AdapterLoaderInterface::class);
        $adapterLoader->expects($this->never())->method('loadAdapters');
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            placementPermissionService: $placementPermissionService,
            adapterLoader: $adapterLoader,
            securityService: $securityService
        );

        try {
            $service->patchElement($element, $elementType, $patch, $this->user);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertFalse($saved);
        }
    }

    /**
     * @dataProvider nonBooleanPublishedProvider
     */
    public function testNonBooleanPublishedWithoutSaveIsDenied(string $class, string $elementType, mixed $published): void
    {
        $this->assertPatchDenied($class, $elementType, ['id' => 2, 'published' => $published], 'save');
    }

    public static function nonBooleanPublishedProvider(): array
    {
        $object = [Concrete::class, ElementTypes::TYPE_OBJECT];
        $documentFolder = [DocumentFolder::class, ElementTypes::TYPE_DOCUMENT];

        return [
            'object published null' => [...$object, null],
            'document published null' => [...$documentFolder, null],
            'object published zero' => [...$object, 0],
            'object published string' => [...$object, 'false'],
            'document published zero' => [...$documentFolder, 0],
            'document published string' => [...$documentFolder, 'false'],
        ];
    }

    public function testUnpublishFlagDoesNotRequireSave(): void
    {
        $checked = $this->patchWithDenied(Concrete::class, ElementTypes::TYPE_OBJECT, ['id' => 2, 'published' => false]);

        $this->assertNotContains('save', $checked);
        $this->assertContains('unpublish', $checked);
    }

    public function testPublishTaskWithNullFlagDoesNotRequireSave(): void
    {
        $checked = $this->patchWithDenied(
            Concrete::class,
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'task' => 'publish', 'published' => null]
        );

        $this->assertNotContains('save', $checked);
    }

    private function deniedSecurityService(array $denied, ?array &$checked): SecurityServiceInterface
    {
        $checked = [];

        return $this->makeEmpty(SecurityServiceInterface::class, [
            'hasElementPermission' => static function ($element, $user, string $permission) use (
                $denied,
                &$checked
            ): void {
                $checked[] = $permission;
                if (in_array($permission, $denied, true)) {
                    throw new ForbiddenException('denied');
                }
            },
        ]);
    }

    /**
     * Regression test for pimcore/platform-version#376: a validation failure during a PATCH must reach
     * the client as a 422, not as a generic saving error.
     */
    public function testPatchMapsValidationExceptionToFieldValidationFailed(): void
    {
        $service = $this->createService(static function (): void {
            throw new ValidationException('field is mandatory');
        });

        $this->expectException(FieldValidationFailedException::class);
        $this->expectExceptionMessage('field is mandatory');

        $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [], $this->user);
    }

    /**
     * The sibling of the case above, on the same boundary: a refusal that already carries its own
     * status and error key - which is how the Classification Store refuses a value the key's
     * declaration does not permit - reaches the client as that, and is not masked as a 500 with the
     * generic error key.
     */
    public function testPatchKeepsTheStatusAndErrorKeyOfAValidationRefusal(): void
    {
        $service = $this->createService(static function (): void {
            throw new InvalidArgumentException(
                'The value names a variant the key does not declare.',
                errorKey: HttpResponseErrorKeys::UNDECLARED_VARIANT->value
            );
        });

        try {
            $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [], $this->user);
            $this->fail('Expected the refusal to reach the caller');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(HttpResponseCodes::UNPROCESSABLE_CONTENT->value, $exception->getStatusCode());
            $this->assertSame(HttpResponseErrorKeys::UNDECLARED_VARIANT->value, $exception->getErrorKey());
        }
    }

    public function testPatchRestoresOuterContextWhenSaveThrows(): void
    {
        $this->coauthorContext->set('agent', 'data-management');

        $service = $this->createService(static function (): void {
            throw new RuntimeException('boom');
        });

        try {
            $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [
                'coauthorType' => 'automation',
                'coauthor' => 'import-job',
            ], $this->user);
            $this->fail('Expected ElementSavingFailedException was not thrown');
        } catch (ElementSavingFailedException) {
            // expected - assertions happen after the try/catch
        }

        $this->assertSame('agent', $this->coauthorContext->getType());
        $this->assertSame('data-management', $this->coauthorContext->getCoauthor());
    }

    public function testPatchWithEmptyStringCoauthorKeysNeverActivatesContext(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = $this->coauthorContext->isActive();
        });

        $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [
            'coauthorType' => '',
            'coauthor' => '',
        ], $this->user);

        $this->assertSame([false], $captured);
        $this->assertFalse($this->coauthorContext->isActive());
    }

    public function testPatchRejectsOverlongCoauthorTypeBeforeSaving(): void
    {
        $saved = false;
        $service = $this->createService(static function () use (&$saved): void {
            $saved = true;
        });

        $this->expectException(InvalidArgumentException::class);

        try {
            $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [
                'coauthorType' => str_repeat('a', VersionCoauthor::MAX_TYPE_LENGTH + 1),
                'coauthor' => 'product-data-agent',
            ], $this->user);
        } finally {
            $this->assertFalse($saved);
            $this->assertFalse($this->coauthorContext->isActive());
        }
    }

    public function testPatchRejectsOverlongCoauthorBeforeSaving(): void
    {
        $saved = false;
        $service = $this->createService(static function () use (&$saved): void {
            $saved = true;
        });

        $this->expectException(InvalidArgumentException::class);

        try {
            $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [
                'coauthorType' => 'agent',
                'coauthor' => str_repeat('a', VersionCoauthor::MAX_COAUTHOR_LENGTH + 1),
            ], $this->user);
        } finally {
            $this->assertFalse($saved);
            $this->assertFalse($this->coauthorContext->isActive());
        }
    }

    public function testPatchAcceptsCoauthorValuesAtTheLengthLimit(): void
    {
        $coauthorType = str_repeat('a', VersionCoauthor::MAX_TYPE_LENGTH);
        $coauthor = str_repeat('b', VersionCoauthor::MAX_COAUTHOR_LENGTH);

        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = [
                'type' => $this->coauthorContext->getType(),
                'coauthor' => $this->coauthorContext->getCoauthor(),
            ];
        });

        $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [
            'coauthorType' => $coauthorType,
            'coauthor' => $coauthor,
        ], $this->user);

        $this->assertSame(['type' => $coauthorType, 'coauthor' => $coauthor], $captured[0]);
    }

    public function testGalleryAddKeepsCropHotspotsAndMarkerOfExistingImage(): void
    {
        $existing = $this->galleryItem(1, 10);
        $result = $this->handleGalleryPatch('add', [$this->galleryItem(1, 90), $this->galleryItem(3, 30)], [$existing]);

        $this->assertSame([$existing, $this->galleryItem(3, 30)], $result);
    }

    public function testGalleryAddKeepsRepeatedImages(): void
    {
        $result = $this->handleGalleryPatch(
            'add',
            [$this->galleryItem(3, 30)],
            [$this->galleryItem(1, 10), $this->galleryItem(1, 11), $this->galleryItem(2, 20)]
        );

        $this->assertSame([10, 11, 20, 30], $this->extractCropTops($result));
    }

    public function testGalleryReplaceStillUpdatesCropOfExistingImage(): void
    {
        $result = $this->handleGalleryPatch('replace', [$this->galleryItem(1, 90)], [$this->galleryItem(1, 10)]);

        $this->assertSame([$this->galleryItem(1, 90)], $result);
    }

    public function testGalleryRemoveDropsEveryOccurrenceOfImage(): void
    {
        $result = $this->handleGalleryPatch(
            'remove',
            [$this->galleryItem(1, 0)],
            [$this->galleryItem(1, 10), $this->galleryItem(2, 20), $this->galleryItem(1, 11)]
        );

        $this->assertSame([20], $this->extractCropTops($result));
    }

    /**
     * Core Hotspotimage::normalize() omits the image key when the item has no image.
     */
    public function testGalleryItemWithoutImageIsKeptOnAddAndRemove(): void
    {
        $withoutImage = $this->galleryItem(1, 10);
        unset($withoutImage['image']);
        $existing = [$withoutImage, $this->galleryItem(2, 20)];

        $added = $this->handleGalleryPatch('add', [$this->galleryItem(3, 30)], $existing);
        $removed = $this->handleGalleryPatch('remove', [$this->galleryItem(2, 0)], $existing);

        $this->assertSame([$withoutImage, $this->galleryItem(2, 20), $this->galleryItem(3, 30)], $added);
        $this->assertSame([$withoutImage], $removed);
    }

    public function testAddAppendsEntriesWithoutElement(): void
    {
        $withoutImage = $this->galleryItem(3, 30);
        unset($withoutImage['image']);

        $result = $this->handleGalleryPatch('add', [$withoutImage, $withoutImage], [$this->galleryItem(1, 10)]);

        $this->assertSame([$this->galleryItem(1, 10), $withoutImage, $withoutImage], $result);
    }

    public function testAddAppendsRepeatedNewElementOnlyWhenRepeatedEntriesAreAllowed(): void
    {
        $patch = ['action' => 'add', 'data' => [['id' => 3, 'type' => 'object'], ['id' => 3, 'type' => 'object']]];
        $service = $this->createService(static fn () => null);

        $this->assertCount(2, $service->handlePatchDataField($patch, []));
        $this->assertCount(1, $service->handlePatchDataField($patch, [], null, false));
    }

    public function testRepeatedExistingEntriesAreKeptOnceWhenRepeatedEntriesAreNotAllowed(): void
    {
        $existing = [['id' => 1, 'type' => 'object'], ['id' => 2, 'type' => 'object'], ['id' => 1, 'type' => 'object']];
        $service = $this->createService(static fn () => null);

        $added = $service->handlePatchDataField(
            ['action' => 'add', 'data' => [['id' => 3, 'type' => 'object']]],
            $existing,
            null,
            false
        );
        $removed = $service->handlePatchDataField(
            ['action' => 'remove', 'data' => [['id' => 2, 'type' => 'object']]],
            $existing,
            null,
            false
        );

        $this->assertSame([[1, 'object'], [2, 'object'], [3, 'object']], $this->extractIdsAndTypes($added));
        $this->assertSame([[1, 'object']], $this->extractIdsAndTypes($removed));
    }

    /**
     * The Studio batch edit form sends data null when "Add"/"Remove" is chosen without selecting anything.
     */
    public function testPatchWithoutDataKeepsExistingEntries(): void
    {
        $existing = [$this->galleryItem(1, 10)];

        $this->assertSame($existing, $this->handleGalleryPatch('add', null, $existing));
        $this->assertSame($existing, $this->handleGalleryPatch('remove', null, $existing));
        $this->assertSame([], $this->handleGalleryPatch('add', null, []));
    }

    public function testPatchWithoutDataKeyKeepsExistingEntries(): void
    {
        $existing = [['id' => 1, 'type' => 'object']];

        $result = $this->createService(static fn () => null)->handlePatchDataField(['action' => 'add'], $existing);

        $this->assertSame($existing, $result);
    }

    public function testDataObjectTypeMatchesObjectEntries(): void
    {
        $existing = [['id' => 1, 'type' => 'object'], ['id' => 2, 'type' => 'object']];
        $service = $this->createService(static fn () => null);

        $added = $service->handlePatchDataField(
            ['action' => 'add', 'data' => [['id' => 2, 'type' => 'data-object']]],
            $existing
        );
        $removed = $service->handlePatchDataField(
            ['action' => 'remove', 'data' => [['id' => 1, 'type' => 'data-object']]],
            $existing
        );

        $this->assertSame($existing, $added);
        $this->assertSame([[2, 'object']], $this->extractIdsAndTypes($removed));
    }

    public function testPlainListIsReturnedUnchanged(): void
    {
        $value = [$this->galleryItem(2, 20)];

        $result = $this->createService(static fn () => null)->handlePatchDataField(
            $value,
            [$this->galleryItem(1, 10)],
            SubTypes::IMAGE->value
        );

        $this->assertSame($value, $result);
    }

    public function testPatchWithoutActionReplacesWithData(): void
    {
        $data = [$this->galleryItem(2, 20)];

        $this->assertSame($data, $this->handleGalleryPatch(null, $data, [$this->galleryItem(1, 10)]));
    }

    public function testReplaceWithoutDataClearsField(): void
    {
        $this->assertSame([], $this->handleGalleryPatch('replace', null, [$this->galleryItem(1, 10)]));
    }

    public function testAddOfAlreadyRelatedElementCreatesNoDuplicate(): void
    {
        $existing = [['id' => 1, 'type' => 'object'], ['id' => 2, 'type' => 'object']];

        $result = $this->createService(static fn () => null)->handlePatchDataField(
            ['action' => 'add', 'data' => [['id' => 2, 'type' => 'object'], ['id' => 3, 'type' => 'asset']]],
            $existing
        );

        $this->assertSame([[1, 'object'], [2, 'object'], [3, 'asset']], $this->extractIdsAndTypes($result));
    }

    public function testRemoveOfSimpleRelationKeepsOtherElements(): void
    {
        $existing = [['id' => 1, 'type' => 'object'], ['id' => 2, 'type' => 'object'], ['id' => 1, 'type' => 'asset']];

        $result = $this->createService(static fn () => null)->handlePatchDataField(
            ['action' => 'remove', 'data' => [['id' => 1, 'type' => 'object']]],
            $existing
        );

        $this->assertSame([[2, 'object'], [1, 'asset']], $this->extractIdsAndTypes($result));
    }

    private function handleGalleryPatch(?string $action, ?array $newData, array $existing): array
    {
        $patch = ['data' => $newData];
        if ($action !== null) {
            $patch['action'] = $action;
        }

        return $this->createService(static fn () => null)->handlePatchDataField(
            $patch,
            $existing,
            SubTypes::IMAGE->value
        );
    }

    /**
     * Shape produced by core Hotspotimage::normalize(), the crop top identifies the item in assertions.
     */
    private function galleryItem(int $imageId, int $cropTop): array
    {
        return [
            'hotspots' => [['name' => 'spot', 'top' => $cropTop, 'left' => 5, 'width' => 10, 'height' => 10]],
            'marker' => [['name' => 'pin', 'top' => $cropTop, 'left' => 1]],
            'crop' => ['cropTop' => $cropTop, 'cropLeft' => 0, 'cropWidth' => 50, 'cropHeight' => 50],
            'image' => ['type' => 'asset', 'id' => $imageId],
        ];
    }

    private function extractCropTops(array $items): array
    {
        return array_column(array_column($items, 'crop'), 'cropTop');
    }

    private function extractIdsAndTypes(array $items): array
    {
        return array_map(static fn (array $item) => [$item['id'], $item['type']], $items);
    }

    private function createService(
        callable $onSave,
        ?DataAdapterServiceInterface $dataAdapterService = null,
        ?Job &$jobCapture = null,
        ?ElementPlacementPermissionServiceInterface $placementPermissionService = null,
        ?AdapterLoaderInterface $adapterLoader = null,
        ?SecurityServiceInterface $securityService = null,
        ?OwnerWriteQueue $ownerWriteQueue = null
    ): PatchService {
        return new PatchService(
            adapterLoader: $adapterLoader ?? $this->makeEmpty(AdapterLoaderInterface::class, [
                'loadAdapters' => [],
            ]),
            dataAdapterService: $dataAdapterService ?? $this->makeEmpty(DataAdapterServiceInterface::class),
            elementService: $this->makeEmpty(ElementServiceInterface::class),
            jobExecutionAgent: $this->makeEmpty(JobExecutionAgentInterface::class, [
                'startJobExecution' => function (Job $job) use (&$jobCapture): JobRun {
                    $jobCapture = $job;

                    return $this->makeEmpty(JobRun::class, ['getId' => 7]);
                },
            ]),
            indexService: $this->makeEmpty(ElementIndexServiceInterface::class),
            elementSaveService: $this->makeEmpty(ElementSaveServiceInterface::class, [
                'save' => $onSave,
            ]),
            securityService: $securityService ?? $this->makeEmpty(SecurityServiceInterface::class),
            coauthorService: new CoauthorService($this->coauthorContext, $this->mcpCallContext),
            placementPermissionService: $placementPermissionService
                ?? $this->makeEmpty(ElementPlacementPermissionServiceInterface::class),
            ownerWriteQueue: $ownerWriteQueue ?? new OwnerWriteQueue(),
        );
    }
}
