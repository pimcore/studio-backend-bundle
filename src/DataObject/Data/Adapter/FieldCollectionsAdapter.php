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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\FieldCollection\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SearchPreviewDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\ValidateObjectDataTrait;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData;
use Pimcore\Model\Factory;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function array_key_exists;
use function is_array;

/**
 * @internal
 */
#[AutoconfigureTag(DataAdapterLoaderInterface::ADAPTER_TAG)]
final readonly class FieldCollectionsAdapter implements
    SetterDataInterface,
    DataNormalizerInterface,
    SearchPreviewDataInterface
{
    use ValidateObjectDataTrait;

    private const string TYPE_KEY = 'type';

    private const string DATA_KEY = 'data';

    public function __construct(
        private DataAdapterServiceInterface $dataAdapterService,
        private DataServiceInterface $dataService,
        private DefinitionResolverInterface $fieldCollectionDefinition,
        private Factory $modelFactory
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
    ): ?Fieldcollection {
        if (!$fieldDefinition instanceof Fieldcollections) {
            return null;
        }

        $fcData = $data[$key];
        $values = [];

        foreach ($fcData as $index => $collectionRaw) {
            $contextData = $this->createFieldContextData(
                $element,
                $fieldDefinition,
                $index,
                $collectionRaw[self::TYPE_KEY],
                $contextData
            );

            $collectionData = $this->processCollectionRaw(
                $element,
                $user,
                $fieldDefinition,
                $collectionRaw,
                $isPatch,
                $contextData,
            );

            $contextObject = $contextData->getContextObject();
            if (!$contextObject instanceof AbstractData) {
                continue;
            }
            $contextObject->setValues($collectionData);
            $values[] = $contextObject;
        }

        return new Fieldcollection($values, $fieldDefinition->getName());
    }

    public function normalize(
        mixed $value,
        Data $fieldDefinition
    ): ?array {
        if (!$value instanceof Fieldcollection) {
            return null;
        }

        $resultItems = [];
        $items = $value->getItems();

        foreach ($items as $item) {
            $type = $item->getType();
            $fieldCollectionDefinition = $this->fieldCollectionDefinition->getByKey($item->getType());
            if (!$fieldCollectionDefinition) {
                continue;
            }
            $resultItem = [self::TYPE_KEY => $type, self::DATA_KEY => []];

            foreach ($fieldCollectionDefinition->getFieldDefinitions() as $collectionFieldDefinition) {
                $getter = 'get' . ucfirst($collectionFieldDefinition->getName());
                $value = $item->$getter();
                $resultItem[self::DATA_KEY][$collectionFieldDefinition->getName()] =
                    $this->dataService->getNormalizedValue($value, $collectionFieldDefinition);
            }

            $resultItems[] = $resultItem;
        }

        return $resultItems;
    }

    /**
     * @throws Exception
     */
    private function createFieldContextData(
        Concrete $element,
        Data $fieldDefinition,
        int $index,
        string $type,
        ?FieldContextData $contextData = null,
    ): FieldContextData {
        $fieldCollectionData = $this->createCollection($element, $fieldDefinition, $type, [], $index);

        return new FieldContextData($fieldCollectionData, $contextData?->getLanguage());
    }

    /**
     * @throws Exception
     */
    private function processCollectionRaw(
        Concrete $element,
        UserInterface $user,
        Data $fieldDefinition,
        array $collectionRaw,
        bool $isPatch,
        ?FieldContextData $contextData
    ): array {
        $collectionData = [];
        $blockElement = $collectionRaw['data'] ?? null;
        $collectionDef = Fieldcollection\Definition::getByKey($collectionRaw['type']);

        foreach ($collectionDef?->getFieldDefinitions() as $elementName => $fd) {
            $adapter = $this->dataAdapterService->tryDataAdapter($fd->getFieldType());
            if (!$adapter || !is_array($blockElement)) {
                continue;
            }
            if ($fd->getNoteditable()) {
                $this->keepExistingValue($element, $fieldDefinition, $contextData, $elementName, $collectionData);

                continue;
            }
            if (!array_key_exists($elementName, $blockElement)) {
                continue;
            }

            $value = $adapter->getDataForSetter(
                $element,
                $fd,
                $elementName,
                [$elementName => $blockElement[$elementName]],
                $user,
                $contextData,
                $isPatch,
            );
            if (!$this->validateEncryptedField($fieldDefinition, $value)) {
                continue;
            }

            $collectionData[$elementName] = $value;
        }

        return $collectionData;
    }

    /**
     * Read-only child fields are not written; the stored value of the same collection item is kept.
     */
    private function keepExistingValue(
        Concrete $element,
        Data $fieldDefinition,
        ?FieldContextData $contextData,
        string $childName,
        array &$collectionData
    ): void {
        $newItem = $contextData?->getContextObject();
        if (!$newItem instanceof AbstractData) {
            return;
        }

        $existing = $element->getValueForFieldName($fieldDefinition->getName());
        if (!$existing instanceof Fieldcollection) {
            return;
        }

        $existingItem = $existing->get($newItem->getIndex());
        if (!$existingItem instanceof AbstractData || $existingItem->getType() !== $newItem->getType()) {
            return;
        }

        $collectionData[$childName] = $existingItem->get($childName);
    }

    private function createCollection(
        Concrete $element,
        Data $fieldDefinition,
        string $collectionType,
        array $collectionData,
        int $index
    ): AbstractData {
        $collectionClass = '\\Pimcore\\Model\\DataObject\\Fieldcollection\\Data\\' . ucfirst($collectionType);
        /** @var AbstractData $collection */
        $collection = $this->modelFactory->build($collectionClass);
        $collection->setObject($element);
        $collection->setIndex($index);
        $collection->setFieldname($fieldDefinition->getName());
        $collection->setValues($collectionData);

        return $collection;
    }

    public function getPreviewFieldData(mixed $value, Data $fieldDefinition, array $data): array
    {
        return [];
    }
}
