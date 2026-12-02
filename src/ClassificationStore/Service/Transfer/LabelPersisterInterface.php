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

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;

/**
 * The one place this bundle writes a label row, so everything above it runs without a database.
 *
 * @internal
 */
interface LabelPersisterInterface
{
    /**
     * Writes the label of one entity in one language, replacing the row of the same three columns.
     *
     * @throws ElementSavingFailedException
     */
    public function persist(
        LabelEntityType $entityType,
        int $entityId,
        string $language,
        ?string $title,
        ?string $description,
    ): void;
}
