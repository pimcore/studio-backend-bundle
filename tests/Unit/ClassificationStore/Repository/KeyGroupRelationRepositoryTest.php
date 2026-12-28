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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Repository;

use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Pimcore\Bundle\StaticResolverBundle\Db\DbResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\GroupConfigRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\KeyGroupRelationRepository;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\SearchHelperService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\SearchHelperServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\CollectionParameters;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\InMemoryKeyLocalizationResolver;
use Pimcore\Bundle\StudioBackendBundle\Translation\Repository\TranslationRepositoryInterface;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use ReflectionProperty;
use function array_keys;
use function array_map;
use function strpos;
use function substr;

/**
 * @internal
 */
final class KeyGroupRelationRepositoryTest extends Unit
{
    use ListingDatabaseStubTrait;

    private const int STORE_ID = 1;

    private const int GROUP_ID = 7;

    /**
     * @var list<array{query: string, parameters: array<mixed>}>
     */
    private array $keyLocalizationQueries = [];

    public function _before(): void
    {
        $this->keyLocalizationQueries = [];
    }

    public function testGetByGroupIdsOrdersBySorterThenId(): void
    {
        // Equal sorters: without the id tie-break the order of these two keys is whatever the
        // storage engine happens to return.
        $this->stubDatabaseReturning([
            $this->createRow(keyId: 13, sorter: 0),
            $this->createRow(keyId: 11, sorter: 0),
        ]);

        $relations = $this->createRepository()->getByGroupIds([self::GROUP_ID]);

        $this->assertStringEndsWith(' ORDER BY `sorter` ASC, `id` ASC', $this->getExecutedQuery());
        $this->assertSame([13, 11], $this->getKeyIds($relations));
    }

    public function testGetPaginatedKeyGroupRelationByStoreOrdersByGroupSorterThenId(): void
    {
        $this->stubDatabaseReturning([
            $this->createRow(keyId: 13, sorter: 0),
            $this->createRow(keyId: 11, sorter: 0),
        ]);

        $relations = $this->createRepository()->getPaginatedKeyGroupRelationByStore(
            self::STORE_ID,
            new CollectionParameters(page: 2, pageSize: 2)
        );

        $query = $this->getExecutedQuery();
        $this->assertStringContainsString(' ORDER BY `groupId` ASC, `sorter` ASC, `id` ASC', $query);
        $this->assertStringEndsWith(' LIMIT 2,2', $query);
        $this->assertSame([13, 11], $this->getKeyIds($relations));
    }

    public function testGetPaginatedKeyGroupRelationByStoreKeepsItsOrderWithASearchTerm(): void
    {
        $this->stubDatabaseReturning([
            $this->createRow(keyId: 13, sorter: 0),
            $this->createRow(keyId: 11, sorter: 0),
        ]);

        $relations = $this->createRepository($this->createSearchHelperService())
            ->getPaginatedKeyGroupRelationByStore(
                self::STORE_ID,
                new CollectionParameters(page: 1, pageSize: 10),
                searchTerm: 'weight'
            );

        $query = $this->getExecutedQuery();
        $this->assertStringContainsString("name LIKE '%weight%'", $query);
        $this->assertStringContainsString(' ORDER BY `groupId` ASC, `sorter` ASC, `id` ASC', $query);
        $this->assertSame([13, 11], $this->getKeyIds($relations));
    }

    /**
     * The default is the relation listing it has always been: one row per (key, group), paged in SQL
     * with nothing deduplicating it.
     */
    public function testGetPaginatedKeyGroupRelationByStoreDeduplicatesNothingByDefault(): void
    {
        $this->stubDatabaseReturning([$this->createRow(keyId: 13, sorter: 0)]);

        $this->createRepository()->getPaginatedKeyGroupRelationByStore(
            self::STORE_ID,
            new CollectionParameters(page: 1, pageSize: 10)
        );

        $query = $this->getExecutedQuery();
        $this->assertStringNotContainsString('MIN(', $query);
        $this->assertStringNotContainsString('GROUP BY', $query);
        $this->assertSame([self::GROUP_ID], $this->getExecutedParameters());
    }

    /**
     * The dedup is a SQL restriction, so LIMIT still pages over deduplicated rows: doing it in PHP
     * after the page was cut is what splits one key across pages.
     */
    public function testGetPaginatedKeyGroupRelationByStorePicksOneRowPerKeyInSql(): void
    {
        $this->stubDatabaseReturning([$this->createRow(keyId: 13, sorter: 0)]);

        $this->createRepository()->getPaginatedKeyGroupRelationByStore(
            self::STORE_ID,
            new CollectionParameters(page: 1, pageSize: 10),
            distinctKeys: true
        );

        $query = $this->getExecutedQuery();
        $this->assertStringContainsString(
            '(classificationstore_relations.keyId, classificationstore_relations.groupId) IN '
            . '(SELECT classificationstore_relations.keyId, MIN(classificationstore_relations.groupId)',
            $query
        );
        $this->assertStringContainsString('GROUP BY classificationstore_relations.keyId', $query);
        $this->assertStringEndsWith(' LIMIT 10', $query);
    }

