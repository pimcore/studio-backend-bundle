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

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\RelationDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\TargetRefusalServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\RelationMetadataTrait;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\TargetIdTrait;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function array_filter;
use function array_values;
use function is_array;

/**
 * @internal
 */
#[AutoconfigureTag(DataAdapterLoaderInterface::ADAPTER_TAG)]
final readonly class AdvancedManyToManyRelationAdapter implements SetterDataInterface, DataNormalizerInterface
{
    use ElementProviderTrait;
    use RelationMetadataTrait;
    use TargetIdTrait;

    public function __construct(
        private RelationDataServiceInterface $relationDataService,
        private ServiceResolverInterface $serviceResolver,
        private TargetRefusalServiceInterface $targetRefusalService
    ) {
    }

    /**
     * @throws Exception
     */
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

        return $this->buildRelationsMetadata($relationData, $fieldDefinition, $key);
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
                static fn (mixed $relation) => $relation instanceof ElementMetadata
            ))
        );
    }

    /**
     * @throws Exception
     */
    private function buildRelationsMetadata(array $relationData, Data $fieldDefinition, string $key): array
    {
        if (!$fieldDefinition instanceof AdvancedManyToManyRelation) {
            return [];
        }

        $relationsMetadata = [];
        foreach ($relationData as $relation) {
            $elementData = is_array($relation) ? ($relation['element'] ?? null) : $relation;
            if ($this->namesNoTarget($elementData)) {
                continue;
            }

            $element = $this->findTarget($elementData);
            if ($element === null) {
                $this->targetRefusalService->refuse($key, $elementData);

                continue;
            }

            $fieldName = $fieldDefinition->getName();
            $relationsMetadata[] = $this->addRelationMetadata(
                $element,
                $relation['data'],
                new ElementMetadata($fieldName, $fieldDefinition->getColumnKeys(), $element)
            );
        }

        return $relationsMetadata;
    }

    private function findTarget(mixed $elementData): ?ElementInterface
    {
        $id = $this->toTargetId($elementData['id'] ?? null);
        if ($id === null || empty($elementData['type'])) {
            return null;
        }

        try {
            return $this->getElement($this->serviceResolver, $elementData['type'], $id);
        } catch (NotFoundException) {
            return null;
        }
    }
}
