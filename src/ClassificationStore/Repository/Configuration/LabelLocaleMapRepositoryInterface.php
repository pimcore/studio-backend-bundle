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

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;

/**
 * The confirmed binding of a store's imported label columns to system languages.
 *
 * @internal
 */
interface LabelLocaleMapRepositoryInterface
{
    /**
     * Every confirmed binding of the store, keyed by the canonical form of the source column.
     *
     * @return array<string, string>
     *
     * @throws DatabaseException
     */
    public function getMap(int $storeId): array;

    /**
     * Records that a person decided the column carries the language, replacing an earlier decision.
     *
     * @throws DatabaseException
     */
    public function confirm(int $storeId, string $sourceColumn, string $canonicalColumn, string $language): void;

    /**
     * Withdraws the decision about one column; the next import reports it unbound again.
     *
     * @throws DatabaseException
     */
    public function forget(int $storeId, string $canonicalColumn): void;
}