    /**
     * The representative is picked out of the rows the scope keeps, not out of the whole table:
     * picked unscoped it could be a row the outer filter drops, and the key would vanish from a
     * listing it belongs in. So the group restriction is bound twice, once per occurrence.
     */
    public function testDistinctKeysRepeatsTheGroupScopeInsideTheSubquery(): void
    {
        $this->stubDatabaseReturning([$this->createRow(keyId: 13, sorter: 0)]);

        $this->createRepository()->getPaginatedKeyGroupRelationByStore(
            self::STORE_ID,
            new CollectionParameters(page: 1, pageSize: 10),
            distinctKeys: true
        );

        $this->assertSame([self::GROUP_ID, self::GROUP_ID], $this->getExecutedParameters());
    }

    /**
     * The search term restricts the subquery as well, and the group table it joins is declared there
     * too - the condition names it, so the subquery has to carry it in its own FROM.
     */
    public function testDistinctKeysRepeatsTheSearchScopeInsideTheSubquery(): void
    {
        $this->stubDatabaseReturning([$this->createRow(keyId: 13, sorter: 0)]);

        $this->createRepository($this->createSearchHelperService())->getPaginatedKeyGroupRelationByStore(
            self::STORE_ID,
            new CollectionParameters(page: 1, pageSize: 10),
            searchTerm: 'weight',
            distinctKeys: true
        );

        $query = $this->getExecutedQuery();
        $subQuery = substr($query, (int) strpos($query, 'IN (SELECT'));
        $this->assertStringContainsString("classificationstore_keys.name LIKE '%weight%'", $subQuery);
        $this->assertStringContainsString(
            'FROM classificationstore_relations, classificationstore_keys, classificationstore_groups',
            $subQuery
        );
        $this->assertStringContainsString(
            'classificationstore_groups.id = classificationstore_relations.groupId',
            $subQuery
        );
    }

    /**
     * totalItems has to be the distinct key count, or the last page of the listing is empty and the
     * client's paging is off by however many keys sit in more than one group.
     */
    public function testGetCountByStoreIdCountsOneRowPerKeyWhenDeduplicating(): void
    {
        $this->stubDatabaseReturning([], totalCount: 3);

        $count = $this->createRepository()->getCountByStoreId(self::STORE_ID, distinctKeys: true);

        $this->assertSame(3, $count);
        $this->assertStringContainsString(
            'GROUP BY classificationstore_relations.keyId',
            $this->getExecutedCountQuery()
        );
        $this->assertSame([self::GROUP_ID, self::GROUP_ID], $this->getExecutedCountParameters());
    }

    public function testGetCountByStoreIdDeduplicatesNothingByDefault(): void
    {
        $this->stubDatabaseReturning([], totalCount: 5);

        $count = $this->createRepository()->getCountByStoreId(self::STORE_ID);

        $this->assertSame(5, $count);
        $this->assertStringNotContainsString('GROUP BY', $this->getExecutedCountQuery());
    }

    /**
     * The key configurations of a whole listing page in one statement, which is what keeps a cold
     * page of N keys from costing N reads of the key configuration.
     */
    public function testGetKeyConfigsReadsEveryKeyInOneStatement(): void
    {
        $keyLocalizationResolver = new InMemoryKeyLocalizationResolver();
        $repository = $this->createRepository(
            dbResolver: $this->stubKeyRowsReturning([
                ['id' => 11, 'name' => 'weight', 'title' => 'Weight', 'localized' => 1],
                ['id' => 12, 'name' => 'height', 'title' => '', 'localized' => 0],
                ['id' => 13, 'name' => 'depth', 'title' => 'Depth', 'localized' => null],
            ]),
            keyLocalizationResolver: $keyLocalizationResolver
        );

        $keyConfigs = $repository->getKeyConfigs([11, 12, 13, 11]);

        $this->assertSame([11, 12, 13], array_keys($keyConfigs));
        $this->assertSame('weight', $keyConfigs[11]->getName());
        $this->assertSame('Weight', $keyConfigs[11]->getTitle());
        $this->assertSame('', $keyConfigs[12]->getTitle());
        $this->assertTrue($keyLocalizationResolver->getLocalized($keyConfigs[11]));
        $this->assertFalse($keyLocalizationResolver->getLocalized($keyConfigs[12]));
        $this->assertNull($keyLocalizationResolver->getLocalized($keyConfigs[13]));

        $this->assertCount(1, $this->keyLocalizationQueries);
        $this->assertSame(
            'SELECT * FROM `classificationstore_keys` WHERE `id` IN (?)',
            $this->keyLocalizationQueries[0]['query']
        );
        // the duplicate is asked about once
        $this->assertSame([[11, 12, 13]], $this->keyLocalizationQueries[0]['parameters']);
    }

