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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig\Dao as CollectionConfigDao;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig\Dao as GroupConfigDao;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig\Dao as KeyConfigDao;
use Pimcore\Model\DataObject\Classificationstore\Label\Dao as LabelDao;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig\Dao as SubGroupConfigDao;
use function array_fill;
use function count;
use function implode;
use function is_string;
use function sprintf;

/**
 * @internal
 */
final readonly class StoreLanguageStorage implements StoreLanguageStorageInterface
{
    /**
     * The localized levels, each paired with the table that scopes it to one store. The store level
     * is absent on purpose: it carries no labels.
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
    public function getLanguages(int $storeId): array
    {
        try {
            $languages = $this->connection->fetchFirstColumn(
                self::statement(),
                array_fill(0, count(self::SCOPED_LEVELS), $storeId)
            );
        } catch (DBALException $e) {
            throw new DatabaseException(
                'Failed to read the label languages of the store: ' . $e->getMessage(),
                $e
            );
        }

        $read = [];

        foreach ($languages as $language) {
            // a column this wide cannot answer with anything else, and a non-string is not a locale
            if (is_string($language) && $language !== '') {
                $read[] = $language;
            }
        }

        return $read;
    }

    /**
     * One statement: the store's entities are gathered per level and the labels are reached through
     * their primary key, so the cost follows the store's size rather than the label table's.
     */
    private static function statement(): string
    {
        $levels = [];

        foreach (self::SCOPED_LEVELS as $level => $table) {
            // the level is an enum case rather than input, so it is written as the literal it is
            $levels[] = sprintf(
                'SELECT \'%s\' AS `entityType`, `id` FROM `%s` WHERE `storeId` = ?',
                $level,
                $table
            );
        }

        return sprintf(
            'SELECT DISTINCT `l`.`language` FROM `%s` `l`'
            . ' INNER JOIN (%s) `e` ON `e`.`entityType` = `l`.`entityType` AND `e`.`id` = `l`.`entityId`'
            . ' ORDER BY `l`.`language`',
            LabelDao::TABLE_NAME_LABELS,
            implode(' UNION ALL ', $levels)
        );
    }
}
