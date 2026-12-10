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

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;

/**
 * @internal
 */
interface StoreLanguageStorageInterface
{
    /**
     * The distinct languages the label rows of one store's collections, groups, sub groups and keys
     * are stored in, ordered by language.
     *
     * The store entry itself is not a localized level and is left out. The read is one statement
     * whatever the store holds: a demo store has a dozen keys and an ETIM store has thousands, and
     * a statement per entity would make the picker cost one round trip per key.
     *
     * @return string[]
     *
     * @throws DatabaseException
     */
    public function getLanguages(int $storeId): array;
}
