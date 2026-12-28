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

namespace Pimcore\Bundle\StudioBackendBundle\DataIndex\Hydrator\Asset;

use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Asset\SearchResult\AssetSearchResultItem;

/**
 * Returns the asset metadata for users with the view permission, and an empty list otherwise.
 *
 * @internal
 */
trait ViewableMetadataTrait
{
    private function getViewableMetaData(AssetSearchResultItem $item): array
    {
        if (!$item->getPermissions()->isView()) {
            return [];
        }

        return $item->getMetaData();
    }
}
