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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\DataObject\Classificationstore\Label;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;

/**
 * @internal
 */
interface LabelStorageInterface
{
    /**
     * Every stored label of one entity, ordered by language.
     *
     * @return Label[]
     *
     * @throws DatabaseException
     */
    public function getByEntity(LabelEntityType $entityType, int $entityId): array;

    /**
     * Stores the texts of one language, or removes the row where neither of them carries text:
     * a row saying nothing is not the same as the entity having no translation, and only the
     * second is what "fall back again" means.
     *
     * The locale is stored as given - a label for one the installation has not enabled yet is kept
     * and simply not reached until it is - and only a locale too long for the column is refused.
     *
     * @throws ElementSavingFailedException
     * @throws InvalidArgumentException
     */
    public function write(
        LabelEntityType $entityType,
        int $entityId,
        string $language,
        ?string $title,
        ?string $description,
    ): void;

    /**
     * Removes the label of one entity in one language. Removing one that is not there is not an
     * error: the caller asked for the language to fall back, and it already does.
     *
     * @throws ElementSavingFailedException
     * @throws InvalidArgumentException
     */
    public function remove(LabelEntityType $entityType, int $entityId, string $language): void;
}