    /**
     * A key with no row - one the configuration no longer carries - is absent altogether, and a core
     * whose `classificationstore_keys` has neither the `localized` nor the `title` column reports
     * neither rather than failing: the statement names no column.
     */
    public function testGetKeyConfigsLeavesOutWhatTheKeysTableDoesNotCarry(): void
    {
        $keyLocalizationResolver = new InMemoryKeyLocalizationResolver();
        $repository = $this->createRepository(
            dbResolver: $this->stubKeyRowsReturning([['id' => 11, 'name' => 'weight']]),
            keyLocalizationResolver: $keyLocalizationResolver
        );

        $keyConfigs = $repository->getKeyConfigs([11, 12]);

        $this->assertSame([11], array_keys($keyConfigs));
        $this->assertNull($keyConfigs[11]->getTitle());
        $this->assertNull($keyLocalizationResolver->getLocalized($keyConfigs[11]));
    }

    /**
     * The page's qualifier declarations are resolved from the key's type and its `definition` blob, so a
     * key configuration built here without them reports no variants however the key is declared.
     */
    public function testGetKeyConfigsCarriesTheTypeAndDefinitionOfTheKey(): void
    {
        $definition = '{"variants":[{"name":"metric"}]}';
        $repository = $this->createRepository(dbResolver: $this->stubKeyRowsReturning([
            ['id' => 11, 'name' => 'length', 'type' => 'multiValue', 'definition' => $definition],
        ]));

        $keyConfig = $repository->getKeyConfigs([11])[11];

        $this->assertSame('multiValue', $keyConfig->getType());
        $this->assertSame($definition, $keyConfig->getDefinition());
    }

    /**
     * A core whose `classificationstore_keys` carries neither column: the statement names none, so the
     * model's own defaults stand rather than the page failing on a column that is not there.
     */
    public function testGetKeyConfigsLeavesTheTypeUnsetWhereTheRowCarriesNone(): void
    {
        $repository = $this->createRepository(dbResolver: $this->stubKeyRowsReturning([
            ['id' => 11, 'name' => 'length'],
        ]));

        $keyConfig = $repository->getKeyConfigs([11])[11];

        $this->assertFalse(
            (new ReflectionProperty($keyConfig, 'type'))->isInitialized($keyConfig),
            'an absent column is no type - reading it must stay the caller\'s decision, guard included'
        );
        $this->assertSame('[]', $keyConfig->getDefinition());
    }

    public function testGetKeyConfigsAsksNothingForAnEmptyPage(): void
    {
        $repository = $this->createRepository(dbResolver: $this->stubKeyRowsReturning([]));

        $this->assertSame([], $repository->getKeyConfigs([]));
        $this->assertSame([], $this->keyLocalizationQueries);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function stubKeyRowsReturning(array $rows): DbResolverInterface
    {
        $connection = $this->makeEmpty(Connection::class, [
            'fetchAllAssociative' => function (string $query, array $parameters = []) use ($rows): array {
                $this->keyLocalizationQueries[] = ['query' => $query, 'parameters' => $parameters];

                return $rows;
            },
        ]);

        return $this->makeEmpty(DbResolverInterface::class, ['get' => $connection]);
    }

    private function createRepository(
        ?SearchHelperServiceInterface $searchHelperService = null,
        ?DbResolverInterface $dbResolver = null,
        ?InMemoryKeyLocalizationResolver $keyLocalizationResolver = null
    ): KeyGroupRelationRepository {
        $groupConfig = (new GroupConfig())->setId(self::GROUP_ID);

        return new KeyGroupRelationRepository(
            $this->makeEmpty(GroupConfigRepositoryInterface::class, ['getAllGroupsByStore' => [$groupConfig]]),
            $searchHelperService ?? $this->makeEmpty(SearchHelperServiceInterface::class),
            $dbResolver ?? $this->makeEmpty(DbResolverInterface::class),
            $keyLocalizationResolver ?? new InMemoryKeyLocalizationResolver()
        );
    }

    private function createSearchHelperService(): SearchHelperService
    {
        return new SearchHelperService(
            $this->makeEmpty(TranslationRepositoryInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => static fn (): never => throw new UserNotFoundException(),
            ])
        );
    }

    /**
     * @param KeyGroupRelation[] $relations
     *
     * @return int[]
     */
    private function getKeyIds(array $relations): array
    {
        return array_map(static fn (KeyGroupRelation $relation): int => $relation->getKeyId(), $relations);
    }

    /**
     * @return array<string, mixed>
     */
    private function createRow(int $keyId, int $sorter): array
    {
        return [
            'keyId' => $keyId,
            'groupId' => self::GROUP_ID,
            'sorter' => $sorter,
            'name' => 'key' . $keyId,
            'description' => '',
            'type' => 'input',
            'definition' => '{"fieldtype":"input"}',
            'enabled' => 1,
            'mandatory' => 0,
        ];
    }
}
