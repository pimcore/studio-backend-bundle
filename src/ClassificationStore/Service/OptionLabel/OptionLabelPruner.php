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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyOptionsResolverInterface;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use function in_array;

/**
 * @internal
 */
final readonly class OptionLabelPruner implements OptionLabelPrunerInterface
{
    public function __construct(
        private AuthoredOptionsResolverInterface $authoredOptionsResolver,
        private KeyOptionsResolverInterface $keyOptionsResolver,
        private OptionLabelStorageInterface $optionLabelStorage,
    ) {
    }

    /**
     * {@inheritdoc}
     *
     * Only a key that authors its own options is pruned. A key whose options come from a provider
     * declares no vocabulary of its own to compare against, and a key switched over to one may be
     * switched back, so its rows are left alone rather than deleted on a toggle.
     */
    public function pruneRemovedValues(KeyConfig $keyConfig): void
    {
        if (!$this->authoredOptionsResolver->authorsOwnOptions($keyConfig)) {
            return;
        }

        $options = $this->keyOptionsResolver->getOptions($keyConfig);
        if ($options === null) {
            return;
        }

        $declared = [];
        foreach ($options as $option) {
            $declared[] = (string) $option->getValue();
        }

        $keyId = $keyConfig->getId();
        foreach ($this->optionLabelStorage->getByKey($keyId) as $stored) {
            $value = $stored->getOptionValue();
            if (in_array($value, $declared, true)) {
                continue;
            }

            $this->optionLabelStorage->remove($keyId, $value, $stored->getLanguage());
        }
    }
}
