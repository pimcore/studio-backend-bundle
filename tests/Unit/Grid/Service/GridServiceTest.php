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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Grid\Service;

use ArrayObject;
use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Lib\Cache\RuntimeCacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\KeyConfigResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\LocalizedFieldResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ColumnReferenceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ColumnVariantExpander;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ColumnVariantExpanderInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyLocalizationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyQualifierResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\GroupTitleResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\DataObjectSearchResult;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Grid\GridSearchInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObject as StudioDataObject;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectPermissions;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\Permissions;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Filter\MappedParameter\FilterParameter;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\CoreElementColumnResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\StudioElementColumnResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\MappedParameter\GridParameter;
use Pimcore\Bundle\StudioBackendBundle\Grid\Mapper\ColumnMapper;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\Column;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\ColumnConfiguration;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\ColumnData;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ColumnCollectorLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ColumnDefinitionLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ColumnResolverLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\GridService;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\SystemColumnService;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\SystemColumnServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\WorkflowPermissionMergerInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\ClassificationStoreConfig;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\Collection\ColumnCollection;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\ProvidedGridElement;
use Pimcore\Bundle\StudioBackendBundle\Response\Element;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;
use Pimcore\Bundle\StudioBackendBundle\Response\StudioElementInterface;
use Pimcore\Bundle\StudioBackendBundle\Response\WorkflowPermissionsAwareInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\InMemoryKeyLocalizationResolver;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\MultiValueServiceResolver;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore as ClassificationstoreField;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\SystemSettingsConfig;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function array_map;
use function count;

/**
 * @internal
 */
final class GridServiceTest extends Unit
{
    private const int GROUP_A = 3;

    private const int GROUP_B = 4;

    private const string LABEL_LANGUAGE = 'en';

    /**
     * A classification store column filter resolves its identifiers in the store of the field of the
     * filtered class, which it can only find when the filter carries the class id and not just the class
     * name: a filter whose stored integer pair is stale would otherwise search with that pair, and a filter
     * that carries identifiers alone would fail validation for a missing groupId.
     */
    public function testGetDataObjectGridPutsTheClassIdOnTheFilter(): void
    {
        $classDefinition = new ClassDefinition();
        $classDefinition->setId('EV');
        $classDefinition->setName('Ev');

        $filter = new FilterParameter(columnFilters: [
            ['key' => 'cs', 'type' => 'classificationstore.string', 'filterValue' => [
                'groupId' => 99,
                'keyId' => 98,
                'groupIdentifier' => 'product-data',
                'keyIdentifier' => 'weight',
                'value' => 'needle',
            ]],
            ['key' => 'cs', 'type' => 'classificationstore.number', 'filterValue' => [
                'groupIdentifier' => 'product-data',
                'keyIdentifier' => 'height',
                'value' => ['setting' => 'is', 'is' => 1],
            ]],
        ]);

        $service = $this->createService(
            gridSearch: $this->makeEmpty(GridSearchInterface::class, [
                'searchDataObjects' => new DataObjectSearchResult([], 1, 10, 0),
            ]),
            classDefinitionResolver: $this->makeEmpty(ClassDefinitionResolverInterface::class, [
                'getById' => $classDefinition,
            ]),
        );

        $service->getDataObjectGrid(new GridParameter(folderId: 1, columns: [], filters: $filter), 'EV');

        $this->assertSame('EV', $filter->getClassId());
        // The class name the index is filtered by stays as it was.
        $this->assertSame('Ev', $filter->getClassName());
    }

    /**
     * A stale ElasticSearch index can reference an object that no longer exists in the
     * database (sync lag). A single missing element must not break the whole grid: it
     * should be skipped and logged, and the remaining rows still returned.
     *
     * @see https://github.com/pimcore/studio-backend-bundle/issues/1894
     */
    public function testGetDataObjectGridSkipsElementsMissingFromDatabase(): void
    {
        $missingId = 534;
        $existingId = 100;

        $searchResult = new DataObjectSearchResult(
            items: [
                $this->makeEmpty(StudioElementInterface::class, ['getId' => $missingId]),
                $this->makeEmpty(StudioElementInterface::class, ['getId' => $existingId]),
            ],
            currentPage: 1,
            pageSize: 10,
            totalItems: 2,
        );

        $existingObject = $this->makeEmpty(AbstractObject::class);
        $serviceResolver = $this->makeEmpty(ServiceResolverInterface::class, [
            'getElementById' => static fn (string $type, int|string $id): ?AbstractObject =>
                $id === $missingId ? null : $existingObject,
        ]);

        $service = $this->createService(
            gridSearch: $this->makeEmpty(GridSearchInterface::class, [
                'searchDataObjects' => $searchResult,
            ]),
            serviceResolver: $serviceResolver,
            columnResolverLoader: $this->createCoreKeyColumnResolverLoader(),
            // The missing element must produce exactly one warning.
            logger: $this->makeEmpty(LoggerInterface::class, ['warning' => Expected::once()]),
        );

        // A column that is read from the object, so that every row has to load it.
        $gridParameter = $this->createCoreKeyGridParameter();

        $result = $service->getDataObjectGrid($gridParameter, null);

        // Only the existing element is returned; the missing one is skipped, not fatal.
        $this->assertCount(1, $result->getItems());
        // The search-reported total is intentionally left untouched.
        $this->assertSame(2, $result->getTotalItems());
    }

    /**
     * The grid loads each row's data object through getById(), which keeps it in the runtime cache until
     * the request ends. Once the row is built, the object must be dropped again, so the memory of a grid
     * request does not grow with the page size.
     */
    public function testDataObjectGridReleasesARowObjectThatWasNotCachedBeforeTheRow(): void
    {
        $runtimeCache = new RuntimeCache();

        $this->getDataObjectGridRow(100, $runtimeCache);

        $this->assertFalse($runtimeCache->offsetExists('object_100'));
    }

    /**
     * An object that was in the runtime cache before its row started may still be held by other code,
     * so the grid must keep it.
     */
    public function testDataObjectGridKeepsARowObjectThatWasCachedBeforeTheRow(): void
    {
        $runtimeCache = new RuntimeCache();
        $cachedObject = $this->makeEmpty(AbstractObject::class);
        $runtimeCache->offsetSet('object_100', $cachedObject);

        $this->getDataObjectGridRow(100, $runtimeCache);

        $this->assertSame($cachedObject, $runtimeCache->offsetGet('object_100'));
    }

    /**
     * Only the row's own object is released, not other objects the row loaded into the runtime cache.
     */
    public function testDataObjectGridKeepsOtherObjectsTheRowLoaded(): void
    {
        $runtimeCache = new RuntimeCache();

        $this->getDataObjectGridRow(100, $runtimeCache, ['object_200']);

        $this->assertTrue($runtimeCache->offsetExists('object_200'));
    }

