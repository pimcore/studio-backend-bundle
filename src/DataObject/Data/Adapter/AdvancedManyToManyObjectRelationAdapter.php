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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter;

use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\RelationDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\TargetRefusalServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\RelationMetadataTrait;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\TargetIdTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyObjectRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function array_filter;
use function array_values;
use function in_array;
use function is_array;

/**
 * @internal
 */
#[AutoconfigureTag(DataAdapterLoaderInterface::ADAPTER_TAG)]
final readonly class AdvancedManyToManyObjectRelationAdapter implements SetterDataInterface, DataNormalizerInterface
{
    use RelationMetadataTrait;
    use TargetIdTrait;

    public function __construct(
        private ConcreteObjectResolverInterface $concreteObjectResolver,
        private RelationDataServiceInterface $relationDataService,
        private TargetRefusalServiceInterface $targetRefusalService,
    ) {
    }

    public function getDataForSetter(
        Concrete $element,
        Data $fieldDefinition,
        string $key,
        array $data,
        UserInterface $user,
        ?FieldContextData $contextData = null,
        bool $isPatch = false
    ): ?array {
        $relationData = $this->relationDataService->getSetterData(
            $element,
            $fieldDefinition,
            $this,
            $isPatch,
            $data[$key],
            $contextData,
            true
        );
        if ($relationData === null) {
            return null;
        }

        return $this->buildObjectRelationsMetadata($relationData, $fieldDefinition, $key);
    }

    public function normalize(
        mixed $value,
        Data $fieldDefinition
    ): ?array {
        if (!is_array($value)) {
            return null;
        }

        return $this->relationDataService->getAdvancedRelationElementsData(
            array_values(array_filter(
                $value,
                static fn (mixed $relation) => $relation instanceof ObjectMetadata
            ))
        );
    }

    private function buildObjectRelationsMetadata(array $relationData, Data $fieldDefinition, string $key): array
    {
        if (!$fieldDefinition instanceof AdvancedManyToManyObjectRelation) {
            return [];
        }

        $relationsMetadata = [];
        foreach ($relationData as $relation) {
            $elementData = is_array($relation) ? ($relation['element'] ?? null) : $relation;
            if ($this->namesNoTarget($elementData)) {
                continue;
            }

            $object = $this->findTarget($elementData, $fieldDefinition);
            if ($object === null) {
                $this->targetRefusalService->refuse($key, $elementData);

                continue;
            }

            $fieldName = $fieldDefinition->getName();
            $relationsMetadata[] = $this->addRelationMetadata(
                $object,
                $relation['data'],
                new ObjectMetadata($fieldName, $fieldDefinition->getColumnKeys(), $object)
            );
        }

        return $relationsMetadata;
    }

    private function findTarget(mixed $elementData, AdvancedManyToManyObjectRelation $fieldDefinition): ?Concrete
    {
        $id = $this->toTargetId($elementData['id'] ?? null);
        $type = $elementData['type'] ?? null;
        if ($id === null || !in_array($type, [ElementTypes::TYPE_OBJECT, ElementTypes::TYPE_DATA_OBJECT], true)) {
            return null;
        }

        $object = $this->concreteObjectResolver->getById($id);

        return $object?->getClassName() === $fieldDefinition->getAllowedClassId() ? $object : null;
    }
}
