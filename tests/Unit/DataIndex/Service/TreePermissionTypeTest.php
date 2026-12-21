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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\Permission\PermissionTypes;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Asset\AssetSearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\DataObject\DataObjectSearch;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\DataObject\DataObjectSearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Document\DocumentSearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\Asset\AssetSearchServiceInterface as IndexAssetSearchService;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\DataObject\DataObjectSearchServiceInterface as IndexDataObjectSearchService;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\Document\DocumentSearchServiceInterface as IndexDocumentSearchService;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\SearchProviderInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\AssetService;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\AssetSearchResult;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\DataObjectSearchResult;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\DocumentSearchResult;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Provider\AssetQueryProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Provider\DataObjectQueryProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Provider\DocumentQueryProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\AssetQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQuery;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DocumentQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Request\DataObjectParameters;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Request\ElementParameters;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\SearchIndexFilterInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\AssetSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\DataObjectSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\DocumentSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\Filter\TreePqlService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface as DataObjectDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\CreateServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Filter\Service\FilterServiceProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\WorkflowPermissionMergerInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\FactoryInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class TreePermissionTypeTest extends Unit
{
    public function testAssetTreeListsWithoutFilter(): void
    {
        $this->assertSame(PermissionTypes::LIST, $this->searchAssetsWith(null));
        $this->assertSame(PermissionTypes::LIST, $this->searchAssetsWith(''));
        $this->assertSame(PermissionTypes::LIST, $this->searchAssetsWith('   '));
    }

    public function testAssetTreeRequiresViewPermissionWithFilter(): void
    {
        $this->assertSame(PermissionTypes::VIEW, $this->searchAssetsWith('key like "a"'));
    }

    public function testDocumentTreeListsWithoutFilter(): void
    {
        $this->assertSame(PermissionTypes::LIST, $this->searchDocumentsWith(null));
        $this->assertSame(PermissionTypes::LIST, $this->searchDocumentsWith(''));
        $this->assertSame(PermissionTypes::LIST, $this->searchDocumentsWith('   '));
    }

    public function testDocumentTreeRequiresViewPermissionWithFilter(): void
    {
        $this->assertSame(PermissionTypes::VIEW, $this->searchDocumentsWith('key like "a"'));
    }

    public function testAssetFolderAggregationRunsAsCurrentUserWithViewPermission(): void
    {
        $this->assertFolderAggregationRunsWithView(
            ElementTypes::TYPE_ASSET,
            'createAssetSearch',
            AssetSearchInterface::class,
            IndexAssetSearchService::class
        );
    }

    public function testDataObjectFolderAggregationRunsAsCurrentUserWithViewPermission(): void
    {
        $this->assertFolderAggregationRunsWithView(
            ElementTypes::TYPE_DATA_OBJECT,
            'createDataObjectSearch',
            DataObjectSearchInterface::class,
            IndexDataObjectSearchService::class
        );
    }

    public function testDocumentFolderAggregationRunsAsCurrentUserWithViewPermission(): void
    {
        $this->assertFolderAggregationRunsWithView(
            ElementTypes::TYPE_DOCUMENT,
            'createDocumentSearch',
            DocumentSearchInterface::class,
            IndexDocumentSearchService::class
        );
    }

    public function testDataObjectTreeListsWithoutFilter(): void
    {
        $this->assertSame(PermissionTypes::LIST, $this->searchDataObjectsWith(null));
        $this->assertSame(PermissionTypes::LIST, $this->searchDataObjectsWith(''));
        $this->assertSame(PermissionTypes::LIST, $this->searchDataObjectsWith('   '));
    }

    public function testDataObjectTreeRequiresViewPermissionWithFilter(): void
    {
        $this->assertSame(PermissionTypes::VIEW, $this->searchDataObjectsWith('key like "a"'));
    }

    private function searchAssetsWith(?string $pqlQuery): PermissionTypes
    {
        $captured = [];
        $searchService = $this->createMock(AssetSearchServiceInterface::class);
        $searchService->method('searchAssets')->willReturnCallback(
            static function ($query, PermissionTypes $type = PermissionTypes::LIST) use (&$captured) {
                $captured[] = $type;

                return new AssetSearchResult([], 1, 10, 0);
            }
        );

        $this->createAssetService($searchService)->getAssets(new ElementParameters(pqlQuery: $pqlQuery));

        $this->assertCount(1, $captured);

        return $captured[0];
    }

    private function searchDataObjectsWith(?string $pqlQuery): PermissionTypes
    {
        $captured = [];
        $searchService = $this->createMock(DataObjectSearchServiceInterface::class);
        $searchService->method('searchDataObjects')->willReturnCallback(
            static function ($query, PermissionTypes $type = PermissionTypes::LIST) use (&$captured) {
                $captured[] = $type;

                return new DataObjectSearchResult([], 1, 10, 0);
            }
        );

        $this->createDataObjectService($searchService)->getDataObjects(
            new DataObjectParameters(pqlQuery: $pqlQuery)
        );

        $this->assertCount(1, $captured);

        return $captured[0];
    }

    private function searchDocumentsWith(?string $pqlQuery): PermissionTypes
    {
        $captured = [];
        $searchService = $this->createMock(DocumentSearchServiceInterface::class);
        $searchService->method('searchDocuments')->willReturnCallback(
            static function ($query, PermissionTypes $type = PermissionTypes::LIST) use (&$captured) {
                $captured[] = $type;

                return new DocumentSearchResult([], 1, 10, 0);
            }
        );

        $this->createDocumentService($searchService)->getDocuments(new ElementParameters(pqlQuery: $pqlQuery));

        $this->assertCount(1, $captured);

        return $captured[0];
    }

    private function assertFolderAggregationRunsWithView(
        string $elementType,
        string $createSearch,
        string $searchInterface,
        string $serviceInterface
    ): void {
        $user = new User();
        $calls = [];

        $search = $this->createMock($searchInterface);
        $search->expects($this->once())->method('setUser')->with($user);

        $searchProvider = $this->createMock(SearchProviderInterface::class);
        $searchProvider->method($createSearch)->willReturn($search);

        $indexService = $this->createMock($serviceInterface);
        $indexService->method('search')->willReturnCallback(
            static function ($search, PermissionTypes $type = PermissionTypes::LIST) use (&$calls) {
                $calls[] = $type;

                throw new RuntimeException('stop once the permission type has been recorded');
            }
        );

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);

        $service = new TreePqlService(
            $searchProvider,
            $elementType === ElementTypes::TYPE_ASSET
                ? $indexService
                : $this->createMock(IndexAssetSearchService::class),
            $elementType === ElementTypes::TYPE_DATA_OBJECT
                ? $indexService
                : $this->createMock(IndexDataObjectSearchService::class),
            $elementType === ElementTypes::TYPE_DOCUMENT
                ? $indexService
                : $this->createMock(IndexDocumentSearchService::class),
            new NullLogger(),
            $security,
        );

        $this->assertSame([], $service->getRelevantChildFolderKeys(1, 'key like "a"', $elementType));
        $this->assertSame([PermissionTypes::VIEW], $calls);
    }

    private function createSecurityService(): SecurityServiceInterface
    {
        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));

        return $security;
    }

    private function createFilterServiceProvider(string $interface): object
    {
        $filterService = $this->createMock(SearchIndexFilterInterface::class);
        $filterService->method('applyFilters')->willReturnArgument(0);

        $provider = $this->createMock($interface);
        $provider->method('create')->willReturn($filterService);

        return $provider;
    }

    private function createAssetService(AssetSearchServiceInterface $searchService): AssetService
    {
        $queryProvider = $this->createMock(AssetQueryProviderInterface::class);
        $queryProvider->method('createAssetQuery')->willReturn($this->createMock(AssetQueryInterface::class));

        return new AssetService(
            $queryProvider,
            $searchService,
            $this->createMock(AssetServiceResolverInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $this->createFilterServiceProvider(FilterServiceProviderInterface::class),
            $this->createSecurityService(),
            $this->createMock(ServiceResolverInterface::class),
            $this->createMock(WorkflowDetailsServiceInterface::class),
        );
    }

    private function createDocumentService(DocumentSearchServiceInterface $searchService): DocumentService
    {
        $queryProvider = $this->createMock(DocumentQueryProviderInterface::class);
        $queryProvider->method('createDocumentQuery')->willReturn($this->createMock(DocumentQueryInterface::class));

        return new DocumentService(
            $this->createMock(CreateServiceInterface::class),
            $this->createMock(DataServiceInterface::class),
            $queryProvider,
            $searchService,
            $this->createMock(DocumentServiceResolverInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $this->createFilterServiceProvider(FilterServiceProviderInterface::class),
            $this->createSecurityService(),
            $this->createMock(ServiceResolverInterface::class),
        );
    }

    private function createDataObjectService(DataObjectSearchServiceInterface $searchService): DataObjectService
    {
        $query = new DataObjectQuery(
            new DataObjectSearch(),
            $this->createMock(ClassDefinitionResolverInterface::class)
        );
        $queryProvider = $this->createMock(DataObjectQueryProviderInterface::class);
        $queryProvider->method('createDataObjectQuery')->willReturn($query);

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn(new Folder());

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn(new User());

        return new DataObjectService(
            $this->createMock(ClassDefinitionResolverInterface::class),
            $this->createMock(DataObjectDataServiceInterface::class),
            $queryProvider,
            $searchService,
            $this->createMock(DataObjectServiceResolverInterface::class),
            $this->createMock(FactoryInterface::class),
            $this->createFilterServiceProvider(FilterServiceProviderInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $security,
            $serviceResolver,
            $this->createMock(ElementSaveServiceInterface::class),
            $this->createMock(WorkflowPermissionMergerInterface::class),
        );
    }
}
