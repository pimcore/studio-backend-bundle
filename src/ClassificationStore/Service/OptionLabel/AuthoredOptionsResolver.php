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

use JsonException;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyOptionsResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabelLocalizerInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Throwable;
use function is_array;
use function json_decode;

/**
 * @internal
 */
final readonly class AuthoredOptionsResolver implements AuthoredOptionsResolverInterface
{
    public function __construct(
        private ServiceResolverInterface $serviceResolver,
        private OptionLabelLocalizerInterface $optionLabelLocalizer,
        private KeyOptionsResolverInterface $keyOptionsResolver,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function authorsOwnOptions(KeyConfig $keyConfig): bool
    {
        $definition = $this->definitionOf($keyConfig);

        return $definition !== null && $this->optionLabelLocalizer->authorsOwnOptions($definition);
    }

    /**
     * {@inheritdoc}
     */
    public function declaredValues(KeyConfig $keyConfig): ?array
    {
        if (!$this->authorsOwnOptions($keyConfig)) {
            return null;
        }

        $options = $this->keyOptionsResolver->getOptions($keyConfig);

        if ($options === null) {
            return null;
        }

        $values = [];
        foreach ($options as $option) {
            $values[] = (string) $option->getValue();
        }

        return $values;
    }

    /**
     * The key's field definition, rebuilt from its stored blob the way
     * {@see \Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyOptionsResolver}
     * rebuilds it, or null where the blob is not one.
     */
    private function definitionOf(KeyConfig $keyConfig): ?Data
    {
        try {
            $decoded = json_decode($keyConfig->getDefinition(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        try {
            // core throws for a type it has no data class for, and a key's type is stored as sent
            return $this->serviceResolver->getFieldDefinitionFromJson($decoded, $keyConfig->getType());
        } catch (Throwable) {
            return null;
        }
    }
}
