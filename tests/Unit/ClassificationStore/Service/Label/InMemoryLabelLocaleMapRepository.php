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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Label;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\LabelLocaleMapRepositoryInterface;

/**
 * The map table as its contract describes it: one row per (storeId, canonicalColumn), a confirm
 * replacing the row that key already holds, and a forget of a key nothing holds doing nothing.
 *
 * @internal
 */
final class InMemoryLabelLocaleMapRepository implements LabelLocaleMapRepositoryInterface
{
    /**
     * @var array<int, array<string, array{sourceColumn: string, language: string}>>
     */
    private array $rows = [];

    /**
     * @var list<array{
     *     method: string,
     *     storeId: int,
     *     sourceColumn: ?string,
     *     canonicalColumn: string,
     *     language: ?string
     * }>
     */
    private array $calls = [];

    /**
     * {@inheritdoc}
     */
    public function getMap(int $storeId): array
    {
        $map = [];
        foreach ($this->rows[$storeId] ?? [] as $canonicalColumn => $row) {
            $map[$canonicalColumn] = $row['language'];
        }

        return $map;
    }

    /**
     * {@inheritdoc}
     */
    public function confirm(int $storeId, string $sourceColumn, string $canonicalColumn, string $language): void
    {
        $this->calls[] = [
            'method' => 'confirm',
            'storeId' => $storeId,
            'sourceColumn' => $sourceColumn,
            'canonicalColumn' => $canonicalColumn,
            'language' => $language,
        ];

        $this->rows[$storeId][$canonicalColumn] = ['sourceColumn' => $sourceColumn, 'language' => $language];
    }

    /**
     * {@inheritdoc}
     */
    public function forget(int $storeId, string $canonicalColumn): void
    {
        $this->calls[] = [
            'method' => 'forget',
            'storeId' => $storeId,
            'sourceColumn' => null,
            'canonicalColumn' => $canonicalColumn,
            'language' => null,
        ];

        unset($this->rows[$storeId][$canonicalColumn]);
    }

    /**
     * The source column last confirmed for the canonical one, which is what the row carries beside
     * the language and what {@see self::getMap()} does not report.
     */
    public function getSourceColumn(int $storeId, string $canonicalColumn): ?string
    {
        return $this->rows[$storeId][$canonicalColumn]['sourceColumn'] ?? null;
    }

    /**
     * @return list<array{
     *     method: string,
     *     storeId: int,
     *     sourceColumn: ?string,
     *     canonicalColumn: string,
     *     language: ?string
     * }>
     */
    public function getCalls(): array
    {
        return $this->calls;
    }
}
