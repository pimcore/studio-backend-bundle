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

namespace Pimcore\Bundle\StudioBackendBundle\Property\Hydrator;

use Pimcore\Bundle\StaticResolverBundle\Models\Property\Predefined\PredefinedResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Property\Schema\ElementProperty;
use Pimcore\Bundle\StudioBackendBundle\Property\Schema\PredefinedProperty;
use Pimcore\Bundle\StudioBackendBundle\Resolver\Element\ReferenceResolverInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Property;
use Pimcore\Model\Property\Predefined;

/**
 * @internal
 */
final readonly class PropertyHydrator implements PropertyHydratorInterface
{
    private const EXCLUDED_PROPERTIES = [
        'cid',
        'ctype',
        'cpath',
        'dao',
    ];

    public function __construct(
        private PredefinedResolverInterface $predefinedResolver,
        private ReferenceResolverInterface $referenceResolver,
        private ElementDataServiceInterface $elementDataService
    ) {
    }

    public function hydratePredefinedProperty(Predefined $property): PredefinedProperty
    {
        return new PredefinedProperty(
            $property->getId(),
            $property->getName(),
            $property->getDescription(),
            $property->getKey(),
            $property->getType(),
            $property->getData(),
            $property->getConfig(),
            $property->getCtype(),
            $property->getInheritable(),
            $property->getCreationDate(),
            $property->getModificationDate()
        );
    }

    public function hydrateElementProperty(Property $property): ElementProperty
    {
        $propertyData = $this->resolveData($property);

        return new ElementProperty(
            $propertyData['name'],
            $propertyData['modelData'] ?? $propertyData['data'],
            $propertyData['type'],
            $propertyData['inheritable'],
            $propertyData['inherited'],
            $propertyData['config'],
            $propertyData['predefinedName'] ?? 'Custom',
            $propertyData['description']
        );
    }

    private function resolveData(Property $property): array
    {
        $value = $property->getData();
        $data['modelData'] = match (true) {
            $value instanceof Document ||
            $value instanceof Asset ||
            $value instanceof AbstractObject => $this->resolveElementData($value),
            default => null,
        };

        return [
            ... $this->excludeProperties($property->getObjectVars()),
            ... $data,
            ... $this->resolvePredefinedPropertyData($property),
        ];
    }

    /**
     * Describes the referenced element only if the current user may view it.
     */
    private function resolveElementData(ElementInterface $element): array
    {
        if (!$this->elementDataService->getRelatedElementData($element)->getHasViewAccess()) {
            return [
                'path' => '',
                'id' => $element->getId(),
                'type' => '',
                'key' => '',
                'filename' => '',
                'fullPath' => '',
                'hasViewAccess' => false,
            ];
        }

        return [
            ...$this->referenceResolver->resolve($element),
            'hasViewAccess' => true,
        ];
    }

    private function excludeProperties(array $values): array
    {
        return array_diff_key($values, array_flip(self::EXCLUDED_PROPERTIES));
    }

    private function resolvePredefinedPropertyData(Property $property): array
    {
        $empty = ['config' => null, 'predefinedName' => null, 'description' => null];
        if (!$property->getName() || !$property->getType()) {
            return $empty;
        }

        $predefinedProperty = $this->predefinedResolver->getByKey($property->getName());
        if (!$predefinedProperty || $predefinedProperty->getType() !== $property->getType()) {
            return $empty;
        }

        return [
            'config' => $predefinedProperty->getConfig(),
            'predefinedName' => $predefinedProperty->getName(),
            'description' => $predefinedProperty->getDescription(),
        ];
    }
}
