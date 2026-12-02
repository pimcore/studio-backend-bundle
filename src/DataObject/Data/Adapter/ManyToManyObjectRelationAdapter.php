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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\LightweightDetailDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\LightweightInheritanceDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\InheritanceData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\RelationDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\TargetRefusalServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\TargetIdTrait;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\RelatedElementData;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function is_array;

/**
 * @internal
 */
#[AutoconfigureTag(DataAdapterLoaderInterface::ADAPTER_TAG)]
final readonly class ManyToManyObjectRelationAdapter implements
    SetterDataInterface,
    DataNormalizerInterface,
    LightweightDetailDataInterface,
    LightweightInheritanceDataInterface
{
    use TargetIdTrait;

    public function __construct(
        private RelationDataServiceInterface $relationDataService,
        private ConcreteObjectResolverInterface $concreteObjectResolver,
        private TargetRefusalServiceInterface $targetRefusalService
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
            $contextData
        );
        if ($relationData === null) {
            return null;
        }

        return $this->getRelationObjects($relationData, $key);
    }

    /**
     * @return RelatedElementData[]|null
     */
    public function getLightweightDetailData(
        Concrete $object,
        Data $fieldDefinition,
        string $key
    ): ?array {
        return $this->relationDataService->getLightweightRelationData($object, $fieldDefinition, $key);
    }

    public function getLightweightFieldInheritance(
        Concrete $object,
        Data $fieldDefinition,
        string $key,
        ?FieldContextData $contextData = null
    ): ?InheritanceData {
        return $this->relationDataService->getLightweightInheritanceData($object, $fieldDefinition, $key, $contextData);
    }

    /**
     * @return RelatedElementData[]|null
     */
    public function normalize(
        mixed $value,
        Data $fieldDefinition
    ): ?array {
        if (!is_array($value)) {
            return null;
        }

        return $this->relationDataService->getRelationElementsData($value);
    }

    private function getRelationObjects(array $relationData, string $fieldName): array
    {
        $objects = [];
        foreach ($relationData as $relation) {
            $id = $this->toTargetId($relation['id'] ?? null);
            $object = $id === null ? null : $this->concreteObjectResolver->getById($id);
            if ($object === null) {
                $this->targetRefusalService->refuse($fieldName, $relation);

                continue;
            }

            $objects[] = $object;
        }

        return $objects;
    }
}
