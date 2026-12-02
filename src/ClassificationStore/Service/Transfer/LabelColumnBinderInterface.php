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

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;

/**
 * @internal
 */
interface LabelColumnBinderInterface
{
    /**
     * Decides each label column against the store's confirmed map; a null store id has no map yet.
     *
     * @param list<string> $sourceColumns
     *
     * @throws DatabaseException
     */
    public function bind(?int $storeId, array $sourceColumns): LabelColumnBindings;
}
