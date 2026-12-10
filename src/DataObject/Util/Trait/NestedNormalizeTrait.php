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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait;

use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\BlockAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\FieldCollectionsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\LocalizedFieldsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\UserInterface;

/**
 * Normalizes a child of a container (field collection, block) for a given user, so that nested localized fields
 * resolve the languages for that user instead of the current one (callers without a Studio session, e.g. the portal).
 * Without a user, the child is normalized as before.
 *
 * @internal
 */
trait NestedNormalizeTrait
{
    private function normalizeNestedValue(
        DataAdapterServiceInterface $dataAdapterService,
        DataServiceInterface $dataService,
        mixed $value,
        Data $fieldDefinition,
        ?UserInterface $user
    ): mixed {
        if ($user === null) {
            return $dataService->getNormalizedValue($value, $fieldDefinition);
        }

        $adapter = $dataAdapterService->tryDataAdapter($fieldDefinition->getFieldType());
        if ($adapter instanceof LocalizedFieldsAdapter
            || $adapter instanceof FieldCollectionsAdapter
            || $adapter instanceof BlockAdapter
        ) {
            return $adapter->normalize($value, $fieldDefinition, $user);
        }

        return $dataService->getNormalizedValue($value, $fieldDefinition);
    }
}
