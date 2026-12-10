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

/**
 * The one place this bundle writes an option label row, so everything above it runs without a
 * database - the same split {@see LabelPersisterInterface} makes for an entity label.
 *
 * @internal
 */
interface OptionLabelPersisterInterface
{
    /**
     * Writes the label of one option of one key in one language, replacing the row of those three
     * columns and leaving every other language of the same option where it is.
     *
     * @throws ElementSavingFailedException
     */
    public function persist(int $keyId, string $optionValue, string $language, string $label): void;
}
