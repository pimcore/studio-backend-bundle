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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;

/**
 * The option-label table as the authoring side writes it, mirroring
 * {@see \Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelStorageInterface}.
 *
 * @internal
 */
interface OptionLabelStorageInterface
{
    /**
     * Every stored option label of one key, ordered by option value and then by language.
     *
     * @return OptionLabel[]
     *
     * @throws DatabaseException
     */
    public function getByKey(int $keyId): array;

    /**
     * Stores the label of one option in one language, or removes the row where it carries no text:
     * a row saying nothing is not the same as the option having no translation, and only the second
     * is what "fall back again" means.
     *
     * The locale is stored as given - a label for one the installation has not enabled yet is kept
     * and simply not reached until it is - and only a locale too long for the column is refused.
     *
     * @throws ElementSavingFailedException
     * @throws InvalidArgumentException
     */
    public function write(int $keyId, string $optionValue, string $language, ?string $label): void;

    /**
     * Removes the label of one option in one language. Removing one that is not there is not an
     * error: the caller asked for the option to fall back, and it already does.
     *
     * @throws ElementSavingFailedException
     * @throws InvalidArgumentException
     */
    public function remove(int $keyId, string $optionValue, string $language): void;
}
