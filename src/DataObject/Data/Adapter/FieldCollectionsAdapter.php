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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DetailDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SearchPreviewDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\NestedNormalizeTrait;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\ValidateObjectDataTrait;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\Factory;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function array_key_exists;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function sprintf;

/**
 * @internal
 */
#[AutoconfigureTag(DataAdapterLoaderInterface::ADAPTER_TAG)]
final readonly class FieldCollectionsAdapter implements
    SetterDataInterface,
    DataNormalizerInterface,
    DetailDataInterface,
    SearchPreviewDataInterface
{
    use NestedNormalizeTrait;
    use ValidateObjectDataTrait;

    /**
     * Marker for callers (e.g. the portal): a collection save keeps the stored languages of an item
     * the user may not edit, see keepItemLanguages()
     */
    public const bool KEEPS_ITEM_LANGUAGES = true;

    private const string TYPE_KEY = 'type';

    private const string DATA_KEY = 'data';

    /**
     * The stored item's position, sent back by callers (e.g. the portal) so a save can tell the items apart
     */
    private const string INDEX_KEY = 'index';

    public function __construct(
        private DataAdapterServiceInterface $dataAdapterService,
        private DataServiceInterface $dataService,
        private DefinitionResolverInterface $fieldCollectionDefinition,
        private Factory $modelFactory
    ) {
    }

    /**
     * @throws Exception|ValidationException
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
        $this->assertTypesAllowed($fieldDefinition, $fcData);
        $values = [];
        $storedItems = $this->getStoredItems($element, $fieldDefinition, $fcData);

        foreach ($fcData as $index => $collectionRaw) {
            $contextData = $this->createFieldContextData(
                $element,
                $fieldDefinition,
                $index,
                $collectionRaw[self::TYPE_KEY],
                $contextData
            );
            if (isset($storedItems[$index])) {
                $this->keepItemLanguages($contextData->getContextObject(), $storedItems[$index]);
            }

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
        Data $fieldDefinition,
        ?UserInterface $user = null
    ): ?array {
        if (!$value instanceof Fieldcollection) {
            return null;
        }

        $resultItems = [];
        $items = array_values($value->getItems());

        foreach ($items as $index => $item) {
            $type = $item->getType();
            $fieldCollectionDefinition = $this->fieldCollectionDefinition->getByKey($item->getType());
            if (!$fieldCollectionDefinition) {
                continue;
            }
            $resultItem = [self::TYPE_KEY => $type, self::INDEX_KEY => $index, self::DATA_KEY => []];

            foreach ($fieldCollectionDefinition->getFieldDefinitions() as $collectionFieldDefinition) {
                $getter = 'get' . ucfirst($collectionFieldDefinition->getName());
                $value = $item->$getter();
                $resultItem[self::DATA_KEY][$collectionFieldDefinition->getName()] =
                    $this->normalizeNestedValue(
                        $this->dataAdapterService,
                        $this->dataService,
                        $value,
                        $collectionFieldDefinition,
                        $user
                    );
            }

            $resultItems[] = $resultItem;
        }

        return $resultItems;
    }

    public function getDetailData(
        Concrete $object,
        mixed $value,
        Data $fieldDefinition,
        ?FieldContextData $contextData = null,
    ): ?array {
        return $this->normalize($value, $fieldDefinition, $contextData?->getUser());
    }

    /**
     * The core refuses a type outside the field's allowed types only when the field is stored, so a version or an
     * autosave draft would keep it. A sent item of another type is refused here, before its class is built.
     *
     * @throws ValidationException
     */
    private function assertTypesAllowed(Fieldcollections $fieldDefinition, array $fcData): void
    {
        $allowedTypes = $fieldDefinition->getAllowedTypes();
        foreach ($fcData as $collectionRaw) {
            $type = self::getSentValue($collectionRaw, self::TYPE_KEY);
            if (!is_string($type) || !in_array($type, $allowedTypes, true)) {
                throw new ValidationException(
                    sprintf(
                        'Fieldcollection of type %s is not allowed in field: %s',
                        is_string($type) ? $type : 'null',
                        $fieldDefinition->getName()
                    )
                );
            }
        }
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
     * The stored item of each sent item, keyed like the sent items, only where its identity is unambiguous, so no
     * language value moves to another item or outlives a deleted one: an item sent with its index (see normalize())
     * gets the stored item at that index; one sent without gets the stored item at its position, but only while the
     * sent items match the stored ones in count and type per position and no type occurs twice. A stored item is
     * given to one sent item at most and only to one of its own type.
     *
     * @return array<int|string, AbstractData>
     */
    private function getStoredItems(Concrete $element, Fieldcollections $fieldDefinition, array $fcData): array
    {
        $stored = $this->getValidFieldValue($element, $fieldDefinition->getName());
        if (!$stored instanceof Fieldcollection) {
            return [];
        }

        $storedItems = array_values($stored->getItems());
        $storedTypes = array_map(static fn (AbstractData $item) => $item->getType(), $storedItems);
        $sentTypes = array_map(
            static fn (mixed $collectionRaw) => self::getSentValue($collectionRaw, self::TYPE_KEY),
            array_values($fcData)
        );
        $matchByPosition = $storedTypes === $sentTypes && count(array_unique($sentTypes)) === count($sentTypes);

        $matched = [];
        $claimed = [];
        $position = 0;
        foreach ($fcData as $key => $collectionRaw) {
            $storedIndex = self::getStoredIndex($collectionRaw, $matchByPosition ? $position : null);
            $type = $sentTypes[$position++];
            $storedItem = $storedIndex === null ? null : $storedItems[$storedIndex] ?? null;
            if ($storedItem === null || isset($claimed[$storedIndex]) || $storedItem->getType() !== $type) {
                continue;
            }

            $claimed[$storedIndex] = true;
            $matched[$key] = $storedItem;
        }

        return $matched;
    }

    private static function getSentValue(mixed $collectionRaw, string $key): mixed
    {
        return is_array($collectionRaw) ? $collectionRaw[$key] ?? null : null;
    }

    /**
     * The index the sent item names, else its position when the items match by position, else null.
     */
    private static function getStoredIndex(mixed $collectionRaw, ?int $position): ?int
    {
        $sentIndex = self::getSentValue($collectionRaw, self::INDEX_KEY);

        return is_int($sentIndex) ? $sentIndex : $position;
    }

    /**
     * Seeds the fresh item with the stored item's localized fields, so the localized write only overwrites the
     * languages the user may edit and the others are kept instead of being dropped on save.
     */
    private function keepItemLanguages(mixed $item, AbstractData $storedItem): void
    {
        $definition = $this->fieldCollectionDefinition->getByKey($storedItem->getType());
        if (!$item instanceof AbstractData ||
            !$definition?->getFieldDefinition(LocalizedFieldsAdapter::LOCALIZED_FIELDS_KEY) instanceof Localizedfields
        ) {
            return;
        }

        $storedLocalizedField = $storedItem->get(LocalizedFieldsAdapter::LOCALIZED_FIELDS_KEY);
        if (!$storedLocalizedField instanceof Localizedfield) {
            return;
        }

        $storedLocalizedField->loadLazyData();
        $localizedField = clone $storedLocalizedField;
        // marks every kept language as dirty, the collection rewrites all of its items on save
        $localizedField->setItems($storedLocalizedField->getItems());
        $localizedField->setObject($item->getObject());
        $item->set(LocalizedFieldsAdapter::LOCALIZED_FIELDS_KEY, $localizedField);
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
        $collectionDef = $this->fieldCollectionDefinition->getByKey($collectionRaw[self::TYPE_KEY]);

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
