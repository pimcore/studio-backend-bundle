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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerWriteQueue;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface as DataObjectDataService;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DataServiceInterface as DocumentDataService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\CoauthorService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementIndexServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementPlacementPermissionService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementPlacementPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\FieldValidationFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Context\McpCallContext;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Updater\Service\AdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Updater\Service\UpdateService;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementSaveTasks;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\VersionCoauthor;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder as DataObjectFolder;
use Pimcore\Model\Document\Folder as DocumentFolder;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;
use Pimcore\Model\Version\CoauthorContext;
use ReflectionClass;
use RuntimeException;
use function array_map;
use function in_array;
use function str_repeat;

/**
 * @internal
 */
final class UpdateServiceTest extends Unit
{
    private const int ELEMENT_ID = 42;

    private const string PROPERTIES = 'properties';

    private ElementInterface $element;

    private CoauthorContext $coauthorContext;

    private McpCallContext $mcpCallContext;

    private MockObject&AdapterLoaderInterface $adapterLoader;

    private MockObject&DocumentDataService $documentDataService;

    private MockObject&SecurityServiceInterface $securityService;

    private MockObject&ServiceResolverInterface $serviceResolver;

    private MockObject&ElementSaveServiceInterface $saveService;

    private MockObject&UserInterface $user;

    private UpdateService $service;

    protected function _before(): void
    {
        $this->element = $this->makeEmpty(Asset::class);
        $this->coauthorContext = new CoauthorContext();
        $this->mcpCallContext = new McpCallContext();

        $this->adapterLoader = $this->createMock(AdapterLoaderInterface::class);
        $this->documentDataService = $this->createMock(DocumentDataService::class);
        $this->securityService = $this->createMock(SecurityServiceInterface::class);
        $this->serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $this->saveService = $this->createMock(ElementSaveServiceInterface::class);
        $this->user = $this->createMock(UserInterface::class);
        $this->securityService->method('getCurrentUser')->willReturn($this->user);

        $this->service = new UpdateService(
            adapterLoader: $this->adapterLoader,
            objectDataService: $this->createMock(DataObjectDataService::class),
            documentDataService: $this->documentDataService,
            securityService: $this->securityService,
            serviceResolver: $this->serviceResolver,
            indexService: $this->createMock(ElementIndexServiceInterface::class),
            elementSaveService: $this->saveService,
            coauthorService: new CoauthorService($this->coauthorContext, $this->mcpCallContext),
            languageService: $this->createMock(LanguageServiceInterface::class),
            placementPermissionService: new ElementPlacementPermissionService(
                $this->securityService,
                $this->serviceResolver,
            ),
            ownerWriteQueue: new OwnerWriteQueue(),
        );
    }

