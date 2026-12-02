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
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\RemoteStorageDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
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
use Pimcore\Bundle\StudioBackendBundle\Patcher\Adapter\PatchAdapterInterface;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\AdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\PatchService;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Asset\SubTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementSaveTasks;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\VersionCoauthor;
use Pimcore\Model\Asset;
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

    protected function _before(): void
    {
        $this->element = $this->makeEmpty(Asset::class);
        $this->user = $this->makeEmpty(UserInterface::class);
        $this->coauthorContext = new CoauthorContext();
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
    public function testPatchWithoutThePermissionForKeyParentOrTreeSettingSavesNothing(
        array $patch,
        string $denied,
        string $class = DataObjectFolder::class,
        string $elementType = ElementTypes::TYPE_OBJECT
    ): void {
        $element = $this->makeEmpty($class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'old']);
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
            $service->patchElement($element, $elementType, $patch, $this->user);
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
            'lock without settings' => [['locked' => 'propagate'], 'settings'],
            'unlock the subtree without settings' => [['locked' => 'unlockPropagate'], 'settings'],
            'position without settings' => [['index' => 3], 'settings'],
            'children sort without settings' => [
                ['childrenSortBy' => 'index', 'childrenSortOrder' => 'DESC'],
                'settings',
            ],
            'asset lock without settings' => [
                ['locked' => 'self'],
                'settings',
                Asset::class,
                ElementTypes::TYPE_ASSET,
            ],
            'asset subtree unlock without settings' => [
                ['locked' => 'unlockPropagate'],
                'settings',
                Asset::class,
                ElementTypes::TYPE_ASSET,
            ],
        ];
    }

    /**
     * @dataProvider deniedWritePermissionProvider
     */
    public function testPatchWithoutTheWritePermissionWritesNothing(
        array $patch,
        string $denied,
        string $class,
        string $elementType
    ): void {
        $element = $this->makeEmpty($class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'old']);
        $checked = [];
        $saved = false;
        $adapterLoader = $this->createMock(AdapterLoaderInterface::class);
        $adapterLoader->expects($this->never())->method('loadAdapters');
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            adapterLoader: $adapterLoader,
            securityService: $this->permissionCheckingSecurityService([$denied], $checked)
        );

        try {
            $service->patchElement($element, $elementType, $patch, $this->user);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertFalse($saved);
        }
    }

    public static function deniedWritePermissionProvider(): array
    {
        $object = [Concrete::class, ElementTypes::TYPE_OBJECT];
        $documentFolder = [DocumentFolder::class, ElementTypes::TYPE_DOCUMENT];

        return [
            'document folder key change without save' => [['id' => 2, 'key' => 'x'], 'save', ...$documentFolder],
            'object folder key change without save' => [
                ['id' => 2, 'key' => 'new'],
                'save',
                DataObjectFolder::class,
                ElementTypes::TYPE_OBJECT,
            ],
            'object lock without save' => [['id' => 2, 'locked' => 'propagate'], 'save', ...$object],
            'id only without save' => [['id' => 2], 'save', ...$documentFolder],
            'object id only without save' => [['id' => 2], 'save', ...$object],
            'object published null without save' => [['id' => 2, 'published' => null], 'save', ...$object],
            'document published null without save' => [['id' => 2, 'published' => null], 'save', ...$documentFolder],
            'object published zero without save' => [['id' => 2, 'published' => 0], 'save', ...$object],
            'object published string without save' => [['id' => 2, 'published' => 'false'], 'save', ...$object],
            'document published zero without save' => [['id' => 2, 'published' => 0], 'save', ...$documentFolder],
            'document published string without save' => [
                ['id' => 2, 'published' => 'false'],
                'save',
                ...$documentFolder,
            ],
            'object coauthor only without save' => [
                ['id' => 2, 'coauthorType' => 'agent', 'coauthor' => 'product-data-agent'],
                'save',
                ...$object,
            ],
            'index only without save' => [['id' => 2, 'index' => 0], 'save', ...$documentFolder],
            'object index without save' => [['id' => 2, 'index' => 3], 'save', ...$object],
            'object children sort without save' => [['id' => 2, 'childrenSortBy' => 'key'], 'save', ...$object],
            'object folder index without save' => [
                ['id' => 2, 'index' => 3],
                'save',
                DataObjectFolder::class,
                ElementTypes::TYPE_OBJECT,
            ],
            'object folder children sort without save' => [
                ['id' => 2, 'childrenSortOrder' => 'desc'],
                'save',
                DataObjectFolder::class,
                ElementTypes::TYPE_OBJECT,
            ],
            'save task without save' => [['id' => 2, 'task' => 'save'], 'save', ...$object],
            'autoSave task without save' => [['id' => 2, 'task' => 'autoSave'], 'save', ...$object],
            'version task without save' => [['id' => 2, 'task' => 'version'], 'save', ...$object],
            'unpublish denied before any adapter runs' => [
                ['id' => 2, 'locked' => 'unlockPropagate', 'published' => false],
                'unpublish',
                ...$documentFolder,
            ],
            'document key change without rename' => [['id' => 2, 'key' => 'x'], 'rename', ...$documentFolder],
            'asset key change without rename' => [
                ['id' => 2, 'key' => 'new'],
                'rename',
                Asset::class,
                ElementTypes::TYPE_ASSET,
            ],
            'object folder lock without settings' => [
                ['id' => 2, 'locked' => 'propagate'],
                'settings',
                DataObjectFolder::class,
                ElementTypes::TYPE_OBJECT,
            ],
            'children sort without settings' => [['id' => 2, 'childrenSortOrder' => 'DESC'], 'settings', ...$object],
            'publish denied before any adapter runs' => [
                ['id' => 2, 'key' => 'x', 'published' => true],
                'publish',
                ...$object,
            ],
            'object folder published flag without save' => [
                ['id' => 2, 'published' => true],
                'save',
                DataObjectFolder::class,
                ElementTypes::TYPE_OBJECT,
            ],
            'publish task denied before any adapter runs' => [
                ['id' => 2, 'locked' => 'unlockPropagate', 'task' => 'publish'],
                'publish',
                ...$object,
            ],
            'unpublish task denied before any adapter runs' => [
                ['id' => 2, 'locked' => 'unlockPropagate', 'task' => 'unpublish'],
                'unpublish',
                ...$documentFolder,
            ],
        ];
    }

    /**
     * @dataProvider publishOnlyPatchProvider
     */
    public function testPublishOnlyPatchDoesNotRequireSave(array $patch): void
    {
        $checked = [];
        $saved = false;
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            securityService: $this->permissionCheckingSecurityService(['save'], $checked)
        );

        $service->patchElement(
            $this->makeEmpty(Concrete::class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'o']),
            ElementTypes::TYPE_OBJECT,
            $patch,
            $this->user
        );

        $this->assertTrue($saved);
        $this->assertNotContains('save', $checked);
    }

    public static function publishOnlyPatchProvider(): array
    {
        return [
            'published flag' => [['id' => 2, 'published' => true]],
            'unpublish flag' => [['id' => 2, 'published' => false]],
            'publish task with null flag' => [['id' => 2, 'task' => 'publish', 'published' => null]],
            'publish task' => [['id' => 2, 'task' => 'publish']],
            'unpublish task' => [['id' => 2, 'task' => 'unpublish']],
            'publish task with coauthor' => [
                ['id' => 2, 'task' => 'publish', 'coauthorType' => 'agent', 'coauthor' => 'product-data-agent'],
            ],
        ];
    }

    public function testMoveWithoutMovePermissionDoesNotLoadTheDestination(): void
    {
        $element = $this->makeEmpty(DataObjectFolder::class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'old']);
        $checked = [];
        $securityService = $this->permissionCheckingSecurityService(['settings', 'rename'], $checked);
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->expects($this->never())->method('getElementById');
        $elementService = $this->createMock(ElementServiceInterface::class);
        $elementService->expects($this->never())->method('getElementById');
        $saved = false;
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            placementPermissionService: new ElementPlacementPermissionService($securityService, $serviceResolver),
            securityService: $securityService,
            elementService: $elementService
        );

        try {
            $service->patchElement($element, ElementTypes::TYPE_OBJECT, ['id' => 2, 'parentId' => 5], $this->user);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertFalse($saved);
            $this->assertNotContains('create', $checked);
        }
    }

    public function testObjectIndexPatchWithSavePermissionIsSaved(): void
    {
        $checked = [];
        $saved = false;
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            securityService: $this->permissionCheckingSecurityService([], $checked)
        );

        $service->patchElement(
            $this->makeEmpty(Concrete::class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'o']),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'index' => 3],
            $this->user
        );

        $this->assertTrue($saved);
        $this->assertContains('save', $checked);
    }

    public function testObjectFolderPublishedFlagWithSaveStillSaves(): void
    {
        $checked = [];
        $saved = false;
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            securityService: $this->permissionCheckingSecurityService([], $checked)
        );

        $service->patchElement(
            $this->makeEmpty(DataObjectFolder::class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'old']),
            ElementTypes::TYPE_OBJECT,
            ['id' => 2, 'published' => false],
            $this->user
        );

        $this->assertTrue($saved);
        $this->assertContains('save', $checked);
    }

    public function testSameKeyDoesNotRequireRename(): void
    {
        $checked = [];
        $saved = false;
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            securityService: $this->permissionCheckingSecurityService(['rename'], $checked)
        );

        $service->patchElement(
            $this->makeEmpty(DocumentFolder::class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'same']),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'key' => 'same', 'locked' => null],
            $this->user
        );

        $this->assertTrue($saved);
        $this->assertNotContains('rename', $checked);
    }

    public function testUnchangedParentDoesNotLoadDestination(): void
    {
        $checked = [];
        $saved = false;
        $elementService = $this->createMock(ElementServiceInterface::class);
        $elementService->expects($this->never())->method('getElementById');
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            securityService: $this->permissionCheckingSecurityService([], $checked),
            elementService: $elementService
        );

        $service->patchElement(
            $this->makeEmpty(DocumentFolder::class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'old']),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'parentId' => 1, 'locked' => null],
            $this->user
        );

        $this->assertTrue($saved);
        $this->assertNotContains('create', $checked);
    }

    public function testAuthorisedWritePatchChecksSaveAndStillSaves(): void
    {
        $checked = [];
        $saved = false;
        $securityService = $this->permissionCheckingSecurityService([], $checked);
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            placementPermissionService: new ElementPlacementPermissionService(
                $securityService,
                $this->makeEmpty(ServiceResolverInterface::class, [
                    'getElementById' => $this->makeEmpty(DocumentFolder::class, ['getId' => 3]),
                ]),
            ),
            securityService: $securityService
        );

        $service->patchElement(
            $this->makeEmpty(DocumentFolder::class, ['getId' => 2, 'getParentId' => 1, 'getKey' => 'old']),
            ElementTypes::TYPE_DOCUMENT,
            ['id' => 2, 'key' => 'new', 'parentId' => 3, 'locked' => 'propagate'],
            $this->user
        );

        $this->assertTrue($saved);
        $this->assertContains('save', $checked);
        $this->assertContains('rename', $checked);
        $this->assertContains('create', $checked);
        $this->assertContains('settings', $checked);
    }

    /**
     * @param array<string> $denied
     * @param array<string> $checked
     */
    private function permissionCheckingSecurityService(array $denied, array &$checked): SecurityServiceInterface
    {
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
     * A refused value is a client error (422), not a failed save (500).
     */
    public function testPatchKeepsTheInvalidArgumentOfAnAdapterAndSavesNothing(): void
    {
        $saved = false;
        $refusal = new InvalidArgumentException('Value cannot be stored');
        $adapter = $this->makeEmpty(PatchAdapterInterface::class, [
            'patch' => static function () use ($refusal): void {
                throw $refusal;
            },
        ]);
        $service = $this->createService(
            static function () use (&$saved): void {
                $saved = true;
            },
            adapterLoader: $this->makeEmpty(AdapterLoaderInterface::class, ['loadAdapters' => [$adapter]])
        );

        try {
            $service->patchElement($this->element, ElementTypes::TYPE_ASSET, [], $this->user);
            $this->fail('The refusal has to reach the caller');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($refusal, $exception);
        }

        $this->assertFalse($saved);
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
        ?ElementPlacementPermissionServiceInterface $placementPermissionService = null,
        ?AdapterLoaderInterface $adapterLoader = null,
        ?SecurityServiceInterface $securityService = null,
        ?ElementServiceInterface $elementService = null
    ): PatchService {
        return new PatchService(
            adapterLoader: $adapterLoader ?? $this->makeEmpty(AdapterLoaderInterface::class, [
                'loadAdapters' => [],
            ]),
            dataAdapterService: $dataAdapterService ?? $this->makeEmpty(DataAdapterServiceInterface::class),
            elementService: $elementService ?? $this->makeEmpty(ElementServiceInterface::class, [
                'getElementById' => $this->makeEmpty(DocumentFolder::class, ['getId' => 3, 'getKey' => 'dest']),
            ]),
            jobExecutionAgent: $this->makeEmpty(JobExecutionAgentInterface::class),
            indexService: $this->makeEmpty(ElementIndexServiceInterface::class),
            elementSaveService: $this->makeEmpty(ElementSaveServiceInterface::class, [
                'save' => $onSave,
            ]),
            securityService: $securityService ?? $this->makeEmpty(SecurityServiceInterface::class),
            coauthorService: new CoauthorService($this->coauthorContext),
            placementPermissionService: $placementPermissionService
                ?? $this->makeEmpty(ElementPlacementPermissionServiceInterface::class),
        );
    }
}
