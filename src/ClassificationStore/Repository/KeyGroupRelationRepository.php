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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception as DBALException;
use Pimcore\Bundle\StaticResolverBundle\Db\DbResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyLocalizationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\SearchHelperServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\CollectionParametersInterface;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig\Dao as GroupConfigDao;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig\Dao as KeyConfigDao;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation\Dao as KeyGroupRelationDao;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation\Listing;
use function array_unique;
use function array_values;
use function count;
use function is_string;
use function sprintf;
use function trim;

/**
 * @internal
 */
final readonly class KeyGroupRelationRepository implements KeyGroupRelationRepositoryInterface
{
    /**
     * Every column, rather than a named list: `composer.json` allows a core whose
     * `classificationstore_keys` has no `localized` column, and naming the column would fail against
     * one of those instead of reporting that no key states a flag. This is the single statement the
     * per-row `KeyConfig::getById()` calls collapse into, and it reads the same rows those did.
     */
    private const string KEY_QUERY = 'SELECT * FROM `%s` WHERE `id` IN (?)';

    /**
     * One row per key: the key's assignment in the lowest-numbered group it is assigned to inside the
     * same scope. `classificationstore_relations` has no surrogate key - (groupId, keyId) is its
     * primary key - so the lowest groupId names exactly one row per key and needs no tie-break.
     *
     * The subquery names the same tables rather than aliases of them, so the scope's own condition
     * can be repeated inside it verbatim: unqualified or not, the names resolve to the subquery's
     * own FROM.
     *
     * %1$s = the relations table, %2$s = the FROM list, %3$s = the WHERE of the scope plus the joins.
     */
    private const string DISTINCT_KEYS_CONDITION = '(%1$s.keyId, %1$s.groupId) IN '
        . '(SELECT %1$s.keyId, MIN(%1$s.groupId) FROM %2$s WHERE %3$s GROUP BY %1$s.keyId)';

    private const string TITLE_COLUMN = 'title';

    private const string NAME_COLUMN = 'name';

    private const string TYPE_COLUMN = 'type';

    private const string DEFINITION_COLUMN = 'definition';

    public function __construct(
        private GroupConfigRepositoryInterface $groupConfigRepository,
        private SearchHelperServiceInterface $searchHelperService,
        private DbResolverInterface $dbResolver,
        private KeyLocalizationResolverInterface $keyLocalizationResolver,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getPaginatedKeyGroupRelationByStore(
        int $storeId,
        CollectionParametersInterface $collectionParameters,
        ?array $groupIds = null,
        ?string $searchTerm = null,
        bool $distinctKeys = false
    ): array {
        $listing = $this->getBaseListing($storeId, $groupIds, $searchTerm, $distinctKeys);
        $listing->setOffset($this->getOffset($collectionParameters));
        $listing->setLimit($collectionParameters->getPageSize());

        return $listing->getList();
    }

    public function getCountByStoreId(
        int $storeId,
        ?array $groupIds = null,
        ?string $searchTerm = null,
        bool $distinctKeys = false
    ): int {
        return $this->getBaseListing($storeId, $groupIds, $searchTerm, $distinctKeys)->count();
    }

    /**
     * {@inheritdoc}
     */
    public function getByGroupIds(array $groupIds): array
    {
        if (empty($groupIds)) {
            return [];
        }

        $listing = new Listing();
        $this->applyGroupKeyOrder($listing);
        $this->applyGroupIdsFilter($listing, $groupIds);

        return $listing->load();
    }

    /**
     * {@inheritdoc}
     */
    public function getKeyConfigs(array $keyIds): array
    {
        $keyIds = array_values(array_unique($keyIds));

        if (empty($keyIds)) {
            return [];
        }

        try {
            $rows = $this->dbResolver->get()->fetchAllAssociative(
                sprintf(self::KEY_QUERY, KeyConfigDao::TABLE_NAME_KEYS),
                [$keyIds],
                [ArrayParameterType::INTEGER]
            );
        } catch (DBALException $e) {
            throw new DatabaseException(
                'Failed to read the key configurations of the keys: ' . $e->getMessage(),
                $e
            );
        }

        $keyConfigs = [];

        foreach ($rows as $row) {
            $keyConfigs[(int) $row['id']] = $this->toKeyConfig($row);
        }

        return $keyConfigs;
    }

    /**
     * The row as the key configuration model, carrying only what a listing page resolves against:
     * the identity, the name and the title the label chain ends on, the `localized` flag, and the type and
     * `definition` blob a qualifier declaration is resolved from.
     *
     * A column the row does not carry is not written, so a core without it leaves the model's own
     * default standing rather than failing the page.
     *
     * @param array<string, mixed> $row
     */
    private function toKeyConfig(array $row): KeyConfig
    {
        $keyConfig = new KeyConfig();
        $keyConfig->setId((int) $row['id']);

        $name = $row[self::NAME_COLUMN] ?? null;
        if (is_string($name)) {
            $keyConfig->setName($name);
        }

        $title = $row[self::TITLE_COLUMN] ?? null;
        if (is_string($title)) {
            $keyConfig->setTitle($title);
        }

        $localized = $row[KeyLocalizationResolverInterface::LOCALIZED_COLUMN] ?? null;
        $this->keyLocalizationResolver->setLocalized($keyConfig, $localized === null ? null : (bool) $localized);

        // the two a qualifier declaration is resolved from; without them the page reports no variants
        $type = $row[self::TYPE_COLUMN] ?? null;
        if (is_string($type)) {
            $keyConfig->setType($type);
        }

        $definition = $row[self::DEFINITION_COLUMN] ?? null;
        if (is_string($definition)) {
            $keyConfig->setDefinition($definition);
        }

        return $keyConfig;
    }

    private function getBaseListing(
        int $storeId,
        ?array $groupIds = null,
        ?string $searchTerm = null,
        bool $distinctKeys = false
    ): Listing {
        $groupIds = array_map(
            static fn ($group) => $group->getId(),
            $this->groupConfigRepository->getAllGroupsByStore($storeId, $groupIds)
        );

        $listing = new Listing();
        $this->applyStoreKeyOrder($listing);
        $this->applyGroupIdsFilter($listing, $groupIds);

        $this->searchHelperService->applyKeyGroupRelationSearchFilter($listing, $searchTerm);

        if ($distinctKeys) {
            $this->applyDistinctKeysFilter($listing, $groupIds, $searchTerm);
        }

        return $listing;
    }

    /**
     * Restricts the listing to one row per key, so LIMIT pages over keys and COUNT(*) counts keys.
     *
     * The scope is built a second time and its condition repeated inside the subquery: a
     * representative picked out of the unscoped table could be a row the outer filter then drops,
     * which would take the key out of a listing it belongs in. Its parameters are handed over again
     * for the same reason - the condition, and so its placeholders, occur twice.
     *
     * @param int[] $groupIds
     */
    private function applyDistinctKeysFilter(Listing $listing, array $groupIds, ?string $searchTerm): void
    {
        $scope = new Listing();
        $this->applyGroupIdsFilter($scope, $groupIds);
        $this->searchHelperService->applyKeyGroupRelationSearchFilter($scope, $searchTerm);

        $from = KeyGroupRelationDao::TABLE_NAME_RELATIONS . ', ' . KeyConfigDao::TABLE_NAME_KEYS;
        $where = KeyGroupRelationDao::TABLE_NAME_RELATIONS . '.keyId = ' . KeyConfigDao::TABLE_NAME_KEYS . '.id';

        // the search condition names the group table, so the subquery has to declare it as well
        if ($scope->getResolveGroupName()) {
            $from .= ', ' . GroupConfigDao::TABLE_NAME_GROUPS;
            $where .= ' AND ' . GroupConfigDao::TABLE_NAME_GROUPS . '.id = '
                . KeyGroupRelationDao::TABLE_NAME_RELATIONS . '.groupId';
        }

        $condition = trim($scope->getCondition());
        if ($condition !== '') {
            $where = $condition . ' AND ' . $where;
        }

        $listing->addConditionParam(
            sprintf(self::DISTINCT_KEYS_CONDITION, KeyGroupRelationDao::TABLE_NAME_RELATIONS, $from, $where),
            $scope->getConditionVariables()
        );
    }

    private function applyGroupKeyOrder(Listing $listing): void
    {
        $listing->setOrderKey(['sorter', 'id']);
        $listing->setOrder(['ASC', 'ASC']);
    }

    private function applyStoreKeyOrder(Listing $listing): void
    {
        $listing->setOrderKey(['groupId', 'sorter', 'id']);
        $listing->setOrder(['ASC', 'ASC', 'ASC']);
    }

    private function applyGroupIdsFilter(Listing $list, array $groupIds): void
    {
        if (empty($groupIds)) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
        $list->addConditionParam('groupID IN ('. $placeholders .')', $groupIds);
    }

    private function getOffset(CollectionParametersInterface $collectionParameters): int
    {
        return ($collectionParameters->getPage() - 1) * $collectionParameters->getPageSize();
    }
}
