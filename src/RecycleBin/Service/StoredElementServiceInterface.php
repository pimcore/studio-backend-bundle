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

namespace Pimcore\Bundle\StudioBackendBundle\RecycleBin\Service;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Recyclebin\Item;

/**
 * @internal
 */
interface StoredElementServiceInterface
{
    /**
     * The element stored in a recycle bin item.
     *
     * @throws EnvironmentException
     */
    public function getStoredElement(Item $item): ElementInterface;

    /**
     * Core restores the stored elements with their original IDs. If one of them still exists, the restore would
     * overwrite (and rename) the live element instead of bringing back a deleted one, so it is refused.
     *
     * @throws EnvironmentException
     */
    public function validateNoLongerExists(int $itemId, Item $item, ElementInterface $element): void;
}