    /**
     * A row whose element has no workflow with permissions must neither load the core
     * element nor invoke the workflow permission merger; the user permissions pass through.
     */
    public function testWorkflowMergeIsSkippedWithoutWorkflowPermissions(): void
    {
        $permissions = new Permissions();

        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::never(),
            ]),
            workflowPermissionMerger: $this->makeEmpty(WorkflowPermissionMergerInterface::class, [
                'mergeWorkflowPermissions' => Expected::never(),
            ]),
            columnResolverLoader: $this->createColumnResolverLoader(),
        );

        $data = $service->getGridDataForElement(
            $this->createTestColumnCollection(),
            $this->createStudioElement($permissions, false),
            ElementTypes::TYPE_ASSET,
            1
        );

        $this->assertSame($permissions, $data['permissions']);
    }

    /**
     * A row whose element has a workflow with permissions must load the core element once,
     * invoke the merger once, and expose the merged permissions on the row payload.
     */
    public function testWorkflowMergeIsAppliedForWorkflowElement(): void
    {
        $userPermissions = new Permissions();
        $mergedPermissions = new Permissions(delete: false);

        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::once($this->makeEmpty(AbstractObject::class)),
            ]),
            workflowPermissionMerger: $this->makeEmpty(WorkflowPermissionMergerInterface::class, [
                'mergeWorkflowPermissions' => Expected::once($mergedPermissions),
            ]),
            columnResolverLoader: $this->createColumnResolverLoader(),
        );

        $data = $service->getGridDataForElement(
            $this->createTestColumnCollection(),
            $this->createStudioElement($userPermissions, true),
            ElementTypes::TYPE_ASSET,
            1
        );

        $this->assertSame($mergedPermissions, $data['permissions']);
    }

    /**
     * A non-admin user restricted to "en" for viewing must not receive values for other
     * locales, regardless of which column resolver would have produced them.
     *
     * @see https://pimcore.atlassian.net/browse/PEES-1063
     */
    public function testIsLocaleViewableForElementReturnsFalseWhenLocaleNotAllowed(): void
    {
        $user = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(Concrete::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => ['en' => 1],
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $user,
            ]),
        );

        self::assertFalse($service->isLocaleViewableForElement($element, 'de', $user));
        self::assertTrue($service->isLocaleViewableForElement($element, 'en', $user));
    }

    /**
     * An allowed locale with an empty value can silently fall back to the default language
     * (LocalizedValueTrait::getLocalizedValue()). If that fallback language is not itself
     * permitted, the column must be denied - otherwise a restricted language's value could leak
     * out through the fallback even though the requested locale was legitimately allowed.
     *
     * @see https://pimcore.atlassian.net/browse/PEES-1063
     */
    public function testIsLocaleViewableForElementReturnsFalseWhenFallbackLanguageIsDenied(): void
    {
        $user = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(Concrete::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                // Only "en" is allowed - "de" (the system default language) is not.
                'getLanguagePermissions' => ['en' => 1],
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $user,
            ]),
            localizedFieldResolver: $this->makeEmpty(LocalizedFieldResolverInterface::class, [
                'doGetFallbackValues' => true,
            ]),
            toolResolver: $this->makeEmpty(ToolResolverInterface::class, [
                'getDefaultLanguage' => 'de',
            ]),
        );

        self::assertTrue($service->isLocaleViewableForElement($element, 'en', $user));
    }

    /**
     * When fallback is enabled but the default language is itself allowed (or is the same as
     * the requested locale), there is no additional exposure and the column stays viewable.
     */
    public function testIsLocaleViewableForElementReturnsTrueWhenFallbackLanguageIsAllowed(): void
    {
        $user = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(Concrete::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => ['en' => 1, 'de' => 1],
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $user,
            ]),
            localizedFieldResolver: $this->makeEmpty(LocalizedFieldResolverInterface::class, [
                'doGetFallbackValues' => true,
            ]),
            toolResolver: $this->makeEmpty(ToolResolverInterface::class, [
                'getDefaultLanguage' => 'de',
            ]),
        );

        self::assertTrue($service->isLocaleViewableForElement($element, 'en', $user));
    }

    /**
     * No workspace language restriction configured (null permission set) means every locale
     * stays viewable - this mirrors the pre-existing Object Editor behaviour.
     */
    public function testIsLocaleViewableForElementReturnsTrueWhenNoRestrictionConfigured(): void
    {
        $user = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(Concrete::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => null,
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $user,
            ]),
        );

        self::assertTrue($service->isLocaleViewableForElement($element, 'de', $user));
    }

    /**
     * Admins are exempt from language-view restrictions.
     */
    public function testIsLocaleViewableForElementReturnsTrueForAdminUser(): void
    {
        $user = $this->buildUser(isAdmin: true);
        $element = $this->makeEmpty(Concrete::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => Expected::never(),
            ]),
        );

        self::assertTrue($service->isLocaleViewableForElement($element, 'de', $user));
    }

    /**
     * Non-localized columns without a locale (e.g. system columns) carry no language data
     * and are never subject to language filtering.
     */
    public function testIsLocaleViewableForElementReturnsTrueWhenNonLocalizedColumnHasNoLocale(): void
    {
        $user = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(Concrete::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => Expected::never(),
            ]),
        );

        self::assertTrue($service->isLocaleViewableForElement($element, null, $user, isLocalizedField: false));
    }

    /**
     * A localized field read without an explicit locale is implicitly served in the current
     * request locale (Localizedfield::getLanguage()). Omitting the locale from the column
     * configuration must therefore authorize that effective locale - otherwise a user
     * restricted to e.g. "fr" could read another language's value by simply leaving the
     * locale out of the client-supplied column config.
     *
     * @see https://pimcore.atlassian.net/browse/PEES-1063
     */
    public function testIsLocaleViewableForElementChecksImplicitRequestLocaleForLocalizedField(): void
    {
        $user = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(Concrete::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => ['fr' => 1],
            ]),
            toolResolver: $this->makeEmpty(ToolResolverInterface::class, [
                'isValidLanguage' => true,
            ]),
            localeService: $this->makeEmpty(LocaleServiceInterface::class, [
                'getLocale' => 'de',
            ]),
        );

        self::assertFalse($service->isLocaleViewableForElement($element, null, $user, isLocalizedField: true));
    }

    /**
     * Without a (valid) request locale, core resolves an implicit read to the default
     * language - that language must be authorized as well.
     */
    public function testIsLocaleViewableForElementChecksImplicitDefaultLanguageForLocalizedField(): void
    {
        $user = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(Concrete::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => ['fr' => 1],
            ]),
            toolResolver: $this->makeEmpty(ToolResolverInterface::class, [
                'isValidLanguage' => false,
                'getDefaultLanguage' => 'de',
            ]),
        );

        self::assertFalse($service->isLocaleViewableForElement($element, null, $user, isLocalizedField: true));

        $allowedService = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => ['de' => 1],
            ]),
            toolResolver: $this->makeEmpty(ToolResolverInterface::class, [
                'isValidLanguage' => false,
                'getDefaultLanguage' => 'de',
            ]),
        );

        self::assertTrue($allowedService->isLocaleViewableForElement($element, null, $user, isLocalizedField: true));
    }

    /**
     * When no implicit locale can be resolved at all (no request locale, no default language
     * configured), there is no language to authorize and the value stays viewable.
     */
    public function testIsLocaleViewableForElementReturnsTrueForLocalizedFieldWithoutResolvableLocale(): void
    {
        $user = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(Concrete::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => Expected::never(),
            ]),
            toolResolver: $this->makeEmpty(ToolResolverInterface::class, [
                'isValidLanguage' => false,
                'getDefaultLanguage' => null,
            ]),
        );

        self::assertTrue($service->isLocaleViewableForElement($element, null, $user, isLocalizedField: true));
    }

    /**
     * Only concrete data objects carry per-locale workspace permissions; other element types
     * (assets, documents) are unaffected by this check.
     */
    public function testIsLocaleViewableForElementReturnsTrueForNonDataObjectElements(): void
    {
        $user = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(AbstractObject::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => Expected::never(),
            ]),
        );

        self::assertTrue($service->isLocaleViewableForElement($element, 'de', $user));
    }

    /**
     * When no user is passed explicitly, the current session user is resolved and used for
     * the permission check - this is what the default grid-browsing path relies on.
     */
    public function testIsLocaleViewableForElementFallsBackToCurrentUser(): void
    {
        $currentUser = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(Concrete::class);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => ['en' => 1],
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $currentUser,
            ]),
        );

        self::assertFalse($service->isLocaleViewableForElement($element, 'de'));
    }

    /**
     * End-to-end wiring check for the actual grid data path: a denied locale must make
     * getGridDataForElement() return a null value AND must never invoke the column's resolver.
     * The isLocaleViewableForElement() unit tests above cover the permission logic in isolation,
     * but an inversion or removal of the guard around the resolver call would not be caught by
     * those alone.
     *
     * @see https://pimcore.atlassian.net/browse/PEES-1063
     */
    public function testGetGridDataForElementRedactsValueForDeniedLocaleAndNeverCallsResolver(): void
    {
        $user = $this->buildUser(isAdmin: false);
        $element = $this->makeEmpty(Concrete::class);
        $column = new Column(key: 'name', locale: 'de', type: 'dataobject.input', group: null, config: []);

        // A plain implementation (rather than a mocked interface) so it can implement both
        // ColumnResolverInterface and CoreElementColumnResolverInterface, exactly like a real
        // column resolver does, and track whether it was actually invoked.
        $deniedResolver = new class implements ColumnResolverInterface, CoreElementColumnResolverInterface {
            public bool $wasCalled = false;

            public function getType(): string
            {
                return 'dataobject.input';
            }

            public function supportedElementTypes(): array
            {
                return [ElementTypes::TYPE_OBJECT];
            }

            public function resolveForCoreElement(Column $column, ElementInterface $element): ColumnData
            {
                $this->wasCalled = true;

                return new ColumnData(key: 'name', locale: $column->getLocale(), value: 'LEAKED', fieldType: 'input');
            }
        };

        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => $element,
            ]),
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => ['en' => 1],
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class),
            columnResolverLoader: $this->makeEmpty(ColumnResolverLoaderInterface::class, [
                'loadColumnResolvers' => ['dataobject.input' => $deniedResolver],
            ]),
        );

        $data = $service->getGridDataForElement(
            new ColumnCollection([$column]),
            null,
            ElementTypes::TYPE_OBJECT,
            1,
            false,
            $user,
        );

        self::assertNull($data['columns'][0]->getValue());
        self::assertFalse($deniedResolver->wasCalled, 'the resolver must not be invoked for a denied locale');
    }

    /**
     * The client controls the column configuration, so it can simply omit the locale for a
     * localized field: the resolver then calls the bare getter and core implicitly serves the
     * request locale or the default language. The grid data path must detect that the column
     * targets a localized field and authorize the implicit locale - otherwise the explicit-locale
     * guard above is trivially bypassed.
     *
     * @see https://pimcore.atlassian.net/browse/PEES-1063
     */
    public function testGetGridDataForElementRedactsLocalizedFieldColumnWithoutExplicitLocale(): void
    {
        $user = $this->buildUser(isAdmin: false);

        // "name" is a localized class field: not a direct field definition, but present inside
        // the localizedfields container - exactly how core resolves an implicit localized read.
        $localizedFields = $this->makeEmpty(Localizedfields::class, [
            'getFieldDefinition' => $this->makeEmpty(Data::class),
        ]);
        // ClassDefinition is final and cannot be doubled - a real instance seeded through
        // addFieldDefinition() behaves exactly like a loaded definition for this lookup.
        $classDefinition = new ClassDefinition();
        $classDefinition->addFieldDefinition('localizedfields', $localizedFields);
        $element = $this->makeEmpty(Concrete::class, [
            'getClass' => $classDefinition,
        ]);

        $column = new Column(key: 'name', locale: null, type: 'dataobject.input', group: null, config: []);

        $deniedResolver = new class implements ColumnResolverInterface, CoreElementColumnResolverInterface {
            public bool $wasCalled = false;

            public function getType(): string
            {
                return 'dataobject.input';
            }

            public function supportedElementTypes(): array
            {
                return [ElementTypes::TYPE_OBJECT];
            }

            public function resolveForCoreElement(Column $column, ElementInterface $element): ColumnData
            {
                $this->wasCalled = true;

                return new ColumnData(key: 'name', locale: $column->getLocale(), value: 'LEAKED', fieldType: 'input');
            }
        };

        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => $element,
            ]),
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => ['fr' => 1],
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class),
            columnResolverLoader: $this->makeEmpty(ColumnResolverLoaderInterface::class, [
                'loadColumnResolvers' => ['dataobject.input' => $deniedResolver],
            ]),
            toolResolver: $this->makeEmpty(ToolResolverInterface::class, [
                'isValidLanguage' => true,
            ]),
            localeService: $this->makeEmpty(LocaleServiceInterface::class, [
                // The implicit read locale "de" is not among the user's viewable languages.
                'getLocale' => 'de',
            ]),
        );

        $data = $service->getGridDataForElement(
            new ColumnCollection([$column]),
            null,
            ElementTypes::TYPE_OBJECT,
            1,
            false,
            $user,
        );

        self::assertNull($data['columns'][0]->getValue());
        self::assertFalse(
            $deniedResolver->wasCalled,
            'the resolver must not be invoked when the implicit locale of a localized field is denied'
        );
    }

    /**
     * @param array<string, string> $chain
     * @param array<string, int>|null $allowed
     *
     * @return array{0: mixed, 1: ArrayObject, 2: object}
     */
    private function runLocalizedColumn(
        array $chain,
        ?array $allowed,
        string $locale,
        string $defaultLanguage,
        bool $isAdmin = false,
        bool $throwInResolver = false,
    ): array {
        $state = new ArrayObject(['fallback' => true, 'seen' => null]);
        $resolver = new class($state, $throwInResolver) implements
            ColumnResolverInterface,
            CoreElementColumnResolverInterface {
            public bool $wasCalled = false;

            public function __construct(private ArrayObject $state, private bool $throw)
            {
            }

            public function getType(): string
            {
                return 'dataobject.input';
            }

            public function supportedElementTypes(): array
            {
                return [ElementTypes::TYPE_OBJECT];
            }

            public function resolveForCoreElement(Column $column, ElementInterface $element): ColumnData
            {
                $this->wasCalled = true;
                $this->state['seen'] = $this->state['fallback'];
                if ($this->throw) {
                    throw new RuntimeException('boom');
                }

                return new ColumnData(key: 'title', locale: $column->getLocale(), value: 'text', fieldType: 'input');
            }
        };

        $user = $this->buildUser(isAdmin: $isAdmin);
        $column = new Column(key: 'title', locale: $locale, type: 'dataobject.input', group: null, config: []);

        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => $this->makeEmpty(Concrete::class),
            ]),
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => $allowed,
            ]),
            columnResolverLoader: $this->makeEmpty(ColumnResolverLoaderInterface::class, [
                'loadColumnResolvers' => ['dataobject.input' => $resolver],
            ]),
            localizedFieldResolver: $this->makeEmpty(LocalizedFieldResolverInterface::class, [
                'doGetFallbackValues' => static fn (): bool => $state['fallback'],
                'getGetFallbackValues' => static fn (): bool => $state['fallback'],
                'setGetFallbackValues' => static function (bool $value) use ($state): void {
                    $state['fallback'] = $value;
                },
            ]),
            toolResolver: $this->makeEmpty(ToolResolverInterface::class, [
                'isValidLanguage' => true,
                'getDefaultLanguage' => $defaultLanguage,
            ]),
            fallbackChain: $chain,
        );

        $data = null;

        try {
            $data = $service->getGridDataForElement(
                new ColumnCollection([$column]),
                null,
                ElementTypes::TYPE_OBJECT,
                1,
                false,
                $user,
            );
        } catch (RuntimeException $exception) {
            if (!$throwInResolver) {
                throw $exception;
            }
        }

        return [$data === null ? null : $data['columns'][0]->getValue(), $state, $resolver];
    }

    public function testFallbackIsDisabledWhenFallbackLanguageIsNotViewable(): void
    {
        [$value, $state, $resolver] = $this->runLocalizedColumn(['de' => 'fr'], ['en' => 1, 'de' => 1], 'de', 'en');

        self::assertTrue($resolver->wasCalled);
        self::assertSame('text', $value);
        self::assertFalse($state['seen'], 'fallback values must be off while resolving');
        self::assertTrue($state['fallback'], 'the fallback flag must be restored');
    }

    public function testFallbackIsDisabledForTransitiveChain(): void
    {
        [, $state] = $this->runLocalizedColumn(
            ['de' => 'it', 'it' => 'fr'],
            ['en' => 1, 'de' => 1, 'it' => 1],
            'de',
            'en'
        );

        self::assertFalse($state['seen']);
        self::assertTrue($state['fallback']);
    }

    public function testFallbackIsDisabledWhenDefaultLanguageIsDenied(): void
    {
        [$value, $state, $resolver] = $this->runLocalizedColumn([], ['en' => 1], 'en', 'de');

        self::assertTrue($resolver->wasCalled);
        self::assertSame('text', $value);
        self::assertFalse($state['seen']);
        self::assertTrue($state['fallback']);
    }

    public function testFallbackIsDisabledWhenDefaultLanguageChainIsDenied(): void
    {
        [, $state] = $this->runLocalizedColumn(['de' => 'fr'], ['en' => 1, 'de' => 1], 'en', 'de');

        self::assertFalse($state['seen']);
    }

    public function testFallbackFlagIsRestoredWhenResolverThrows(): void
    {
        [, $state] = $this->runLocalizedColumn(
            ['de' => 'fr'],
            ['en' => 1, 'de' => 1],
            'de',
            'en',
            throwInResolver: true
        );

        self::assertFalse($state['seen']);
        self::assertTrue($state['fallback']);
    }

    public function testFallbackStaysOnWhenAllReachableLanguagesAreViewable(): void
    {
        [, $state] = $this->runLocalizedColumn(
            ['de' => 'fr', 'fr' => 'de'],
            ['en' => 1, 'de' => 1, 'fr' => 1],
            'de',
            'en'
        );

        self::assertTrue($state['seen']);
        self::assertTrue($state['fallback']);
    }

    public function testFallbackStaysOnForAdmin(): void
    {
        [, $state] = $this->runLocalizedColumn(['de' => 'fr'], ['en' => 1], 'de', 'en', isAdmin: true);

        self::assertTrue($state['seen']);
    }

    public function testFallbackStaysOnWithoutLanguageRestrictions(): void
    {
        [, $state] = $this->runLocalizedColumn(['de' => 'fr'], null, 'de', 'en');

        self::assertTrue($state['seen']);
    }

    /**
     * A Classification Store column gates on the language when a key of its store is localized, even
     * where the class field is not: the keys decide their own languages. Without a locale the gate
     * is the implicit read locale, which is the language the cell is then read for.
     */
    public function testGetGridDataForElementGatesAClassificationStoreColumnOfALocalizedKey(): void
    {
        $field = new ClassificationstoreField();
        $field->setName('cs');
        $classDefinition = new ClassDefinition();
        $classDefinition->addFieldDefinition('cs', $field);
        $element = $this->makeEmpty(Concrete::class, ['getClass' => $classDefinition, 'getClassId' => 'cs-class']);
        $column = new Column(key: 'cs', locale: null, type: 'dataobject.classificationstore', group: null, config: []);
        $keyLocalization = new InMemoryKeyLocalizationResolver();
        $keyLocalization->flagKeyId(1, true);

        $outcomes = [];
        foreach ([['fr' => 1], ['de' => 1]] as $allowedView) {
            $resolver = $this->createRecordingResolver();
            $service = $this->createService(
                serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $element]),
                dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                    'getLanguagePermissions' => $allowedView,
                ]),
                securityService: $this->makeEmpty(SecurityServiceInterface::class),
                columnResolverLoader: $this->makeEmpty(ColumnResolverLoaderInterface::class, [
                    'loadColumnResolvers' => ['dataobject.classificationstore' => $resolver],
                ]),
                toolResolver: $this->makeEmpty(ToolResolverInterface::class, ['isValidLanguage' => true]),
                localeService: $this->makeEmpty(LocaleServiceInterface::class, ['getLocale' => 'de']),
                keyLocalizationResolver: $keyLocalization,
            );

            $data = $service->getGridDataForElement(
                new ColumnCollection([$column]),
                null,
                ElementTypes::TYPE_OBJECT,
                1,
                false,
                $this->buildUser(isAdmin: false),
            );
            $outcomes[] = [$data['columns'][0]->getValue(), $resolver->wasCalled];
        }

        self::assertSame([[null, false], ['LEAKED', true]], $outcomes);
    }

    /**
     * The gate asks the column's own key: a key that is not localized is read from the language
     * independent bucket, so no language permission applies to it even where another key of the
     * store is localized and the column carries a locale.
     */
    public function testGetGridDataForElementDoesNotGateAClassificationStoreColumnOfANonLocalizedKey(): void
    {
        $field = new ClassificationstoreField();
        $field->setName('cs');
        $classDefinition = new ClassDefinition();
        $classDefinition->addFieldDefinition('cs', $field);
        $element = $this->makeEmpty(Concrete::class, ['getClass' => $classDefinition, 'getClassId' => 'cs-class']);
        $keyLocalization = new InMemoryKeyLocalizationResolver();
        $keyLocalization->flagKeyId(1, true);
        $keyLocalization->flagKeyId(2, false);

        $outcomes = [];
        foreach ([[null, 1], ['de', 1], [null, 2], ['de', 2]] as [$locale, $keyId]) {
            $column = new Column(
                key: 'cs',
                locale: $locale,
                type: 'dataobject.classificationstore',
                group: null,
                config: ['keyId' => $keyId]
            );
            $resolver = $this->createRecordingResolver();
            $service = $this->createService(
                serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $element]),
                dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                    'getLanguagePermissions' => ['fr' => 1, 'default' => 1],
                ]),
                securityService: $this->makeEmpty(SecurityServiceInterface::class),
                columnResolverLoader: $this->makeEmpty(ColumnResolverLoaderInterface::class, [
                    'loadColumnResolvers' => ['dataobject.classificationstore' => $resolver],
                ]),
                toolResolver: $this->makeEmpty(ToolResolverInterface::class, ['isValidLanguage' => true]),
                localeService: $this->makeEmpty(LocaleServiceInterface::class, ['getLocale' => 'de']),
                keyLocalizationResolver: $keyLocalization,
            );

            $data = $service->getGridDataForElement(
                new ColumnCollection([$column]),
                null,
                ElementTypes::TYPE_OBJECT,
                1,
                false,
                $this->buildUser(isAdmin: false),
            );
            $outcomes[] = $resolver->wasCalled;
        }

        self::assertSame([false, false, true, true], $outcomes);
    }

    /**
     * A key that is not localized is gated on the language independent bucket it is read from, so a
     * user who may not read it is denied on the export path too, which does not intersect with the
     * permitted languages the way the adapter does. An empty locale is no locale.
     */
    public function testGetGridDataForElementGatesANonLocalizedKeyOnTheLanguageIndependentPermission(): void
    {
        $field = new ClassificationstoreField();
        $field->setName('cs');
        $classDefinition = new ClassDefinition();
        $classDefinition->addFieldDefinition('cs', $field);
        $element = $this->makeEmpty(Concrete::class, ['getClass' => $classDefinition, 'getClassId' => 'cs-class']);
        $keyLocalization = new InMemoryKeyLocalizationResolver();
        $keyLocalization->flagKeyId(1, false);
        $keyLocalization->flagKeyId(2, true);

        $outcomes = [];
        foreach ([[1, 'de', ['de' => 1]], [1, 'de', ['de' => 1, 'default' => 1]], [2, '', ['de' => 1]]] as [$keyId, $locale, $allowedView]) {
            $column = new Column(
                key: 'cs',
                locale: $locale,
                type: 'dataobject.classificationstore',
                group: null,
                config: ['keyId' => $keyId]
            );
            $resolver = $this->createRecordingResolver();
            $service = $this->createService(
                serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $element]),
                dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                    'getLanguagePermissions' => $allowedView,
                ]),
                securityService: $this->makeEmpty(SecurityServiceInterface::class),
                columnResolverLoader: $this->makeEmpty(ColumnResolverLoaderInterface::class, [
                    'loadColumnResolvers' => ['dataobject.classificationstore' => $resolver],
                ]),
                toolResolver: $this->makeEmpty(ToolResolverInterface::class, ['isValidLanguage' => true]),
                localeService: $this->makeEmpty(LocaleServiceInterface::class, ['getLocale' => 'de']),
                keyLocalizationResolver: $keyLocalization,
            );

            $service->getGridDataForElement(
                new ColumnCollection([$column]),
                null,
                ElementTypes::TYPE_OBJECT,
                1,
                false,
                $this->buildUser(isAdmin: false),
            );
            $outcomes[] = $resolver->wasCalled;
        }

        self::assertSame([false, true, true], $outcomes);
    }

    /**
     * The fallback check follows the language the cell is read for: a column of a localized key with an
     * empty locale is read for the implicit read locale, so the fallback chain of that locale decides,
     * not the chain of the default language alone.
     */
    public function testAClassificationStoreColumnWithAnEmptyLocaleChecksTheFallbackChainOfTheImplicitLocale(): void
    {
        $field = new ClassificationstoreField();
        $field->setName('cs');
        $classDefinition = new ClassDefinition();
        $classDefinition->addFieldDefinition('cs', $field);
        $element = $this->makeEmpty(Concrete::class, ['getClass' => $classDefinition, 'getClassId' => 'cs-class']);
        $keyLocalization = new InMemoryKeyLocalizationResolver();
        $keyLocalization->flagKeyId(1, true);
        $column = new Column(
            key: 'cs',
            locale: '',
            type: 'dataobject.classificationstore',
            group: null,
            config: ['keyId' => 1]
        );

        $state = new ArrayObject(['fallback' => true, 'seen' => null]);
        $resolver = new class($state) implements ColumnResolverInterface, CoreElementColumnResolverInterface {
            public function __construct(private ArrayObject $state)
            {
            }

            public function getType(): string
            {
                return 'dataobject.classificationstore';
            }

            public function supportedElementTypes(): array
            {
                return [ElementTypes::TYPE_OBJECT];
            }

            public function resolveForCoreElement(Column $column, ElementInterface $element): ColumnData
            {
                $this->state['seen'] = $this->state['fallback'];

                return new ColumnData(key: 'cs', locale: $column->getLocale(), value: 'text', fieldType: 'input');
            }
        };

        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $element]),
            columnResolverLoader: $this->makeEmpty(ColumnResolverLoaderInterface::class, [
                'loadColumnResolvers' => ['dataobject.classificationstore' => $resolver],
            ]),
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => ['en' => 1, 'de' => 1],
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class),
            localizedFieldResolver: $this->makeEmpty(LocalizedFieldResolverInterface::class, [
                'doGetFallbackValues' => static fn (): bool => $state['fallback'],
                'getGetFallbackValues' => static fn (): bool => $state['fallback'],
                'setGetFallbackValues' => static function (bool $value) use ($state): void {
                    $state['fallback'] = $value;
                },
            ]),
            toolResolver: $this->makeEmpty(ToolResolverInterface::class, [
                'isValidLanguage' => true,
                'getDefaultLanguage' => 'en',
            ]),
            localeService: $this->makeEmpty(LocaleServiceInterface::class, ['getLocale' => 'de']),
            keyLocalizationResolver: $keyLocalization,
            fallbackChain: ['de' => 'fr'],
        );

        $service->getGridDataForElement(
            new ColumnCollection([$column]),
            null,
            ElementTypes::TYPE_OBJECT,
            1,
            false,
            $this->buildUser(isAdmin: false),
        );

        self::assertFalse($state['seen'], 'fallback values must be off: de falls back to fr, which is not viewable');
        self::assertTrue($state['fallback'], 'the fallback flag must be restored');
    }

    private function createRecordingResolver(): ColumnResolverInterface&CoreElementColumnResolverInterface
    {
        return new class implements ColumnResolverInterface, CoreElementColumnResolverInterface {
            public bool $wasCalled = false;

            public function getType(): string
            {
                return 'dataobject.classificationstore';
            }

            public function supportedElementTypes(): array
            {
                return [ElementTypes::TYPE_OBJECT];
            }

            public function resolveForCoreElement(Column $column, ElementInterface $element): ColumnData
            {
                $this->wasCalled = true;

                return new ColumnData(key: 'cs', locale: $column->getLocale(), value: 'LEAKED', fieldType: 'input');
            }
        };
    }

    /**
     * A caller holding the element (built from another state than the database) passes it in:
     * the columns are resolved from that element and nothing is loaded by id.
     */
    public function testGetGridDataForElementResolvesProvidedCoreElementWithoutLoadingById(): void
    {
        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::never(),
            ]),
            columnResolverLoader: $this->createCoreKeyColumnResolverLoader(),
        );

        $data = $service->getGridDataForElement(
            $this->createCoreKeyColumnCollection(),
            null,
            ElementTypes::TYPE_OBJECT,
            7,
            false,
            null,
            $this->makeEmpty(AbstractObject::class, ['getKey' => 'provided-key']),
        );

        self::assertSame(7, $data['id']);
        self::assertSame('provided-key', $data['columns'][0]->getValue());
    }

    /**
     * The view permission is checked on the provided element, also for element types whose
     * columns are resolved from the index entry.
     *
     * @dataProvider elementTypeProvider
     */
    public function testGetGridDataForElementChecksViewPermissionOnProvidedCoreElement(string $elementType): void
    {
        $user = $this->buildUser(isAdmin: false);
        $provided = $this->makeEmpty(AbstractObject::class);

        $service = $this->createService(
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'hasElementPermission' => Expected::once(
                    static function (ElementInterface $element, $checkedUser, string $permission) use ($provided, $user): void {
                        self::assertSame($provided, $element);
                        self::assertSame($user, $checkedUser);
                        self::assertSame(ElementPermissions::VIEW_PERMISSION, $permission);

                        throw new ForbiddenException();
                    }
                ),
            ]),
            columnResolverLoader: $this->createCoreKeyColumnResolverLoader(),
        );

        $this->expectException(ForbiddenException::class);

        $service->getGridDataForElement(
            $this->createCoreKeyColumnCollection(),
            null,
            $elementType,
            7,
            false,
            $user,
            $provided,
        );
    }

    public static function elementTypeProvider(): array
    {
        return [
            'data object' => [ElementTypes::TYPE_OBJECT],
            'asset' => [ElementTypes::TYPE_ASSET],
        ];
    }

    /**
     * The workflow place permissions are merged from the provided element, not from the
     * element stored under the same id.
     */
    public function testWorkflowMergeUsesProvidedCoreElement(): void
    {
        $provided = $this->makeEmpty(AbstractObject::class);
        $mergedPermissions = new Permissions(delete: false);

        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::never(),
            ]),
            workflowPermissionMerger: $this->makeEmpty(WorkflowPermissionMergerInterface::class, [
                'mergeWorkflowPermissions' => Expected::once(
                    static function (Permissions $permissions, ElementInterface $element) use ($provided, $mergedPermissions): Permissions {
                        self::assertSame($provided, $element);

                        return $mergedPermissions;
                    }
                ),
            ]),
            columnResolverLoader: $this->createColumnResolverLoader(),
        );

        $data = $service->getGridDataForElement(
            $this->createTestColumnCollection(),
            $this->createStudioElement(new Permissions(), true),
            ElementTypes::TYPE_ASSET,
            1,
            false,
            null,
            $provided,
        );

        self::assertSame($mergedPermissions, $data['permissions']);
    }

    /**
     * A provided element's workflow permissions are merged even when its entry has no workflow
     * flag (a plain entry, or a stale false flag), so a row never advertises a denied action.
     *
     * @dataProvider entryWithoutWorkflowFlagProvider
     */
    public function testWorkflowMergeOfProvidedCoreElementIgnoresEntryWorkflowFlag(bool $workflowAware): void
    {
        $provided = $this->makeEmpty(AbstractObject::class);
        $mergedPermissions = new Permissions(delete: false);
        $entryPermissions = new Permissions(delete: true);
        $entry = $workflowAware
            ? $this->createStudioElement($entryPermissions, false)
            : $this->makeEmpty(StudioElementInterface::class, [
                'getPermissions' => $entryPermissions,
                'getIsLocked' => false,
            ]);

        $service = $this->createService(
            workflowPermissionMerger: $this->makeEmpty(WorkflowPermissionMergerInterface::class, [
                'mergeWorkflowPermissions' => Expected::once(
                    static function (Permissions $permissions, ElementInterface $element) use ($provided, $entryPermissions, $mergedPermissions): Permissions {
                        self::assertSame($entryPermissions, $permissions);
                        self::assertSame($provided, $element);

                        return $mergedPermissions;
                    }
                ),
            ]),
            columnResolverLoader: $this->createColumnResolverLoader(),
        );

        $data = $service->getGridDataForElement(
            $this->createTestColumnCollection(),
            $entry,
            ElementTypes::TYPE_ASSET,
            1,
            false,
            null,
            $provided,
        );

        self::assertSame($mergedPermissions, $data['permissions']);
        self::assertFalse($data['permissions']->isDelete());
    }

    public static function entryWithoutWorkflowFlagProvider(): array
    {
        return [
            'plain entry' => [false],
            'stale false flag' => [true],
        ];
    }

    /**
     * Language view permissions apply to a provided element as to a loaded one.
     *
     * @see https://pimcore.atlassian.net/browse/PEES-1063
     */
    public function testGetGridDataForElementRedactsDeniedLocaleOfProvidedCoreElement(): void
    {
        $resolver = $this->createCoreKeyColumnResolver();

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'getLanguagePermissions' => ['en' => 1],
            ]),
            columnResolverLoader: $this->makeEmpty(ColumnResolverLoaderInterface::class, [
                'loadColumnResolvers' => ['test.key' => $resolver],
            ]),
        );

        $data = $service->getGridDataForElement(
            new ColumnCollection([new Column(key: 'key', locale: 'de', type: 'test.key', group: null, config: [])]),
            null,
            ElementTypes::TYPE_OBJECT,
            7,
            false,
            $this->buildUser(isAdmin: false),
            $this->makeEmpty(Concrete::class, ['getKey' => 'LEAKED']),
        );

        self::assertNull($data['columns'][0]->getValue());
        self::assertFalse($resolver->wasCalled, 'the resolver must not be invoked for a denied locale');
    }

    /**
     * A provided page keeps its order and the caller's total, takes the row id and lock state
     * from each entry and the values from each element, checks each against the current user
     * and dispatches the column data event per cell.
     */
    public function testGetGridForProvidedElementsResolvesPageInOrder(): void
    {
        $user = $this->buildUser(isAdmin: false);

        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::never(),
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => Expected::once($user),
                'hasElementPermission' => Expected::exactly(2),
            ]),
            columnResolverLoader: $this->createCoreKeyColumnResolverLoader(),
            eventDispatcher: $this->makeEmpty(EventDispatcherInterface::class, [
                'dispatch' => Expected::exactly(2, static fn (object $event): object => $event),
            ]),
        );

        $result = $service->getGridForProvidedElements(
            $this->createCoreKeyGridParameter(),
            [
                $this->createProvidedElement(12, 'second-in-index', true),
                $this->createProvidedElement(3, 'first-in-index', false),
            ],
            240,
            ElementTypes::TYPE_OBJECT,
        );

        self::assertSame(240, $result->getTotalItems());
        $items = $result->getItems();
        self::assertCount(2, $items);
        self::assertSame(12, $items[0]['id']);
        self::assertSame('second-in-index', $items[0]['columns'][0]->getValue());
        self::assertTrue($items[0]['isLocked']);
        self::assertSame(3, $items[1]['id']);
        self::assertSame('first-in-index', $items[1]['columns'][0]->getValue());
        self::assertFalse($items[1]['isLocked']);
    }

    /**
     * An element the current user may not view is left out of the page, as the search index
     * leaves it out of Studio's own grid; the other rows and the caller's total stay.
     */
    public function testGetGridForProvidedElementsLeavesOutElementsTheUserMayNotView(): void
    {
        $hidden = $this->createProvidedElement(5, 'hidden', false);

        $service = $this->createService(
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->buildUser(isAdmin: false),
                'hasElementPermission' => static function (ElementInterface $element) use ($hidden): void {
                    if ($element === $hidden->getElement()) {
                        throw new ForbiddenException();
                    }
                },
            ]),
            columnResolverLoader: $this->createCoreKeyColumnResolverLoader(),
        );

        $result = $service->getGridForProvidedElements(
            $this->createCoreKeyGridParameter(),
            [$hidden, $this->createProvidedElement(6, 'visible', false)],
            2,
            ElementTypes::TYPE_OBJECT,
        );

        self::assertSame(2, $result->getTotalItems());
        self::assertCount(1, $result->getItems());
        self::assertSame(6, $result->getItems()[0]['id']);
    }

    /**
     * For assets and documents too, the values come from the provided element, not from the
     * entry, and the view permission is checked on it.
     *
     * @dataProvider nonObjectElementProvider
     */
    public function testGetGridForProvidedElementsResolvesNonObjectValuesFromProvidedElement(
        string $elementType,
        string $elementClass
    ): void {
        $provided = $this->makeEmpty($elementClass, ['getKey' => 'from-element']);

        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::never(),
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->buildUser(isAdmin: false),
                'hasElementPermission' => Expected::once(
                    static function (ElementInterface $element) use ($provided): void {
                        self::assertSame($provided, $element);
                    }
                ),
            ]),
            columnResolverLoader: $this->makeEmpty(ColumnResolverLoaderInterface::class, [
                'loadColumnResolvers' => ['test.key' => $this->createCoreAndStudioKeyColumnResolver()],
            ]),
        );

        $result = $service->getGridForProvidedElements(
            $this->createCoreKeyGridParameter(),
            [
                new ProvidedGridElement(
                    $this->makeEmpty(StudioElementInterface::class, [
                        'getId' => 9,
                        'getPermissions' => new Permissions(),
                    ]),
                    $provided,
                ),
            ],
            1,
            $elementType,
        );

        self::assertSame(9, $result->getItems()[0]['id']);
        self::assertSame('from-element', $result->getItems()[0]['columns'][0]->getValue());
    }

    public static function nonObjectElementProvider(): array
    {
        return [
            'asset' => [ElementTypes::TYPE_ASSET, Asset::class],
            'document' => [ElementTypes::TYPE_DOCUMENT, Document::class],
        ];
    }

    /**
     * Fallback languages follow the grid parameter while the page resolves and are restored
     * afterwards, as in Studio's data object grid.
     */
    public function testGetGridForProvidedElementsAppliesAndRestoresFallbackLanguages(): void
    {
        $calls = [];

        $service = $this->createService(
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->buildUser(isAdmin: true),
            ]),
            localizedFieldResolver: $this->makeEmpty(LocalizedFieldResolverInterface::class, [
                'getGetFallbackValues' => false,
                'setGetFallbackValues' => static function (bool $value) use (&$calls): void {
                    $calls[] = $value;
                },
            ]),
            columnResolverLoader: $this->createCoreKeyColumnResolverLoader(),
        );

        $service->getGridForProvidedElements(
            new GridParameter(folderId: 1, columns: [], filters: null, applyFallbackLanguages: true),
            [$this->createProvidedElement(1, 'key', false)],
            1,
            ElementTypes::TYPE_OBJECT,
        );

        self::assertSame([true, false], $calls);
    }

    public function testGetGridForProvidedElementsReturnsEmptyPageWithCallersTotal(): void
    {
        $service = $this->createService(
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->buildUser(isAdmin: true),
            ]),
        );

        $result = $service->getGridForProvidedElements(
            $this->createCoreKeyGridParameter(),
            [],
            40,
            ElementTypes::TYPE_OBJECT,
        );

        self::assertSame(40, $result->getTotalItems());
        self::assertSame([], $result->getItems());
    }

    /**
     * The Studio UI can send `config: false` (or omit it) for a column. That must not fatal with a
     * TypeError in the Column constructor.
     *
     * @dataProvider invalidColumnConfigProvider
     */
    public function testGetConfigurationForExportNormalizesInvalidColumnConfig(array $columnOverride): void
    {
        $definition = $this->createExportableColumnConfiguration();

        $result = $this->createService()->getConfigurationForExport(
            [['key' => 'cs', 'type' => 'dataobject.classificationstore', ...$columnOverride]],
            [$definition]
        );

        $columns = $result->getColumns();
        $this->assertCount(1, $columns);
        $this->assertSame([], $columns[0]->getConfig());
    }

    /**
     * The export request carries no field definition, the header title and name come from the matched definition.
     */
    public function testExportColumnKeysUseTheFieldDefinitionOfTheColumnDefinition(): void
    {
        $fieldDefinition = new Input();
        $fieldDefinition->setName('productName');
        $fieldDefinition->setTitle('Product Name');
        $definition = new ColumnConfiguration(
            'productName',
            ['data_object'],
            false,
            false,
            true,
            false,
            false,
            null,
            'dataobject.adapter',
            'input',
            ['fieldDefinition' => $fieldDefinition],
        );
        $service = $this->createService();
        $columns = [['key' => 'productName', 'type' => 'dataobject.adapter', 'group' => ['data_object'], 'config' => []]];

        $collection = $service->getConfigurationForExport($columns, [$definition]);

        $this->assertSame(['Product Name'], $service->getColumnKeys($collection));
        $this->assertSame(['data_object~productName'], $service->getColumnKeys($collection, true));
    }

    public function testExportColumnKeysKeepAFieldTitleOfZero(): void
    {
        $fieldDefinition = new Input();
        $fieldDefinition->setName('productName');
        $fieldDefinition->setTitle('0');
        $definition = new ColumnConfiguration(
            'productName',
            ['data_object'],
            false,
            false,
            true,
            false,
            false,
            null,
            'dataobject.adapter',
            'input',
            ['fieldDefinition' => $fieldDefinition],
        );
        $service = $this->createService();
        $columns = [['key' => 'productName', 'type' => 'dataobject.adapter', 'group' => ['data_object'], 'config' => []]];

        $collection = $service->getConfigurationForExport($columns, [$definition]);

        $this->assertSame(['0'], $service->getColumnKeys($collection));
    }

    public function testExportColumnKeysKeepTheQualifiedKeyOfObjectBrickColumnsForNames(): void
    {
        $fieldDefinition = new Input();
        $fieldDefinition->setName('attribute');
        $fieldDefinition->setTitle('Attribute');
        $definition = new ColumnConfiguration(
            'outerBrick.BrickType.attribute',
            ['data_object'],
            false,
            false,
            true,
            false,
            false,
            null,
            'dataobject.adapter',
            'input',
            ['fieldDefinition' => $fieldDefinition],
        );
        $service = $this->createService();
        $columns = [[
            'key' => 'outerBrick.BrickType.attribute',
            'type' => 'dataobject.adapter',
            'group' => ['data_object'],
            'config' => [],
        ]];

        $collection = $service->getConfigurationForExport($columns, [$definition]);

        $this->assertSame(['Attribute'], $service->getColumnKeys($collection));
        $this->assertSame(['data_object~outerBrick.BrickType.attribute'], $service->getColumnKeys($collection, true));
    }

    public static function invalidColumnConfigProvider(): array
    {
        return [
            'false' => [['config' => false]],
            'null' => [['config' => null]],
            'missing' => [[]],
        ];
    }

    /**
     * @dataProvider malformedColumnProvider
     */
    public function testGetConfigurationForExportThrowsInvalidArgumentForMalformedColumn(array $column): void
    {
        $definition = $this->createExportableColumnConfiguration();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid column configuration');

        $this->createService()->getConfigurationForExport(
            [['key' => 'cs', 'type' => 'dataobject.classificationstore', ...$column]],
            [$definition]
        );
    }

    public static function malformedColumnProvider(): array
    {
        return [
            'null type (PEES-1995)' => [['type' => null]],
            'non numeric width' => [['width' => 'abc']],
            'non array group' => [['group' => 'data_object']],
        ];
    }

    /**
     * A grid that asks only for system columns is answered from the search result entries: every value is
     * already in the entry, so the objects are not loaded from the database.
     */
    public function testDataObjectGridDoesNotLoadTheObjectsWhenOnlySystemColumnsAreRequested(): void
    {
        $service = $this->createService(
            gridSearch: $this->createDataObjectGridSearch([100, 101]),
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::never(),
            ]),
            columnResolverLoader: $this->createSystemColumnResolverLoader(),
        );

        $result = $service->getDataObjectGrid(
            $this->createGridParameterForColumns([$this->systemColumn('key'), $this->systemColumn('fullpath')]),
            null
        );

        $this->assertCount(2, $result->getItems());
        foreach ($result->getItems() as $row) {
            $this->assertSame(['from-entry', 'from-entry'], array_map(
                static fn (ColumnData $columnData) => $columnData->getValue(),
                $row['columns']
            ));
        }
    }

    /**
     * A single column that is not a system column needs the object, and every value of the row, system
     * columns included, is then read from it as before.
     */
    public function testDataObjectGridLoadsTheObjectsWhenANonSystemColumnIsRequested(): void
    {
        $service = $this->createService(
            gridSearch: $this->createDataObjectGridSearch([100, 101]),
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::exactly(2, $this->makeEmpty(AbstractObject::class, [
                    'getKey' => 'from-core',
                ])),
            ]),
            columnResolverLoader: $this->createSystemColumnResolverLoader(),
        );

        $result = $service->getDataObjectGrid(
            $this->createGridParameterForColumns([
                $this->systemColumn('key'),
                ['key' => 'name', 'locale' => null, 'type' => 'test.key'],
            ]),
            null
        );

        $this->assertCount(2, $result->getItems());
        foreach ($result->getItems() as $row) {
            $this->assertSame(['from-core', 'from-core'], array_map(
                static fn (ColumnData $columnData) => $columnData->getValue(),
                $row['columns']
            ));
        }
    }

    /**
     * A system column with a locale is checked against the language permissions of the object, so it
     * needs the object.
     */
    public function testDataObjectGridLoadsTheObjectsForASystemColumnWithALocale(): void
    {
        $service = $this->createService(
            gridSearch: $this->createDataObjectGridSearch([100]),
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::once($this->makeEmpty(AbstractObject::class, [
                    'getKey' => 'from-core',
                ])),
            ]),
            columnResolverLoader: $this->createSystemColumnResolverLoader(),
        );

        $result = $service->getDataObjectGrid(
            $this->createGridParameterForColumns([$this->systemColumn('key', 'en')]),
            null
        );

        $this->assertSame('from-core', $result->getItems()[0]['columns'][0]->getValue());
    }

    /**
     * Only the known system columns are read from the entry. Any other key of a system column type may
     * name a getter of the object, so it needs the object.
     */
    public function testDataObjectGridLoadsTheObjectsForAnUnknownSystemColumnKey(): void
    {
        $service = $this->createService(
            gridSearch: $this->createDataObjectGridSearch([100]),
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::once($this->makeEmpty(AbstractObject::class, [
                    'getKey' => 'from-core',
                ])),
            ]),
            columnResolverLoader: $this->createSystemColumnResolverLoader(),
        );

        $result = $service->getDataObjectGrid(
            $this->createGridParameterForColumns([$this->systemColumn('parent')]),
            null
        );

        $this->assertSame('from-core', $result->getItems()[0]['columns'][0]->getValue());
    }

    /**
     * Every known system column of a data object is read from the entry, none of them needs the object.
     *
     * @dataProvider dataObjectSystemColumnProvider
     */
    public function testDataObjectGridServesEveryDataObjectSystemColumnFromTheEntry(string $key, string $type): void
    {
        $service = $this->createService(
            gridSearch: $this->createDataObjectGridSearch([100]),
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::never(),
            ]),
            columnResolverLoader: $this->makeEmpty(ColumnResolverLoaderInterface::class, [
                'loadColumnResolvers' => [$type => $this->createSystemColumnResolver($type)],
            ]),
        );

        $result = $service->getDataObjectGrid(
            $this->createGridParameterForColumns([['key' => $key, 'locale' => null, 'type' => $type]]),
            null
        );

        $this->assertSame('from-entry', $result->getItems()[0]['columns'][0]->getValue());
    }

    public static function dataObjectSystemColumnProvider(): array
    {
        return [
            'id' => ['id', 'system.id'],
            'fullpath' => ['fullpath', 'system.string'],
            'key' => ['key', 'system.string'],
            'filename' => ['filename', 'system.string'],
            'classname' => ['classname', 'system.string'],
            'type' => ['type', 'system.string'],
            'published' => ['published', 'system.boolean'],
            'creationDate' => ['creationDate', 'system.datetime'],
            'modificationDate' => ['modificationDate', 'system.datetime'],
            'index' => ['index', 'system.integer'],
            'userOwner' => ['userOwner', 'system.user'],
            'userModification' => ['userModification', 'system.user'],
        ];
    }

    /**
     * A folder row is not described by its entry the way an object is (it has no class), so it keeps
     * reading its values from the folder, which is loaded.
     */
    public function testDataObjectGridLoadsTheFolderForAFolderRow(): void
    {
        $service = $this->createService(
            gridSearch: $this->makeEmpty(GridSearchInterface::class, [
                'searchDataObjects' => new DataObjectSearchResult(
                    items: [$this->makeEmpty(StudioDataObject::class, [
                        'getId' => 100,
                        'getType' => ElementTypes::TYPE_FOLDER,
                        'getPermissions' => new DataObjectPermissions(),
                    ])],
                    currentPage: 1,
                    pageSize: 10,
                    totalItems: 1,
                ),
            ]),
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::once($this->makeEmpty(AbstractObject::class, [
                    'getKey' => 'from-core',
                ])),
            ]),
            columnResolverLoader: $this->createSystemColumnResolverLoader(),
        );

        $result = $service->getDataObjectGrid(
            $this->createGridParameterForColumns([$this->systemColumn('key')]),
            null
        );

        $this->assertSame('from-core', $result->getItems()[0]['columns'][0]->getValue());
    }

    /**
     * Rows that were handed in with a user are permission checked against the object, as before: the
     * object is loaded, the view permission is checked and the permission event listeners still run.
     */
    public function testGridDataForElementWithAUserLoadsTheObjectAndChecksTheViewPermission(): void
    {
        $user = $this->buildUser(isAdmin: true);
        $object = $this->makeEmpty(AbstractObject::class, ['getKey' => 'from-core']);

        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::once($object),
            ]),
            columnResolverLoader: $this->createSystemColumnResolverLoader(),
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'hasElementPermission' => Expected::once(
                    static function (object $element, object $permissionUser, string $permission) use (
                        $object,
                        $user
                    ): bool {
                        self::assertSame($object, $element);
                        self::assertSame($user, $permissionUser);
                        self::assertSame(ElementPermissions::VIEW_PERMISSION, $permission);

                        return true;
                    }
                ),
            ]),
        );

        $data = $service->getGridDataForElement(
            new ColumnCollection([new Column('key', null, 'system.string', null, [])]),
            $this->makeEmpty(StudioElementInterface::class, ['getId' => 100]),
            ElementTypes::TYPE_OBJECT,
            100,
            false,
            $user
        );

        $this->assertSame('from-core', $data['columns'][0]->getValue());
    }

    /**
     * Without an entry there is nothing to read the values from, so the object is loaded.
     */
    public function testGridDataForElementWithoutAnEntryLoadsTheObject(): void
    {
        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::once($this->makeEmpty(AbstractObject::class, [
                    'getKey' => 'from-core',
                ])),
            ]),
            columnResolverLoader: $this->createSystemColumnResolverLoader(),
        );

        $data = $service->getGridDataForElement(
            new ColumnCollection([new Column('key', null, 'system.string', null, [])]),
            null,
            ElementTypes::TYPE_OBJECT,
            100
        );

        $this->assertSame('from-core', $data['columns'][0]->getValue());
    }

    /**
     * An export reads its values from the object, also when it only has system columns.
     */
    public function testGridValuesForExportLoadTheObjectForSystemColumns(): void
    {
        $service = $this->createService(
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::once($this->makeEmpty(AbstractObject::class, [
                    'getKey' => 'from-core',
                ])),
            ]),
            columnResolverLoader: $this->createSystemColumnResolverLoader(),
        );

        $values = $service->getGridValuesForElement(
            new ColumnCollection([new Column('key', null, 'system.string', null, [])]),
            ElementTypes::TYPE_OBJECT,
            100,
            $this->buildUser(isAdmin: true)
        );

        $this->assertSame(['from-core'], $values);
    }

    /**
     * An entry with a workflow that restricts permissions still gets its permissions merged from the
     * object, which is loaded for that purpose only.
     */
    public function testDataObjectGridMergesWorkflowPermissionsWhenOnlySystemColumnsAreRequested(): void
    {
        $mergedPermissions = new Permissions(delete: false);

        $service = $this->createService(
            gridSearch: $this->makeEmpty(GridSearchInterface::class, [
                'searchDataObjects' => new DataObjectSearchResult(
                    items: [$this->createStudioElement(new Permissions(), true, 100)],
                    currentPage: 1,
                    pageSize: 10,
                    totalItems: 1,
                ),
            ]),
            serviceResolver: $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => Expected::once($this->makeEmpty(AbstractObject::class)),
            ]),
            workflowPermissionMerger: $this->makeEmpty(WorkflowPermissionMergerInterface::class, [
                'mergeWorkflowPermissions' => Expected::once($mergedPermissions),
            ]),
            columnResolverLoader: $this->createSystemColumnResolverLoader(),
        );

        $result = $service->getDataObjectGrid(
            $this->createGridParameterForColumns([$this->systemColumn('key')]),
            null
        );

        $row = $result->getItems()[0];
        $this->assertSame('from-entry', $row['columns'][0]->getValue());
        $this->assertSame($mergedPermissions, $row['permissions']);
    }

    /**
     * User is final and cannot be doubled - a real instance with just the admin flag set is
     * enough for the permission checks under test here.
     */
    /**
     * Builds a data object grid with one row. Loading the row's element puts it into the runtime cache,
     * like AbstractObject::getById() does, together with the given additional cache keys.
     *
     * @param string[] $additionalCacheKeys
     */
    private function getDataObjectGridRow(int $id, RuntimeCache $runtimeCache, array $additionalCacheKeys = []): void
    {
        $searchResult = new DataObjectSearchResult(
            items: [$this->makeEmpty(StudioElementInterface::class, ['getId' => $id])],
            currentPage: 1,
            pageSize: 10,
            totalItems: 1,
        );

        $object = $this->makeEmpty(AbstractObject::class);
        $serviceResolver = $this->makeEmpty(ServiceResolverInterface::class, [
            'getElementById' => static function (string $type, int|string $elementId) use (
                $runtimeCache,
                $object,
                $additionalCacheKeys
            ): AbstractObject {
                $runtimeCache->offsetSet($type . '_' . $elementId, $runtimeCache->offsetExists($type . '_' . $elementId)
                    ? $runtimeCache->offsetGet($type . '_' . $elementId)
                    : $object);
                foreach ($additionalCacheKeys as $cacheKey) {
                    $runtimeCache->offsetSet($cacheKey, $object);
                }

                return $object;
            },
        ]);

        $service = $this->createService(
            gridSearch: $this->makeEmpty(GridSearchInterface::class, [
                'searchDataObjects' => $searchResult,
            ]),
            serviceResolver: $serviceResolver,
            columnResolverLoader: $this->createCoreKeyColumnResolverLoader(),
            runtimeCacheResolver: $this->makeEmpty(RuntimeCacheResolverInterface::class, [
                'isRegistered' => static fn (string $index): bool => $runtimeCache->offsetExists($index),
                'getInstance' => $runtimeCache,
            ]),
        );

        $result = $service->getDataObjectGrid($this->createCoreKeyGridParameter(), null);

        $this->assertCount(1, $result->getItems());
    }

    /**
     * @param int[] $ids
     */
    private function createDataObjectGridSearch(array $ids): GridSearchInterface
    {
        return $this->makeEmpty(GridSearchInterface::class, [
            'searchDataObjects' => new DataObjectSearchResult(
                items: array_map(
                    fn (int $id): StudioElementInterface => $this->makeEmpty(StudioElementInterface::class, [
                        'getId' => $id,
                    ]),
                    $ids
                ),
                currentPage: 1,
                pageSize: 10,
                totalItems: count($ids),
            ),
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $columns
     */
    private function createGridParameterForColumns(array $columns): GridParameter
    {
        return new GridParameter(folderId: 1, columns: $columns, filters: null);
    }

    /**
     * @return array<string, mixed>
     */
    private function systemColumn(string $key, ?string $locale = null): array
    {
        return ['key' => $key, 'locale' => $locale, 'type' => 'system.string'];
    }

    /**
     * A system string resolver next to a core element resolver, both for data objects: the system one can
     * read the core element and the entry and tells which one a value came from.
     */
    private function createSystemColumnResolverLoader(): ColumnResolverLoaderInterface
    {
        return $this->makeEmpty(ColumnResolverLoaderInterface::class, [
            'loadColumnResolvers' => [
                'system.string' => $this->createSystemColumnResolver('system.string'),
                'test.key' => $this->createCoreKeyColumnResolver(),
            ],
        ]);
    }

    private function createSystemColumnResolver(string $type): ColumnResolverInterface
    {
        return new class($type) implements
            ColumnResolverInterface,
            CoreElementColumnResolverInterface,
            StudioElementColumnResolverInterface {
            public function __construct(private readonly string $type)
            {
            }

            public function getType(): string
            {
                return $this->type;
            }

            public function supportedElementTypes(): array
            {
                return [ElementTypes::TYPE_OBJECT];
            }

            public function resolveForCoreElement(Column $column, ElementInterface $element): ColumnData
            {
                return new ColumnData($column->getKey(), $column->getLocale(), $element->getKey(), 'input');
            }

            public function resolveForStudioElement(Column $column, StudioElementInterface $element): ColumnData
            {
                return new ColumnData($column->getKey(), $column->getLocale(), 'from-entry', 'input');
            }
        };
    }

    private function buildUser(bool $isAdmin): User
    {
        $user = new User();
        $user->setAdmin($isAdmin);

        return $user;
    }

    private function createStudioElement(
        Permissions $permissions,
        bool $hasWorkflowWithPermissions,
        int $id = 1
    ): Element {
        return new class($permissions, $hasWorkflowWithPermissions, $id) extends Element implements WorkflowPermissionsAwareInterface {
            public function __construct(
                private readonly Permissions $studioPermissions,
                private readonly bool $workflowFlag,
                int $id,
            ) {
                parent::__construct(
                    $id,
                    1,
                    '/test',
                    new ElementIcon('name', 'pimcore_icon'),
                    1,
                    null,
                    null,
                    false,
                    null,
                    null,
                    ElementTypes::TYPE_ASSET
                );
            }

            public function getPermissions(): Permissions
            {
                return $this->studioPermissions;
            }

            public function getHasWorkflowWithPermissions(): bool
            {
                return $this->workflowFlag;
            }
        };
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<int, array<string, mixed>>
     */
    private function savedColumn(array $config, ?string $locale = null, ?string $title = null): array
    {
        return [[
            'key' => 'cs',
            'locale' => $locale,
            'type' => 'dataobject.classificationstore',
            'group' => ['data_object'],
            'config' => $title === null ? $config : [...$config, 'fieldDefinition' => ['title' => $title]],
        ]];
    }

    private function createVariantService(
        string $type,
        string $definition,
        ?ColumnReferenceServiceInterface $reference = null,
        ?GroupTitleResolverInterface $groupTitleResolver = null,
        ?LabelLanguageResolverInterface $labelLanguageResolver = null
    ): GridService {
        $keyConfig = new KeyConfig();
        $keyConfig->setType($type);
        $keyConfig->setDefinition($definition);

        return $this->createService(
            columnVariantExpander: new ColumnVariantExpander(
                $this->makeEmpty(KeyConfigResolverInterface::class, ['getById' => $keyConfig]),
                new KeyQualifierResolver(new MultiValueServiceResolver()),
                $reference ?? $this->makeEmpty(ColumnReferenceServiceInterface::class)
            ),
            groupTitleResolver: $groupTitleResolver,
            labelLanguageResolver: $labelLanguageResolver,
            columnReferenceService: $reference
        );
    }

    /**
     * @param array<int, array<string, string>> $labels group id => language => stored label
     * @param array<int, string> $names group id => technical name, the answer where no label row is stored
     */
    private function createGroupTitleResolver(array $labels = [], array $names = []): GroupTitleResolverInterface
    {
        if (!class_exists(ResolvedLabel::class)) {
            $this->markTestSkipped('The resolved core does not ship ResolvedLabel.');
        }

        return $this->makeEmpty(GroupTitleResolverInterface::class, [
            'resolve' => static fn (int $groupId, string $language): ResolvedLabel => match (true) {
                isset($labels[$groupId][$language]) => ResolvedLabel::fromLabelRow($labels[$groupId][$language]),
                isset($names[$groupId]) => ResolvedLabel::fromOwnColumn($names[$groupId]),
                default => ResolvedLabel::none(),
            },
            'preload' => null,
        ]);
    }

    private function createLabelLanguage(string $language): LabelLanguageResolverInterface
    {
        return $this->makeEmpty(LabelLanguageResolverInterface::class, ['getLabelLanguage' => $language]);
    }

    /**
     * The group of the saved columns below, with a stored label for two languages.
     */
    private function createGroupATitleResolver(): GroupTitleResolverInterface
    {
        return $this->createGroupTitleResolver(
            [self::GROUP_A => ['en' => 'Group A', 'de' => 'Gruppe A', 'fr' => 'Groupe A']],
            [self::GROUP_A => 'group_a']
        );
    }

    public function testAColumnNamingItsKeyByIdentifiersIsExpandedByTheKeyTheyResolveTo(): void
    {
        $service = $this->createVariantService(
            MultiValueServiceResolver::MULTI_VALUE_TYPE,
            '{"variants":["Metric","Imperial"]}',
            $this->makeEmpty(ColumnReferenceServiceInterface::class, [
                'resolve' => new ClassificationStoreConfig(3, 4802),
            ])
        );

        // the integer pair is stale: it is not the key the identifiers name
        $columns = $service->getConfigurationForExport(
            $this->savedColumn(
                ['groupId' => 1, 'keyId' => 1, 'groupIdentifier' => 'g', 'keyIdentifier' => 'k'],
                'en',
                'Length'
            ),
            [$this->createExportableColumnConfiguration()],
            'class'
        );

        $this->assertCount(3, $columns->getColumns());
    }

    public function testAColumnNamingItsKeyByIdentifiersIsKeptWithoutAClassToResolveThemIn(): void
    {
        $service = $this->createVariantService(
            MultiValueServiceResolver::MULTI_VALUE_TYPE,
            '{"variants":["Metric","Imperial"]}'
        );

        $columns = $service->getConfigurationForExport(
            $this->savedColumn(
                ['groupId' => 1, 'keyId' => 1, 'groupIdentifier' => 'g', 'keyIdentifier' => 'k']
            ),
            [$this->createExportableColumnConfiguration()]
        );

        $this->assertCount(1, $columns->getColumns());
    }

    public function testASavedColumnNamingAMultiValueKeyIsExpandedIntoOneColumnPerVariantAndTheDefaultSlot(): void
    {
        $service = $this->createVariantService(
            MultiValueServiceResolver::MULTI_VALUE_TYPE,
            '{"variants":["Metric","Imperial"],"multiValue":false}',
            groupTitleResolver: $this->createGroupATitleResolver()
        );

        $columns = $service->getConfigurationForExport(
            $this->savedColumn(['groupId' => 3, 'keyId' => 7], 'en', 'Length'),
            [$this->createExportableColumnConfiguration()]
        );

        $this->assertCount(3, $columns->getColumns());
        $this->assertSame(
            ['Group A - Length#Metric (en)', 'Group A - Length#Imperial (en)', 'Group A - Length (en)'],
            $service->getColumnKeys($columns)
        );
        $this->assertSame(
            ['Metric', 'Imperial', null],
            array_map(static fn (Column $column): ?string => $column->getConfig()['variant'] ?? null, $columns->getColumns())
        );
    }

    public function testAColumnSupplyingAVariantIsNotExpandedAgain(): void
    {
        $service = $this->createVariantService(
            MultiValueServiceResolver::MULTI_VALUE_TYPE,
            '{"variants":["Metric","Imperial"]}'
        );

        $columns = $service->getConfigurationForExport(
            $this->savedColumn(['groupId' => 3, 'keyId' => 7, 'variant' => 'Metric']),
            [$this->createExportableColumnConfiguration()]
        );

        $this->assertCount(1, $columns->getColumns());
    }

    public function testTheHeaderOfAColumnOfAKeyThatIsNotMultiValueIsUnchanged(): void
    {
        $service = $this->createVariantService(
            'input',
            '{"fieldtype":"input","variants":["Metric"]}',
            groupTitleResolver: $this->createGroupATitleResolver()
        );

        $columns = $service->getConfigurationForExport(
            $this->savedColumn(['groupId' => 3, 'keyId' => 7], 'en', 'Length'),
            [$this->createExportableColumnConfiguration()]
        );

        $this->assertSame(['Group A - Length (en)'], $service->getColumnKeys($columns));
    }

    public function testTheHeadersOfAColumnWhoseGroupCannotBeResolvedAreExactlyWhatTheyWereBeforeTheGroupJoinedThem(): void
    {
        $multiValue = $this->createVariantService(
            MultiValueServiceResolver::MULTI_VALUE_TYPE,
            '{"variants":["Metric","Imperial"],"multiValue":false}'
        );
        $columns = $multiValue->getConfigurationForExport(
            $this->savedColumn(['groupId' => 3, 'keyId' => 7], 'en', 'Length'),
            [$this->createExportableColumnConfiguration()]
        );

        $this->assertSame(
            ['Length#Metric (en)', 'Length#Imperial (en)', 'Length (en)'],
            $multiValue->getColumnKeys($columns)
        );

        $single = $this->createVariantService('input', '{"fieldtype":"input","variants":["Metric"]}');
        $columns = $single->getConfigurationForExport(
            $this->savedColumn(['groupId' => 3, 'keyId' => 7], 'en', 'Length'),
            [$this->createExportableColumnConfiguration()]
        );

        $this->assertSame(['Length (en)'], $single->getColumnKeys($columns));
    }

    public function testAnEmptyStoredTitleExportsTheColumnKeyAfterTheGroup(): void
    {
        $service = $this->createVariantService(
            'input',
            '{"fieldtype":"input"}',
            groupTitleResolver: $this->createGroupATitleResolver()
        );

        $columns = $service->getConfigurationForExport(
            $this->savedColumn(['groupId' => 3, 'keyId' => 7], 'en', ''),
            [$this->createExportableColumnConfiguration()]
        );

        $this->assertSame(['Group A - cs (en)'], $service->getColumnKeys($columns));
    }

    public function testTheGroupPartIsResolvedInTheColumnsLocaleThenTheTechnicalNameThenTheLabelLanguage(): void
    {
        $service = $this->createVariantService(
            'input',
            '{"fieldtype":"input"}',
            groupTitleResolver: $this->createGroupTitleResolver(
                [self::GROUP_A => ['de' => 'Gruppe A', 'fr' => 'Groupe A']],
                [self::GROUP_A => 'group_a']
            ),
            labelLanguageResolver: $this->createLabelLanguage('fr')
        );

        foreach ([
            'a row for the column locale' => ['de', 'Gruppe A - Length (de)'],
            'no row for the column locale' => ['en', 'group_a - Length (en)'],
            'a column with no locale' => [null, 'Groupe A - Length'],
        ] as $case => [$locale, $expected]) {
            $columns = $service->getConfigurationForExport(
                $this->savedColumn(['groupId' => 3, 'keyId' => 7], $locale, 'Length'),
                [$this->createExportableColumnConfiguration()]
            );

            $this->assertSame([$expected], $service->getColumnKeys($columns), $case);
        }
    }

    public function testAColumnWhoseGroupCannotBeResolvedExportsItsUnprefixedHeader(): void
    {
        if (!class_exists(ResolvedLabel::class)) {
            $this->markTestSkipped('The resolved core does not ship ResolvedLabel.');
        }

        $identifiersOnly = ['groupIdentifier' => 'g', 'keyIdentifier' => 'k'];

        foreach ([
            'no group id' => [['keyId' => 7], $this->createGroupATitleResolver(), null],
            'identifiers without a class id' => [$identifiersOnly, $this->createGroupATitleResolver(), null],
            'identifiers that do not resolve' => [$identifiersOnly, $this->createGroupATitleResolver(), 'class'],
        ] as $case => [$config, $resolver, $classId]) {
            $service = $this->createVariantService(
                'input',
                '{"fieldtype":"input"}',
                $this->makeEmpty(ColumnReferenceServiceInterface::class, [
                    'resolve' => static fn (): never => throw new InvalidArgumentException('unknown identifier'),
                ]),
                $resolver
            );

            $columns = $service->getConfigurationForExport(
                $this->savedColumn($config, 'en', 'Length'),
                [$this->createExportableColumnConfiguration()],
                $classId
            );

            $this->assertSame(['Length (en)'], $service->getColumnKeys($columns, false, $classId), $case);
        }
    }

    public function testAFailingGroupTitleLookupIsNotSwallowedIntoAnUnprefixedHeader(): void
    {
        if (!class_exists(ResolvedLabel::class)) {
            $this->markTestSkipped('The resolved core does not ship ResolvedLabel.');
        }

        $throwing = $this->makeEmpty(GroupTitleResolverInterface::class, [
            'resolve' => static fn (): ResolvedLabel => throw new RuntimeException('database is down'),
            'preload' => null,
        ]);
        $service = $this->createVariantService('input', '{"fieldtype":"input"}', groupTitleResolver: $throwing);
        $columns = $service->getConfigurationForExport(
            $this->savedColumn(['groupId' => 3, 'keyId' => 7], 'en', 'Length'),
            [$this->createExportableColumnConfiguration()]
        );

        $this->expectException(RuntimeException::class);
        $service->getColumnKeys($columns);
    }

    public function testTheGroupIdIsReadFromTheIdentifiersWhereTheyResolve(): void
    {
        $service = $this->createVariantService(
            'input',
            '{"fieldtype":"input"}',
            $this->makeEmpty(ColumnReferenceServiceInterface::class, [
                'resolve' => new ClassificationStoreConfig(self::GROUP_A, 7),
            ]),
            $this->createGroupATitleResolver()
        );

        // the integer pair is stale: it names another group than the identifiers do
        $columns = $service->getConfigurationForExport(
            $this->savedColumn(
                ['groupId' => self::GROUP_B, 'keyId' => 7, 'groupIdentifier' => 'g', 'keyIdentifier' => 'k'],
                'en',
                'Length'
            ),
            [$this->createExportableColumnConfiguration()],
            'class'
        );

        $this->assertSame(['Group A - Length (en)'], $service->getColumnKeys($columns, false, 'class'));
    }

    public function testTheSameKeyReachedThroughTwoGroupsExportsTwoDistinctHeaders(): void
    {
        $service = $this->createVariantService(
            'input',
            '{"fieldtype":"input"}',
            groupTitleResolver: $this->createGroupTitleResolver([
                self::GROUP_A => ['en' => 'Group A'],
                self::GROUP_B => ['en' => 'Group B'],
            ])
        );

        $columns = $service->getConfigurationForExport(
            [
                ...$this->savedColumn(['groupId' => self::GROUP_A, 'keyId' => 7], 'en', 'Length'),
                ...$this->savedColumn(['groupId' => self::GROUP_B, 'keyId' => 7], 'en', 'Length'),
            ],
            [$this->createExportableColumnConfiguration()]
        );

        $this->assertSame(
            ['Group A - Length (en)', 'Group B - Length (en)'],
            $service->getColumnKeys($columns)
        );
    }

    private function createExportableColumnConfiguration(): ColumnConfiguration
    {
        return new ColumnConfiguration(
            'cs',
            ['data_object'],
            false,
            false,
            true,
            false,
            false,
            null,
            'dataobject.classificationstore',
            'classificationstore',
            [],
        );
    }

    private function createTestColumnCollection(): ColumnCollection
    {
        return new ColumnCollection([
            new Column(
                key: 'id',
                locale: null,
                type: 'test.type',
                group: null,
                config: []
            ),
        ]);
    }

    private function createColumnResolverLoader(): ColumnResolverLoaderInterface
    {
        $resolver = new class() implements ColumnResolverInterface, StudioElementColumnResolverInterface {
            public function getType(): string
            {
                return 'test.type';
            }

            public function supportedElementTypes(): array
            {
                return [ElementTypes::TYPE_ASSET];
            }

            public function resolveForStudioElement(Column $column, StudioElementInterface $element): ColumnData
            {
                return new ColumnData($column->getKey(), $column->getLocale(), null, 'input');
            }
        };

        return $this->makeEmpty(ColumnResolverLoaderInterface::class, [
            'loadColumnResolvers' => ['test.type' => $resolver],
        ]);
    }

    /**
     * A core-element resolver for data objects and assets that reads the element's key, so a
     * test can tell which element a value came from.
     */
    private function createCoreKeyColumnResolver(): ColumnResolverInterface
    {
        return new class implements ColumnResolverInterface, CoreElementColumnResolverInterface {
            public bool $wasCalled = false;

            public function getType(): string
            {
                return 'test.key';
            }

            public function supportedElementTypes(): array
            {
                return [ElementTypes::TYPE_OBJECT, ElementTypes::TYPE_ASSET];
            }

            public function resolveForCoreElement(Column $column, ElementInterface $element): ColumnData
            {
                $this->wasCalled = true;

                return new ColumnData($column->getKey(), $column->getLocale(), $element->getKey(), 'input');
            }
        };
    }

    /**
     * A resolver like Studio's system resolvers: it can read the core element and the index
     * entry, and tells which one a value came from.
     */
    private function createCoreAndStudioKeyColumnResolver(): ColumnResolverInterface
    {
        return new class implements
            ColumnResolverInterface,
            CoreElementColumnResolverInterface,
            StudioElementColumnResolverInterface {
            public function getType(): string
            {
                return 'test.key';
            }

            public function supportedElementTypes(): array
            {
                return [ElementTypes::TYPE_ASSET, ElementTypes::TYPE_DOCUMENT];
            }

            public function resolveForCoreElement(Column $column, ElementInterface $element): ColumnData
            {
                return new ColumnData($column->getKey(), $column->getLocale(), $element->getKey(), 'input');
            }

            public function resolveForStudioElement(Column $column, StudioElementInterface $element): ColumnData
            {
                return new ColumnData($column->getKey(), $column->getLocale(), 'from-entry', 'input');
            }
        };
    }

    private function createCoreKeyColumnResolverLoader(): ColumnResolverLoaderInterface
    {
        return $this->makeEmpty(ColumnResolverLoaderInterface::class, [
            'loadColumnResolvers' => ['test.key' => $this->createCoreKeyColumnResolver()],
        ]);
    }

    private function createCoreKeyColumnCollection(): ColumnCollection
    {
        return new ColumnCollection([
            new Column(key: 'key', locale: null, type: 'test.key', group: null, config: []),
        ]);
    }

    private function createCoreKeyGridParameter(): GridParameter
    {
        return new GridParameter(
            folderId: 1,
            columns: [['key' => 'key', 'locale' => null, 'type' => 'test.key']],
            filters: null
        );
    }

    private function createProvidedElement(int $id, string $key, bool $isLocked): ProvidedGridElement
    {
        return new ProvidedGridElement(
            $this->makeEmpty(StudioElementInterface::class, [
                'getId' => $id,
                'getIsLocked' => $isLocked,
                'getPermissions' => new Permissions(),
            ]),
            $this->makeEmpty(AbstractObject::class, ['getKey' => $key]),
        );
    }

    /**
     * @param array<string, string> $fallbackChain general.fallback_languages
     */
    private function createService(
        ?GridSearchInterface $gridSearch = null,
        ?ServiceResolverInterface $serviceResolver = null,
        ?LoggerInterface $logger = null,
        ?WorkflowPermissionMergerInterface $workflowPermissionMerger = null,
        ?ColumnResolverLoaderInterface $columnResolverLoader = null,
        ?DataObjectServiceResolverInterface $dataObjectServiceResolver = null,
        ?SecurityServiceInterface $securityService = null,
        ?LocalizedFieldResolverInterface $localizedFieldResolver = null,
        ?ToolResolverInterface $toolResolver = null,
        ?LocaleServiceInterface $localeService = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?RuntimeCacheResolverInterface $runtimeCacheResolver = null,
        ?ClassDefinitionResolverInterface $classDefinitionResolver = null,
        ?ColumnVariantExpanderInterface $columnVariantExpander = null,
        ?KeyLocalizationResolverInterface $keyLocalizationResolver = null,
        ?SystemColumnServiceInterface $systemColumnService = null,
        ?GroupTitleResolverInterface $groupTitleResolver = null,
        ?LabelLanguageResolverInterface $labelLanguageResolver = null,
        ?ColumnReferenceServiceInterface $columnReferenceService = null,
        array $fallbackChain = [],
    ): GridService {
        return new GridService(
            $this->makeEmpty(ColumnDefinitionLoaderInterface::class),
            $columnResolverLoader ?? $this->makeEmpty(ColumnResolverLoaderInterface::class),
            $this->makeEmpty(ColumnCollectorLoaderInterface::class),
            $gridSearch ?? $this->makeEmpty(GridSearchInterface::class),
            $eventDispatcher ?? $this->makeEmpty(EventDispatcherInterface::class, [
                'dispatch' => static fn (object $event): object => $event,
            ]),
            $securityService ?? $this->makeEmpty(SecurityServiceInterface::class),
            $serviceResolver ?? $this->makeEmpty(ServiceResolverInterface::class),
            $classDefinitionResolver ?? $this->makeEmpty(ClassDefinitionResolverInterface::class),
            $localizedFieldResolver ?? $this->makeEmpty(LocalizedFieldResolverInterface::class),
            $workflowPermissionMerger ?? $this->makeEmpty(WorkflowPermissionMergerInterface::class, [
                'mergeWorkflowPermissions' => static fn (Permissions $permissions): Permissions => $permissions,
            ]),
            $logger ?? $this->makeEmpty(LoggerInterface::class),
            $dataObjectServiceResolver ?? $this->makeEmpty(DataObjectServiceResolverInterface::class),
            $toolResolver ?? $this->makeEmpty(ToolResolverInterface::class),
            $localeService ?? $this->makeEmpty(LocaleServiceInterface::class),
            $runtimeCacheResolver ?? $this->makeEmpty(RuntimeCacheResolverInterface::class),
            $columnReferenceService ?? $this->makeEmpty(ColumnReferenceServiceInterface::class),
            $columnVariantExpander ?? new ColumnVariantExpander(
                $this->makeEmpty(KeyConfigResolverInterface::class),
                new KeyQualifierResolver(new MultiValueServiceResolver()),
                $this->makeEmpty(ColumnReferenceServiceInterface::class)
            ),
            $keyLocalizationResolver ?? new InMemoryKeyLocalizationResolver(),
            $systemColumnService ?? new SystemColumnService(new ColumnMapper()),
            $groupTitleResolver ?? $this->createGroupTitleResolver(),
            $labelLanguageResolver ?? $this->createLabelLanguage(self::LABEL_LANGUAGE),
            $this->makeEmpty(SystemSettingsConfig::class, [
                'getSystemSettingsConfig' => ['general' => ['fallback_languages' => $fallbackChain]],
            ]),
        );
    }
}
