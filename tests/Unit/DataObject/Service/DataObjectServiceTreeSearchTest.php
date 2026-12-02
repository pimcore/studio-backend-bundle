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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Service;

use Closure;
use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\DataObject\DataObjectSearch;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\DataObjectSearchResult;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Provider\DataObjectQueryProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQuery;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Request\DataObjectParameters;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\SearchIndexFilterInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\DataObjectSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Filter\Service\FilterServiceProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\WorkflowPermissionMergerInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowStateServiceInterface;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\FactoryInterface;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class DataObjectServiceTreeSearchTest extends Unit
{
    private const int PARENT_ID = 42;

    /**
     * Filters such as the tree PQL filter apply the permissions of the query's user, so the user has to be
     * set before the filters run.
     */
    public function testUserIsSetBeforeFiltersAreApplied(): void
    {
        $events = [];
        $user = new User();
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'setUser' => function ($queryUser) use (&$events, $user, &$query) {
                $this->assertSame($user, $queryUser);
                $events[] = 'setUser';

                return $query;
            },
        ]);

        // The parent lookup after filtering fails on purpose, only the order up to that point matters.
        $service = $this->createService(
            $user,
            null,
            $query,
            function () use (&$events, $query) {
                $events[] = 'applyFilters';

                return $query;
            },
        );

        try {
            $service->getDataObjects(new DataObjectParameters(parentId: 1));
            $this->fail('The parent lookup is expected to fail.');
        } catch (NotFoundException) {
            $this->assertSame(['setUser', 'applyFilters'], $events);
        }
    }

    public function testAppliesWorkflowStatesToTheTreeItems(): void
    {
        $query = new DataObjectQuery(new DataObjectSearch(), $this->makeEmpty(ClassDefinitionResolverInterface::class));
        $items = [];

        $service = new DataObjectService(
            $this->makeEmpty(ClassDefinitionResolverInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(DataObjectQueryProviderInterface::class, ['createDataObjectQuery' => $query]),
            $this->makeEmpty(DataObjectSearchServiceInterface::class, [
                'searchDataObjects' => new DataObjectSearchResult($items, 1, 10, 0),
            ]),
            $this->makeEmpty(DataObjectServiceResolverInterface::class),
            $this->makeEmpty(FactoryInterface::class),
            $this->makeEmpty(FilterServiceProviderInterface::class, [
                'create' => $this->makeEmpty(SearchIndexFilterInterface::class, ['applyFilters' => $query]),
            ]),
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => new User()]),
            $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => $this->makeEmpty(Folder::class, [
                    'getChildrenSortBy' => 'key',
                    'getChildrenSortOrder' => 'ASC',
                ]),
            ]),
            $this->makeEmpty(ElementSaveServiceInterface::class),
            $this->makeEmpty(WorkflowPermissionMergerInterface::class),
            $this->makeEmpty(WorkflowStateServiceInterface::class, [
                'applyVisibleStates' => Expected::once(function (iterable $elements, string $elementType) use ($items) {
                    $this->assertSame($items, $elements);
                    $this->assertSame(ElementTypes::TYPE_DATA_OBJECT, $elementType);
                }),
            ]),
        );

        $service->getDataObjects(new DataObjectParameters(parentId: 1));
    }

    public function testParentTheUserMayNotListIsAnsweredLikeAMissingOne(): void
    {
        $user = new User();

        $this->assertSame(
            $this->getNotFoundMessage($this->createService($user, null)),
            $this->getNotFoundMessage($this->createService($user, $this->createParent($user, false))),
        );
    }

    public function testParentTheUserMayListIsSearched(): void
    {
        $user = new User();
        $service = $this->createService($user, $this->createParent($user, true), search: $this->expectSearch());

        $service->getDataObjects(new DataObjectParameters(parentId: self::PARENT_ID));
    }

    /**
     * The root always exists, so a user without any workspace gets what the search returns for them.
     *
     * @dataProvider rootParameterProvider
     */
    public function testRootIsSearchedWithoutTheListRight(?int $parentId): void
    {
        $user = new User();
        $service = $this->createService($user, $this->createParent($user, false), search: $this->expectSearch());

        $service->getDataObjects(new DataObjectParameters(parentId: $parentId));
    }

    public static function rootParameterProvider(): array
    {
        return [
            'root as parent' => [1],
            'no parent' => [null],
        ];
    }

    private function expectSearch(): mixed
    {
        return Expected::once(static fn () => new DataObjectSearchResult([], 1, 50, 0));
    }

    private function getNotFoundMessage(DataObjectService $service): string
    {
        try {
            $service->getDataObjects(new DataObjectParameters(parentId: self::PARENT_ID));
        } catch (NotFoundException $exception) {
            return $exception->getMessage();
        }

        $this->fail('The parent is expected to be reported as not found.');
    }

    private function createParent(User $user, bool $list): Folder
    {
        // View is never granted: the folders above a user's workspace may be listed but not viewed.
        return $this->makeEmpty(Folder::class, [
            'isAllowed' => function (string $permission, User $checkedUser) use ($user, $list): bool {
                $this->assertSame($user, $checkedUser);

                return $permission === ElementPermissions::LIST_PERMISSION && $list;
            },
            'getChildrenSortBy' => 'key',
            'getChildrenSortOrder' => 'ASC',
        ]);
    }

    private function createService(
        User $user,
        ?Folder $parent,
        ?DataObjectQueryInterface $query = null,
        ?Closure $applyFilters = null,
        mixed $search = null,
    ): DataObjectService {
        $query ??= new DataObjectQuery(
            new DataObjectSearch(),
            $this->makeEmpty(ClassDefinitionResolverInterface::class),
        );

        return new DataObjectService(
            $this->makeEmpty(ClassDefinitionResolverInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(DataObjectQueryProviderInterface::class, ['createDataObjectQuery' => $query]),
            // Without a search expectation, the search index must not be queried at all.
            $this->makeEmpty(
                DataObjectSearchServiceInterface::class,
                ['searchDataObjects' => $search ?? Expected::never()],
            ),
            $this->makeEmpty(DataObjectServiceResolverInterface::class),
            $this->makeEmpty(FactoryInterface::class),
            $this->makeEmpty(FilterServiceProviderInterface::class, [
                'create' => $this->makeEmpty(SearchIndexFilterInterface::class, [
                    'applyFilters' => $applyFilters ?? static fn () => $query,
                ]),
            ]),
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => $user]),
            $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $parent]),
            $this->makeEmpty(ElementSaveServiceInterface::class),
            $this->makeEmpty(WorkflowPermissionMergerInterface::class),
            $this->makeEmpty(WorkflowStateServiceInterface::class),
        );
    }
}
