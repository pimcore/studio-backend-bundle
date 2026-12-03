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
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;

/**
 * @internal
 */
final readonly class OptionLabelPersister implements OptionLabelPersisterInterface
{
    /**
     * {@inheritdoc}
     */
    public function persist(int $keyId, string $optionValue, string $language, string $label): void
    {
        $optionLabel = new OptionLabel();
        $optionLabel->setKeyId($keyId);

        try {
            // the model refuses a value or a language too long for its column rather than truncating
            $optionLabel->setOptionValue($optionValue);
            $optionLabel->setLanguage($language);
            $optionLabel->setLabel($label);
            $optionLabel->save();
        } catch (Exception $e) {
            throw new ElementSavingFailedException($keyId, $e->getMessage(), $e);
        }
    }
}
