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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\ParameterType;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelDetail;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig\Dao as CollectionConfigDao;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig\Dao as GroupConfigDao;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig\Dao as KeyConfigDao;
use Pimcore\Model\DataObject\Classificationstore\Label\Dao as LabelDao;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig\Dao as SubGroupConfigDao;
use function is_string;
use function sprintf;

/**
 * @internal
 */
final readonly class EntityLabelReader implements EntityLabelReaderInterface
{
    /**
     * The levels a listing can page through, each paired with the table that scopes it to one
     * store. The store level is absent on purpose: a store is a single entity and has no listing.
     */
    private const array SCOPED_LEVELS = [
        LabelEntityType::Collection->value => CollectionConfigDao::TABLE_NAME_COLLECTIONS,
        LabelEntityType::Group->value => GroupConfigDao::TABLE_NAME_GROUPS,
        LabelEntityType::SubGroup->value => SubGroupConfigDao::TABLE_NAME_SUBGROUPS,
        LabelEntityType::Key->value => KeyConfigDao::TABLE_NAME_KEYS,
    ];

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getByEntities(int $storeId, LabelEntityType $entityType, array $entityIds): array
    {
        if ($entityIds === []) {
            return [];
        }

        try {
            $rows = $this->connection->fetchAllAssociative(
                self::statement($entityType),
                [$entityType->value, $storeId, $entityIds],
                [ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::INTEGER]
            );
        } catch (DBALException $e) {
            throw new DatabaseException(
                'Failed to read the labels of the store entities: ' . $e->getMessage(),
                $e
            );
        }

        $labels = [];

        foreach ($rows as $row) {
            $entityId = (int) $row['entityId'];
            // the entity is registered even where the outer join answered no label, so a store
            // holding nothing still answers a list per entity rather than leaving it out
            $labels[$entityId] ??= [];
            $language = $row['language'];

            if (is_string($language) && $language !== '') {
                $labels[$entityId][] = self::detail($language, $row['title'], $row['description']);
            }
        }

        return $labels;
    }

    private static function detail(string $language, mixed $title, mixed $description): LabelDetail
    {
        return new LabelDetail(
            $language,
            is_string($title) ? $title : null,
            is_string($description) ? $description : null
        );
    }

    /**
     * One statement: the entities named are taken from the table that scopes them to the store and
     * the labels are reached through the leading part of their primary key, so the cost is one
     * index lookup per row of the page whatever the label table holds.
     *
     * @throws InvalidArgumentException
     */
    private static function statement(LabelEntityType $entityType): string
    {
        $table = self::SCOPED_LEVELS[$entityType->value] ?? null;

        if ($table === null) {
            throw new InvalidArgumentException(sprintf(
                'Classification store entity type "%s" has no listing of its own and cannot be paged.',
                $entityType->value
            ));
        }

        return sprintf(
            'SELECT `e`.`id` AS `entityId`, `l`.`language`, `l`.`title`, `l`.`description`'
            . ' FROM `%s` `e`'
            . ' LEFT JOIN `%s` `l` ON `l`.`entityType` = ? AND `l`.`entityId` = `e`.`id`'
            . ' WHERE `e`.`storeId` = ? AND `e`.`id` IN (?)'
            . ' ORDER BY `e`.`id` ASC, `l`.`language` ASC',
            $table,
            LabelDao::TABLE_NAME_LABELS
        );
    }
}
