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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Db\Helper;
use function is_string;

/**
 * The map lives in a table beside the store configuration tables, where store configuration is kept.
 *
 * @internal
 */
final readonly class LabelLocaleMapRepository implements LabelLocaleMapRepositoryInterface
{
    public const string TABLE_NAME = 'classificationstore_label_locale_map';

    private const string STORE_COLUMN = 'storeId';

    private const string CANONICAL_COLUMN = 'canonicalColumn';

    private const string FAILURE = 'Failed to read the label locale map of the store: ';

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getMap(int $storeId): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT `' . self::CANONICAL_COLUMN . '`, `language` FROM `' . self::TABLE_NAME . '`'
                . ' WHERE `' . self::STORE_COLUMN . '` = ?',
                [$storeId]
            );
        } catch (DBALException $e) {
            throw new DatabaseException(self::FAILURE . $e->getMessage(), $e);
        }

        $map = [];
        foreach ($rows as $row) {
            $column = $row[self::CANONICAL_COLUMN] ?? null;
            $language = $row['language'] ?? null;

            if (is_string($column) && is_string($language)) {
                $map[$column] = $language;
            }
        }

        return $map;
    }

    /**
     * {@inheritdoc}
     */
    public function confirm(int $storeId, string $sourceColumn, string $canonicalColumn, string $language): void
    {
        try {
            Helper::upsert(
                $this->connection,
                self::TABLE_NAME,
                [
                    self::STORE_COLUMN => $storeId,
                    self::CANONICAL_COLUMN => $canonicalColumn,
                    'sourceColumn' => $sourceColumn,
                    'language' => $language,
                ],
                [self::STORE_COLUMN, self::CANONICAL_COLUMN]
            );
        } catch (DBALException $e) {
            throw new DatabaseException('Failed to record the label locale map entry: ' . $e->getMessage(), $e);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function forget(int $storeId, string $canonicalColumn): void
    {
        try {
            $this->connection->delete(self::TABLE_NAME, [
                self::STORE_COLUMN => $storeId,
                self::CANONICAL_COLUMN => $canonicalColumn,
            ]);
        } catch (DBALException $e) {
            throw new DatabaseException('Failed to drop the label locale map entry: ' . $e->getMessage(), $e);
        }
    }
}
