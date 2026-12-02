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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Model\DataObject\Classificationstore\Label\Dao as LabelDao;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel\Dao as OptionLabelDao;

/**
 * @internal
 */
final readonly class TransferLabelReader implements TransferLabelReaderInterface
{
    private const string FAILURE = 'Failed to read the stored labels: ';

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function readEntityLabels(LabelEntityType $entityType, array $entityIds): array
    {
        if ($entityIds === []) {
            return [];
        }

        $rows = $this->fetch(
            'SELECT `entityId`, `language`, `title`, `description` FROM `' . LabelDao::TABLE_NAME_LABELS . '`'
            . ' WHERE `entityType` = ? AND `entityId` IN (?) ORDER BY `entityId`, `language`',
            [$entityType->value, $entityIds],
            [1 => ArrayParameterType::INTEGER]
        );

        $labels = [];
        foreach ($rows as $row) {
            $title = $row['title'] ?? null;
            $description = $row['description'] ?? null;

            if ($title === null && $description === null) {
                continue;
            }

            $labels[(int) $row['entityId']][] = new ArtifactLabelText(
                (string) $row['language'],
                $title === null ? null : (string) $title,
                $description === null ? null : (string) $description
            );
        }

        return $labels;
    }

    /**
     * {@inheritdoc}
     */
    public function readOptionLabels(array $keyIds): array
    {
        if ($keyIds === []) {
            return [];
        }

        $rows = $this->fetch(
            'SELECT `keyId`, `optionValue`, `language`, `label` FROM `'
            . OptionLabelDao::TABLE_NAME_OPTION_LABELS . '`'
            . ' WHERE `keyId` IN (?) ORDER BY `keyId`, `optionValue`, `language`',
            [$keyIds],
            [0 => ArrayParameterType::INTEGER]
        );

        $optionLabels = [];
        foreach ($rows as $row) {
            if (($row['label'] ?? null) === null) {
                continue;
            }

            $optionLabels[(int) $row['keyId']][(string) $row['optionValue']][(string) $row['language']]
                = (string) $row['label'];
        }

        return $optionLabels;
    }

    /**
     * @param list<mixed> $parameters
     * @param array<int, ArrayParameterType> $types
     *
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseException
     */
    private function fetch(string $sql, array $parameters, array $types): array
    {
        try {
            return $this->connection->fetchAllAssociative($sql, $parameters, $types);
        } catch (DBALException $e) {
            throw new DatabaseException(self::FAILURE . $e->getMessage(), $e);
        }
    }
}
