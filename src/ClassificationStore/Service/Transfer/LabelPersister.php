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

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Model\DataObject\Classificationstore\Label;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;

/**
 * @internal
 */
final readonly class LabelPersister implements LabelPersisterInterface
{
    /**
     * {@inheritdoc}
     */
    public function persist(
        LabelEntityType $entityType,
        int $entityId,
        string $language,
        ?string $title,
        ?string $description,
    ): void {
        $label = new Label();
        $label->setEntityType($entityType);
        $label->setEntityId($entityId);

        try {
            // the model refuses a language too long for its column rather than letting it truncate
            $label->setLanguage($language);
            $label->setTitle($title);
            $label->setDescription($description);
            $label->save();
        } catch (Exception $e) {
            throw new ElementSavingFailedException($entityId, $e->getMessage(), $e);
        }
    }
}