    public function testUpdateActivatesCoauthorContextDuringSaveAndRestoresAfter(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = [
                'active' => $this->coauthorContext->isActive(),
                'type' => $this->coauthorContext->getType(),
                'coauthor' => $this->coauthorContext->getCoauthor(),
            ];
        });

        $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, [
            'coauthorType' => 'agent',
            'coauthor' => 'product-data-agent',
        ]);

        $this->assertSame(
            ['active' => true, 'type' => 'agent', 'coauthor' => 'product-data-agent'],
            $captured[0]
        );
        $this->assertFalse($this->coauthorContext->isActive());
        $this->assertNull($this->coauthorContext->getType());
        $this->assertNull($this->coauthorContext->getCoauthor());
    }

    public function testUpdateWithoutCoauthorKeysNeverActivatesContext(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = $this->coauthorContext->isActive();
        });

        $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, []);

        $this->assertSame([false], $captured);
        $this->assertFalse($this->coauthorContext->isActive());
    }

    public function testUpdateWithPayloadCoauthorOverridesOuterContextAndRestoresItAfter(): void
    {
        $this->coauthorContext->set('agent', 'data-management');

        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = [
                'type' => $this->coauthorContext->getType(),
                'coauthor' => $this->coauthorContext->getCoauthor(),
            ];
        });

        $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, [
            'coauthorType' => 'automation',
            'coauthor' => 'import-job',
        ]);

        $this->assertSame(['type' => 'automation', 'coauthor' => 'import-job'], $captured[0]);
        $this->assertSame('agent', $this->coauthorContext->getType());
        $this->assertSame('data-management', $this->coauthorContext->getCoauthor());
    }

    public function testUpdateInsideMcpCallIgnoresPayloadCoauthorAndKeepsTheMcpCoauthor(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = [$this->coauthorContext->getType(), $this->coauthorContext->getCoauthor()];
        });

        $this->coauthorContext->withCoauthor('mcp-server', 'pme-test', function () use ($service): void {
            $this->mcpCallContext->run(fn () => $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, [
                'coauthorType' => 'agent',
                'coauthor' => 'claimed-by-the-payload',
            ]));
        });

        $this->assertSame([['mcp-server', 'pme-test']], $captured);
    }

    public function testUpdateInsideMcpCallWithoutStampSavesWithoutCoauthor(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = $this->coauthorContext->isActive();
        });

        $this->mcpCallContext->run(fn () => $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, [
            'coauthorType' => 'agent',
            'coauthor' => 'claimed-by-the-payload',
        ]));

        $this->assertSame([false], $captured);
    }

    public function testUpdateRestoresContextWhenSaveThrows(): void
    {
        $service = $this->createService(static function (): void {
            throw new RuntimeException('boom');
        });

        try {
            $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, [
                'coauthorType' => 'agent',
                'coauthor' => 'product-data-agent',
            ]);
            $this->fail('Expected ElementSavingFailedException was not thrown');
        } catch (ElementSavingFailedException $e) {
            $this->assertStringContainsString('boom', $e->getMessage());
        }

        $this->assertFalse($this->coauthorContext->isActive());
        $this->assertNull($this->coauthorContext->getType());
        $this->assertNull($this->coauthorContext->getCoauthor());
    }

    public function testUpdateRestoresOuterContextWhenSaveThrows(): void
    {
        $this->coauthorContext->set('agent', 'data-management');

        $service = $this->createService(static function (): void {
            throw new RuntimeException('boom');
        });

        try {
            $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, [
                'coauthorType' => 'automation',
                'coauthor' => 'import-job',
            ]);
            $this->fail('Expected ElementSavingFailedException was not thrown');
        } catch (ElementSavingFailedException) {
            // expected - assertions happen after the try/catch
        }

        $this->assertSame('agent', $this->coauthorContext->getType());
        $this->assertSame('data-management', $this->coauthorContext->getCoauthor());
    }

    public function testUpdateWithEmptyStringCoauthorKeysNeverActivatesContext(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = $this->coauthorContext->isActive();
        });

        $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, [
            'coauthorType' => '',
            'coauthor' => '',
        ]);

        $this->assertSame([false], $captured);
        $this->assertFalse($this->coauthorContext->isActive());
    }

    public function testUpdateWithOnlyCoauthorTypeNeverActivatesContext(): void
    {
        $captured = [];
        $service = $this->createService(function () use (&$captured): void {
            $captured[] = $this->coauthorContext->isActive();
        });

        $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, [
            'coauthorType' => 'agent',
        ]);

        $this->assertSame([false], $captured);
        $this->assertFalse($this->coauthorContext->isActive());
    }

    public function testUpdateRejectsOverlongCoauthorTypeBeforeSaving(): void
    {
        $saved = false;
        $service = $this->createService(static function () use (&$saved): void {
            $saved = true;
        });

        $this->expectException(InvalidArgumentException::class);

        try {
            $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, [
                'coauthorType' => str_repeat('a', VersionCoauthor::MAX_TYPE_LENGTH + 1),
                'coauthor' => 'product-data-agent',
            ]);
        } finally {
            $this->assertFalse($saved);
            $this->assertFalse($this->coauthorContext->isActive());
        }
    }

    public function testUpdateRejectsOverlongCoauthorBeforeSaving(): void
    {
        $saved = false;
        $service = $this->createService(static function () use (&$saved): void {
            $saved = true;
        });

        $this->expectException(InvalidArgumentException::class);

        try {
            $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, [
                'coauthorType' => 'agent',
                'coauthor' => str_repeat('b', VersionCoauthor::MAX_COAUTHOR_LENGTH + 1),
            ]);
        } finally {
            $this->assertFalse($saved);
            $this->assertFalse($this->coauthorContext->isActive());
        }
    }

    public function testValidationFailureOfADataObjectCarriesTheLanguagesTheUserMayView(): void
    {
        $this->element = $this->makeEmpty(Concrete::class, ['getClass' => new ClassDefinition()]);
        $service = $this->createService(static function (): void {
            throw new ValidationException('Validation failed');
        });

        try {
            $service->update(ElementTypes::TYPE_DATA_OBJECT, self::ELEMENT_ID, []);
            $this->fail('A FieldValidationFailedException is expected');
        } catch (FieldValidationFailedException $e) {
            $this->assertSame(['de'], $e->getViewableLanguages());
            $this->assertInstanceOf(ValidationException::class, $e->getPrevious());
        }
    }

    public function testClassificationStoreUsesItsOwnLanguageRule(): void
    {
        $class = new ClassDefinition();
        $class->setFieldDefinitions(['store' => new Classificationstore()]);
        $this->element = $this->makeEmpty(Concrete::class, ['getClass' => $class]);
        $service = $this->createService(static function (): void {
            throw new ValidationException('Validation failed');
        });

        try {
            $service->update(ElementTypes::TYPE_DATA_OBJECT, self::ELEMENT_ID, []);
            $this->fail('A FieldValidationFailedException is expected');
        } catch (FieldValidationFailedException $e) {
            $this->assertSame(['default', 'de'], $e->getViewableLanguages());
        }
    }

    public function testValidationFailureOfAnAssetHasNoLanguageRestriction(): void
    {
        $service = $this->createService(static function (): void {
            throw new ValidationException('Validation failed');
        });

        try {
            $service->update(ElementTypes::TYPE_ASSET, self::ELEMENT_ID, []);
            $this->fail('A FieldValidationFailedException is expected');
        } catch (FieldValidationFailedException $e) {
            $this->assertNull($e->getViewableLanguages());
        }
    }

    /**
     * An auto-save must not write the owners of a reverse relation; an explicit save (also Save draft) does.
     *
     * @dataProvider remoteChangeTasksProvider
     */
    public function testUpdateAppliesRemoteChangesOnlyForExplicitSaves(?string $task, bool $expectedApplied): void
    {
        $applied = null;
        $objectDataService = $this->makeEmpty(DataObjectDataService::class, [
            'updateEditableData' => static function (
                Concrete $element,
                array $editableData,
                UserInterface $user,
                bool $applyRemoteChanges = true
            ) use (&$applied): void {
                $applied = $applyRemoteChanges;
            },
        ]);
        $service = $this->createService(static fn () => null, $objectDataService, $this->makeEmpty(Concrete::class));

        $data = ['editableData' => ['owners' => [['id' => 7]]]];
        if ($task !== null) {
            $data['task'] = $task;
        }
        $service->update(ElementTypes::TYPE_OBJECT, self::ELEMENT_ID, $data);

        $this->assertSame($expectedApplied, $applied);
    }

    /**
     * The owners of a reverse relation are written once the updated object is saved: a refused save drops them,
     * so saving the same instance later does not write what the refused update planned.
     */
    public function testRefusedUpdateDropsTheOwnerWritesItPlanned(): void
    {
        $ownerWriteQueue = new OwnerWriteQueue();
        $written = 0;
        $objectDataService = $this->makeEmpty(DataObjectDataService::class, [
            'updateEditableData' => static function (Concrete $element) use ($ownerWriteQueue, &$written): void {
                $ownerWriteQueue->defer($element, static function () use (&$written): void {
                    $written++;
                });
            },
        ]);
        $object = $this->makeEmpty(Concrete::class, ['getClass' => new ClassDefinition()]);
        $service = $this->createService(
            static function (): void {
                throw new ValidationException('Empty mandatory field [ code ]');
            },
            $objectDataService,
            $object,
            ownerWriteQueue: $ownerWriteQueue
        );

        try {
            $service->update(
                ElementTypes::TYPE_OBJECT,
                self::ELEMENT_ID,
                ['editableData' => ['owners' => [['id' => 7]]]]
            );
            $this->fail('A FieldValidationFailedException is expected');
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

    private function createService(
        callable $onSave,
        ?DataObjectDataService $objectDataService = null,
        ?object $element = null,
        ?SecurityServiceInterface $securityService = null,
        ?OwnerWriteQueue $ownerWriteQueue = null
    ): UpdateService {
        $element ??= $this->element;

        return new UpdateService(
            adapterLoader: $this->makeEmpty(AdapterLoaderInterface::class, [
                'loadAdapters' => [],
            ]),
            objectDataService: $objectDataService ?? $this->makeEmpty(DataObjectDataService::class),
            documentDataService: $this->makeEmpty(DocumentDataService::class),
            securityService: $securityService ?? $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->makeEmpty(UserInterface::class),
            ]),
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => $element,
            ]),
            indexService: $this->makeEmpty(ElementIndexServiceInterface::class),
            elementSaveService: $this->makeEmpty(ElementSaveServiceInterface::class, [
                'save' => $onSave,
            ]),
            coauthorService: new CoauthorService($this->coauthorContext, $this->mcpCallContext),
            languageService: $this->makeEmpty(LanguageServiceInterface::class, [
                'getUserAllowedLanguagesWithLanguageIndependentValue' => static function ($o, $u, string $permission): array {
                    self::assertSame(ElementPermissions::LANGUAGE_VIEW_PERMISSIONS, $permission);

                    return ['default', 'de'];
                },
                'getUserAllowedLanguages' => static function ($object, $user, string $permission): array {
                    self::assertSame(ElementPermissions::LANGUAGE_VIEW_PERMISSIONS, $permission);

                    return ['de'];
                },
            ]),
            placementPermissionService: $this->makeEmpty(ElementPlacementPermissionServiceInterface::class),
            ownerWriteQueue: $ownerWriteQueue ?? new OwnerWriteQueue(),
        );
    }

    /**
     * @dataProvider elementProvider
     */
    public function testRenameWithoutRenamePermissionIsDeniedBeforeAnyWrite(string $class, string $type): void
    {
        $element = $this->elementMock($class, 2, 1, 'old');
        $this->resolve([2 => $element]);
        $this->denyPermissions([ElementPermissions::RENAME_PERMISSION]);
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update($type, 2, ['key' => 'new']);
    }

    /**
     * @dataProvider elementProvider
     */
    public function testMoveWithoutCreatePermissionOnNewParentIsDenied(string $class, string $type): void
    {
        $element = $this->elementMock($class, 2, 1, 'old');
        $target = $this->elementMock($class, 5, 1, 'target');
        $this->resolve([2 => $element, 5 => $target]);
        $this->denyPermissions([ElementPermissions::CREATE_PERMISSION]);
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update($type, 2, ['parentId' => 5]);
    }

    public static function elementProvider(): array
    {
        return [
            'asset' => [Asset::class, ElementTypes::TYPE_ASSET],
            'document' => [Page::class, ElementTypes::TYPE_DOCUMENT],
            'data object' => [Concrete::class, ElementTypes::TYPE_DATA_OBJECT],
            'data object folder' => [DataObjectFolder::class, ElementTypes::TYPE_DATA_OBJECT],
        ];
    }

    /**
     * @dataProvider deniedFolderPermissionProvider
     */
    public function testDataObjectFolderUpdateNeedsViewAndSavePermission(string $denied, ?string $task): void
    {
        $folder = $this->elementMock(DataObjectFolder::class, 2, 1, 'old');
        $this->resolve([2 => $folder]);
        $this->denyPermissions([$denied]);
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('data-object', 2, $task === null ? [] : ['task' => $task]);
    }

    public static function deniedFolderPermissionProvider(): array
    {
        return [
            'no view' => [ElementPermissions::VIEW_PERMISSION, null],
            'no save' => [ElementPermissions::SAVE_PERMISSION, null],
            'publish task does not skip the save check' => [ElementPermissions::SAVE_PERMISSION, 'publish'],
        ];
    }

    /**
     * @dataProvider folderWriteFieldProvider
     */
    public function testDataObjectFolderWriteFieldsNeedSavePermission(array $data): void
    {
        $folder = $this->elementMock(DataObjectFolder::class, 2, 1, 'old');
        $this->resolve([2 => $folder]);
        $this->denyPermissions([ElementPermissions::SAVE_PERMISSION]);
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('data-object', 2, $data);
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

    /**
     * @dataProvider documentKeyChangeTaskProvider
     */
    public function testDocumentKeyChangeNeedsRenameWithEveryTask(?string $task): void
    {
        $document = $this->documentMock(2, 1);
        $this->resolve([2 => $document]);
        $this->denyPermissions([ElementPermissions::RENAME_PERMISSION]);
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('document', 2, ['key' => 'new-name', 'task' => $task]);
    }

    public static function documentKeyChangeTaskProvider(): array
    {
        return [
            'save' => ['save'],
            'publish' => ['publish'],
        ];
    }

    public function testDataObjectFolderWithViewAndSaveIsPersisted(): void
    {
        $folder = $this->elementMock(DataObjectFolder::class, 2, 1, 'old');
        $this->resolve([2 => $folder]);
        $this->denyPermissions([ElementPermissions::RENAME_PERMISSION, ElementPermissions::CREATE_PERMISSION]);
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('data-object', 2, ['key' => 'old', 'parentId' => 1, 'task' => 'save']);
    }

    public function testKeyAndParentAreComparedWithTheStoredElementNotTheDraft(): void
    {
        // Version is final and its constructor needs the booted container.
        $version = (new ReflectionClass(Version::class))->newInstanceWithoutConstructor();
        $version->setData($this->elementMock(Page::class, 2, 1, 'draft-key'));
        // getLatestVersion() is served by the DAO through __call(), so a mock cannot configure it.
        $stored = new class() extends Page {
            public ?Version $latestVersion = null;

            public function getLatestVersion(?int $userId = null): ?Version
            {
                return $this->latestVersion;
            }
        };
        $stored->setId(2)->setParentId(1)->setKey('old');
        $stored->latestVersion = $version;
        $this->resolve([2 => $stored]);
        $this->denyPermissions([ElementPermissions::RENAME_PERMISSION]);
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('document', 2, ['key' => 'draft-key', 'useDraftData' => true]);
    }

    public function testDocumentUpdateWithoutSavePermissionIsDenied(): void
    {
        $document = $this->documentMock(2, 1);
        $this->resolve([2 => $document]);
        $this->securityService->method('hasElementPermission')
            ->willThrowException(new ForbiddenException('denied'));

        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->documentDataService->expects($this->never())->method('updateDocumentData');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('document', 2, ['key' => 'document-2']);
    }

    public function testDocumentUpdateWithSavePermissionIsPersisted(): void
    {
        $document = $this->documentMock(2, 1);
        $this->resolve([2 => $document]);
        $this->securityService->expects($this->atLeastOnce())->method('hasElementPermission')
            ->with($document, $this->user, 'save');
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('document', 2, ['key' => 'document-2', 'task' => 'save']);
    }

    public function testDocumentPublishDoesNotRequireSaveInUpdateService(): void
    {
        $document = $this->documentMock(2, 1);
        $this->resolve([2 => $document]);
        $this->securityService->expects($this->never())->method('hasElementPermission');
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('document', 2, ['task' => 'publish']);
    }

    public function testDocumentMoveRequiresCreatePermissionOnDestination(): void
    {
        $document = $this->documentMock(2, 1);
        $target = $this->documentMock(5, 1);
        $this->resolve([2 => $document, 5 => $target]);
        $createCheckedOn = [];
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(
                static function (ElementInterface $element, $user, string $permission) use ($target, &$createCheckedOn): void {
                    if ($permission === 'create') {
                        $createCheckedOn[] = $element;
                        if ($element === $target) {
                            throw new ForbiddenException('denied');
                        }
                    }
                }
            );

        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        try {
            $this->service->update('document', 2, ['parentId' => 5, 'task' => 'save']);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertSame([$target], $createCheckedOn);
        }
    }

    public function testDocumentWithUnchangedParentNeedsNoCreatePermission(): void
    {
        $document = $this->documentMock(2, 1);
        $this->resolve([2 => $document]);
        $permissions = [];
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(static function ($element, $user, string $permission) use (&$permissions): void {
                $permissions[] = $permission;
            });
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('document', 2, ['parentId' => 1, 'task' => 'save']);

        $this->assertContains('save', $permissions);
        $this->assertNotContains('create', $permissions);
    }

    public function testDocumentWithNullParentNeedsNoDestinationLookupOrCreatePermission(): void
    {
        $document = $this->documentMock(2, 1);
        $this->resolve([2 => $document]);
        $permissions = [];
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(static function ($element, $user, string $permission) use (&$permissions): void {
                $permissions[] = $permission;
            });
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('document', 2, ['parentId' => null, 'task' => 'save']);

        $this->assertContains('save', $permissions);
        $this->assertNotContains('create', $permissions);
    }

    public function testConcreteStillRequiresSavePermission(): void
    {
        $object = $this->createMock(Concrete::class);
        $this->resolve([3 => $object]);
        $this->securityService->expects($this->once())->method('hasElementPermission')
            ->with($object, $this->user, 'save');
        $this->adapterLoader->method('loadAdapters')->willReturn([]);

        $this->service->update('data-object', 3, ['task' => 'save']);
    }

    public function testAssetStillRequiresPublishPermission(): void
    {
        $asset = $this->createMock(Asset::class);
        $this->resolve([4 => $asset]);
        $this->securityService->expects($this->once())->method('hasElementPermission')
            ->with($asset, $this->user, 'publish');
        $this->adapterLoader->method('loadAdapters')->willReturn([]);

        $this->service->update('asset', 4, []);
    }

    /**
     * @dataProvider changedPublishedSettingProvider
     */
    public function testPublishedSettingNeedsThePublishOrUnpublishPermission(bool $published, string $permission): void
    {
        $document = $this->documentMock(2, 1);
        $document->method('isPublished')->willReturn(!$published);
        $document->expects($this->never())->method('setPublished');
        $this->resolve([2 => $document]);
        $this->denyPermissions([$permission]);
        $this->documentDataService->expects($this->never())->method('updateDocumentData');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update('document', 2, ['settingsData' => ['published' => $published]]);
    }

    /**
     * @dataProvider changedPublishedSettingProvider
     */
    public function testPublishedSettingIsAppliedWithThePermission(bool $published): void
    {
        $document = $this->documentMock(2, 1);
        $document->method('isPublished')->willReturn(!$published);
        $document->expects($this->once())->method('setPublished')->with($published);
        $this->resolve([2 => $document]);
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('document', 2, ['settingsData' => ['published' => $published]]);
    }

    public static function changedPublishedSettingProvider(): array
    {
        return [
            'publish' => [true, ElementPermissions::PUBLISH_PERMISSION],
            'unpublish' => [false, ElementPermissions::UNPUBLISH_PERMISSION],
        ];
    }

    /**
     * @dataProvider unchangedPublishedSettingProvider
     */
    public function testUnchangedOrUnsetPublishedSettingNeedsNoPublishPermission(array $settings): void
    {
        $document = $this->documentMock(2, 1);
        $document->method('isPublished')->willReturn(true);
        $document->expects($this->never())->method('setPublished');
        $this->resolve([2 => $document]);
        $this->denyPermissions([
            ElementPermissions::PUBLISH_PERMISSION,
            ElementPermissions::UNPUBLISH_PERMISSION,
        ]);
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('document', 2, ['settingsData' => $settings]);
    }

    public static function unchangedPublishedSettingProvider(): array
    {
        return [
            'unchanged' => [['published' => true]],
            'not sent' => [['title' => 'x']],
            'null' => [['published' => null]],
            'not a boolean' => [['published' => 0]],
        ];
    }

    /**
     * @dataProvider propertiesWithoutPermissionProvider
     */
    public function testPropertiesUpdateWithoutPropertiesPermissionIsDenied(string $class, array $data): void
    {
        $element = $this->createMock($class);
        $this->resolve([5 => $element]);
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(static function ($element, $user, string $permission): void {
                if ($permission === self::PROPERTIES) {
                    throw new ForbiddenException('denied');
                }
            });

        $this->documentDataService->expects($this->never())->method('updateDocumentData');
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);

        $this->service->update('element', 5, $data);
    }

    public static function propertiesWithoutPermissionProvider(): array
    {
        $data = [self::PROPERTIES => [['key' => 'a', 'type' => 'text', 'data' => 'b', 'inheritable' => false]]];

        return [
            'asset' => [Asset::class, $data],
            'document' => [Page::class, $data],
            'document folder' => [DocumentFolder::class, $data],
            'data object' => [Concrete::class, $data],
            'data object folder' => [DataObjectFolder::class, $data],
            'publish task' => [Concrete::class, $data + ['task' => ElementSaveTasks::PUBLISH->value]],
            'empty list removes all properties' => [Asset::class, [self::PROPERTIES => []]],
            'null' => [Asset::class, [self::PROPERTIES => null]],
        ];
    }

    /**
     * @dataProvider checkedPermissionsProvider
     */
    public function testPropertiesPermissionIsOnlyCheckedForPropertiesUpdates(array $data, array $expected): void
    {
        $asset = $this->createMock(Asset::class);
        $this->resolve([4 => $asset]);
        $permissions = [];
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(static function ($element, $user, string $permission) use (&$permissions): void {
                $permissions[] = $permission;
            });
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('asset', 4, $data);

        $this->assertSame($expected, $permissions);
    }

    public static function checkedPermissionsProvider(): array
    {
        return [
            'with properties' => [[self::PROPERTIES => []], ['publish', self::PROPERTIES]],
            'without properties' => [[], ['publish']],
        ];
    }

    /**
     * A plain save writes the live element, so a change of its published state is refused up front,
     * whether it comes from the `published` field or from the draft the save is based on.
     *
     * @dataProvider refusedStateChanges
     */
    public function testRefusesAPublishedStateChangeBeforeAnythingIsWritten(
        bool $live,
        ?bool $draft,
        array $data,
        string $permission
    ): void {
        $element = $this->pageWithDraft($live, $draft);
        $this->resolve([6 => $element]);
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(function ($checkedOn, $user, string $checked) use ($element, $permission): void {
                $this->assertSame($this->user, $user);
                if ($checked === $permission) {
                    $this->assertSame($element, $checkedOn);

                    throw new ForbiddenException('denied');
                }
            });

        $this->documentDataService->expects($this->never())->method('updateDocumentData');
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);

        $this->service->update('document', 6, $data);
    }

    /**
     * @return array<string, array{0: bool, 1: ?bool, 2: array<string, mixed>, 3: string}>
     */
    public static function refusedStateChanges(): array
    {
        return [
            'publish by field' => [false, null, ['published' => true], 'publish'],
            'unpublish by field' => [true, null, ['published' => false], 'unpublish'],
            'unpublish by field, save task' => [true, null, ['published' => false, 'task' => 'save'], 'unpublish'],
            'unpublish by draft' => [true, false, ['useDraftData' => true], 'unpublish'],
            'unpublish by draft, save task' => [true, false, ['useDraftData' => true, 'task' => 'save'], 'unpublish'],
            'unpublish by draft and field' => [
                true, false, ['useDraftData' => true, 'published' => false], 'unpublish',
            ],
            'publish by field over a published draft' => [
                false, true, ['useDraftData' => true, 'published' => true], 'publish',
            ],
            'unpublish by field against the settings value' => [
                true, null, ['published' => false, 'settingsData' => ['published' => true]], 'unpublish',
            ],
            'unpublish by settings value over an unpublished draft' => [
                true, false, ['useDraftData' => true, 'settingsData' => ['published' => false]], 'unpublish',
            ],
            'unpublish by settings value, field null' => [
                true, null, ['published' => null, 'settingsData' => ['published' => false]], 'unpublish',
            ],
            'unpublish by settings value, task ignores the field' => [
                true, null, ['published' => true, 'task' => 'version', 'settingsData' => ['published' => false]],
                'unpublish',
            ],
        ];
    }

    public function testRefusesADataObjectStateChangeBeforeItsEditableDataIsWritten(): void
    {
        $object = $this->createMock(Concrete::class);
        $object->method('isPublished')->willReturn(true);
        $objectDataService = $this->createMock(DataObjectDataService::class);
        $objectDataService->expects($this->never())->method('updateEditableData');
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $this->user,
            'hasElementPermission' => static function ($element, $user, string $permission): void {
                if ($permission === 'unpublish') {
                    throw new ForbiddenException('denied');
                }
            },
        ]);
        $service = $this->createService(
            fn () => $this->fail('Nothing must be saved'),
            $objectDataService,
            $object,
            $securityService
        );

        $this->expectException(ForbiddenException::class);

        $service->update(ElementTypes::TYPE_OBJECT, self::ELEMENT_ID, [
            'published' => false,
            'editableData' => ['owners' => [['id' => 7]]],
        ]);
    }

    /**
     * @dataProvider unaffectedStates
     */
    public function testNeedsNoPublishingPermissionWithoutAStateChange(bool $live, ?bool $draft, array $data): void
    {
        $element = $this->pageWithDraft($live, $draft);
        $this->resolve([6 => $element]);
        $permissions = [];
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(static function ($element, $user, string $permission) use (&$permissions): void {
                $permissions[] = $permission;
            });
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('document', 6, $data);

        $this->assertNotContains('publish', $permissions);
        $this->assertNotContains('unpublish', $permissions);
    }

    /**
     * @return array<string, array{0: bool, 1: ?bool, 2: array<string, mixed>}>
     */
    public static function unaffectedStates(): array
    {
        return [
            'field missing' => [true, null, []],
            'field null' => [true, null, ['published' => null]],
            'current state, published' => [true, null, ['published' => true]],
            'current state, unpublished' => [false, null, ['published' => false]],
            'field keeps the live state over an unpublished draft' => [
                true, false, ['useDraftData' => true, 'published' => true],
            ],
            // the save service stores this as a version without the publish permission
            'published draft of an unpublished element' => [false, true, ['useDraftData' => true]],
            'version task ignores the field' => [true, null, ['published' => false, 'task' => 'version']],
            'autosave ignores the field' => [false, null, ['published' => true, 'task' => 'autoSave']],
            'publish task ignores the field' => [true, null, ['published' => false, 'task' => 'publish']],
            'unpublish task ignores the field' => [false, null, ['published' => true, 'task' => 'unpublish']],
            'version task of an unpublished draft' => [true, false, ['useDraftData' => true, 'task' => 'version']],
        ];
    }

    public function testSettingsValueKeepingTheLiveStateOverADraftNeedsNoUnpublishPermission(): void
    {
        $element = $this->pageWithDraft(true, false);
        $this->resolve([6 => $element]);
        $permissions = [];
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(static function ($element, $user, string $permission) use (&$permissions): void {
                $permissions[] = $permission;
            });
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('document', 6, ['useDraftData' => true, 'settingsData' => ['published' => true]]);

        $this->assertContains('publish', $permissions);
        $this->assertNotContains('unpublish', $permissions);
    }

    /**
     * @dataProvider overriddenSettingsValues
     */
    public function testIgnoresTheSettingsValueWhenTheFieldDecidesTheState(bool $live, array $data): void
    {
        $page = $this->pageWithDraft($live, null);
        $page->expects($this->never())->method('setPublished');
        $this->resolve([6 => $page]);
        $this->denyPermissions(['publish', 'unpublish']);
        $this->adapterLoader->method('loadAdapters')->willReturn([]);
        $this->saveService->expects($this->once())->method('save');

        $this->service->update('document', 6, $data);
    }

    /**
     * @return array<string, array{0: bool, 1: array<string, mixed>}>
     */
    public static function overriddenSettingsValues(): array
    {
        return [
            'published field' => [true, ['published' => true, 'settingsData' => ['published' => false]]],
            'unpublished field, save task' => [
                false, ['published' => false, 'task' => 'save', 'settingsData' => ['published' => true]],
            ],
        ];
    }

    private function pageWithDraft(bool $live, ?bool $draft): MockObject&Page
    {
        $page = $this->createMock(Page::class);
        $page->method('isPublished')->willReturn($live);
        if ($draft === null) {
            return $page;
        }

        $draftPage = $this->createMock(Page::class);
        $draftPage->method('isPublished')->willReturn($draft);
        // the constructor needs a booted kernel
        $version = (new ReflectionClass(Version::class))->newInstanceWithoutConstructor();
        $version->setData($draftPage);
        // getLatestVersion() is a DAO method, reached through the magic call
        $page->method('__call')->willReturn($version);

        return $page;
    }

    /**
     * The publish tasks skip the `save` check and unlocking a subtree writes at once, so the settings permission is
     * checked before any adapter runs.
     *
     * @dataProvider deniedTreeSettingProvider
     */
    public function testTreeSettingWithoutSettingsPermissionIsDeniedBeforeAnyWrite(
        string $class,
        string $type,
        array $data
    ): void {
        $element = $this->elementMock($class, 2, 1, 'old');
        $this->resolve([2 => $element]);
        $this->denyPermissions([ElementPermissions::SETTINGS_PERMISSION]);
        $this->adapterLoader->expects($this->never())->method('loadAdapters');
        $this->saveService->expects($this->never())->method('save');

        $this->expectException(ForbiddenException::class);
        $this->service->update($type, 2, $data);
    }

    public static function deniedTreeSettingProvider(): array
    {
        return [
            'data object: lock' => [Concrete::class, ElementTypes::TYPE_OBJECT, ['locked' => 'self']],
            'data object: unlock the subtree with a publish task' => [
                Concrete::class,
                ElementTypes::TYPE_OBJECT,
                ['task' => 'publish', 'locked' => 'unlockPropagate'],
            ],
            'data object: children sort' => [
                Concrete::class,
                ElementTypes::TYPE_OBJECT,
                ['childrenSortBy' => 'key'],
            ],
            'data object folder: children sort' => [
                DataObjectFolder::class,
                ElementTypes::TYPE_OBJECT,
                ['childrenSortBy' => 'index', 'childrenSortOrder' => 'DESC'],
            ],
            'document: lock' => [Page::class, ElementTypes::TYPE_DOCUMENT, ['locked' => 'propagate']],
            'document: position' => [Page::class, ElementTypes::TYPE_DOCUMENT, ['index' => 2]],
            'asset: lock' => [Asset::class, ElementTypes::TYPE_ASSET, ['locked' => 'self']],
            'asset: unlock the subtree' => [Asset::class, ElementTypes::TYPE_ASSET, ['locked' => 'unlockPropagate']],
        ];
    }

    private function documentMock(int $id, int $parentId): MockObject&Page
    {
        return $this->elementMock(Page::class, $id, $parentId, 'document-' . $id);
    }

    /**
     * @template T of ElementInterface
     *
     * @param class-string<T> $class
     *
     * @return MockObject&T
     */
    private function elementMock(string $class, int $id, int $parentId, string $key): MockObject
    {
        $element = $this->createMock($class);
        $element->method('getId')->willReturn($id);
        $element->method('getParentId')->willReturn($parentId);
        $element->method('getKey')->willReturn($key);

        return $element;
    }

    private function denyPermissions(array $denied): void
    {
        $deny = static function (string $permission) use ($denied): void {
            if (in_array($permission, $denied, true)) {
                throw new ForbiddenException('denied');
            }
        };
        $this->securityService->method('hasElementPermission')
            ->willReturnCallback(static fn ($element, $user, string $permission) => $deny($permission));
        $this->securityService->method('hasElementPermissions')
            ->willReturnCallback(static function ($element, $user, array $permissions) use ($deny): void {
                array_map($deny, $permissions);
            });
    }

    private function resolve(array $elements): void
    {
        $this->serviceResolver->method('getElementById')
            ->willReturnCallback(static fn (string $type, int $id) => $elements[$id] ?? null);
    }
}
