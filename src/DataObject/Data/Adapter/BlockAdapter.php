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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DetailDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\BlockData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SearchPreviewDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\NestedNormalizeTrait;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\ValidateObjectDataTrait;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidDataTypeException;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Block;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\BlockElement;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData as FieldCollectionData;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function get_class;
use function is_array;

/**
 * @internal
 */
#[AutoconfigureTag(DataAdapterLoaderInterface::ADAPTER_TAG)]
final readonly class BlockAdapter implements
    SetterDataInterface,
    DataNormalizerInterface,
    DetailDataInterface,
    SearchPreviewDataInterface
{
    use NestedNormalizeTrait;
    use ValidateObjectDataTrait;

    public function __construct(
        private DataAdapterServiceInterface $dataAdapterService,
        private DataServiceInterface $dataService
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
        if (!$fieldDefinition instanceof Block) {
            return null;
        }

        $blockData = $data[$key] ?? null;
        if (!is_array($blockData)) {
            return null;
        }

        return $this->processBlockData($element, $user, $fieldDefinition, $blockData, $isPatch, $contextData);
    }

    public function normalize(
        mixed $value,
        Data $fieldDefinition,
        ?UserInterface $user = null
    ): ?array {
        if (!is_array($value)) {
            return null;
        }

        $resultItems = [];
        if (!$fieldDefinition instanceof Block) {
            throw new InvalidDataTypeException(Block::class, get_class($fieldDefinition));
        }
        $fieldDefinitions = $fieldDefinition->getFieldDefinitions();
        foreach ($value as $block) {
            $resultItem = [];

            /** @var BlockElement $fieldValue */
            foreach ($block as $key => $fieldValue) {
                $blockDefinition = $fieldDefinitions[$key];
                $resultItem[$key] = $this->normalizeNestedValue(
                    $this->dataAdapterService,
                    $this->dataService,
                    $fieldValue->getData(),
                    $blockDefinition,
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
     * @throws Exception
     */
    private function createFieldContextData(
        Concrete $element,
        Data $fieldDefinition,
        int $index,
        ?FieldContextData $contextData = null
    ): FieldContextData {
        $object = $contextData?->getContextObject() ?? $element;
        $data = $object->get($fieldDefinition->getName(), $contextData?->getLanguage())[$index] ?? [];

        return new FieldContextData(
            new BlockData(
                $data,
                [
                    'containerType' => 'block',
                    'classId' => $element->getClassId(),
                    'fieldname' => $fieldDefinition->getName(),
                    // items of a field collection are rebuilt without their stored values
                    'inRebuiltContainer' => $contextData?->getContextObject() instanceof FieldCollectionData,
                ]
            ),
            $contextData?->getLanguage()
        );
    }

    /**
     * @throws Exception
     */
    private function processBlockData(
        Concrete $element,
        UserInterface $user,
        Block $fieldDefinition,
        array $blockData,
        bool $isPatch,
        ?FieldContextData $contextData = null,
    ): array {
        $resultBlockData = [];
        foreach ($blockData as $index => $rawBlockElement) {
            $resultElement = $this->processBlockElement(
                $element,
                $user,
                $fieldDefinition,
                $rawBlockElement,
                $isPatch,
                $index,
                $contextData,
            );
            $resultBlockData[] = $resultElement;
        }

        return $resultBlockData;
    }

    /**
     * @throws Exception
     */
    private function processBlockElement(
        Concrete $element,
        UserInterface $user,
        Block $fieldDefinition,
        array $rawBlockElement,
        bool $isPatch,
        int $index,
        ?FieldContextData $contextData = null
    ): array {
        $resultElement = [];
        $fieldDefinitions = $fieldDefinition->getFieldDefinitions();
        $fieldContextData = $this->createFieldContextData($element, $fieldDefinition, $index, $contextData);

        foreach ($fieldDefinitions as $elementName => $fd) {
            $adapter = $this->dataAdapterService->tryDataAdapter($fd->getFieldType());
            if (!$adapter) {
                continue;
            }

            if ($fd->getNoteditable()) {
                $existingValue = $this->getExistingBlockValue($element, $fieldDefinition, $index, $elementName);
                if ($existingValue instanceof BlockElement) {
                    $resultElement[$elementName] = $existingValue;
                }

                continue;
            }

            $value = $this->createBlockElement(
                $adapter,
                $element,
                $user,
                $fd,
                $elementName,
                $isPatch,
                $rawBlockElement,
                $fieldContextData,
            );
            if (!$value) {
                continue;
            }

            $resultElement[$elementName] = $value;
        }

        return $resultElement;
    }

    /**
     * Read-only block children are not written; the stored value of the same block item is kept.
     */
    private function getExistingBlockValue(
        Concrete $element,
        Block $fieldDefinition,
        int $index,
        string $elementName
    ): ?BlockElement {
        $existing = $element->get($fieldDefinition->getName());
        if (!is_array($existing) || !is_array($existing[$index] ?? null)) {
            return null;
        }

        $existingElement = $existing[$index][$elementName] ?? null;

        return $existingElement instanceof BlockElement ? $existingElement : null;
    }

    /**
     * @throws Exception
     */
    private function createBlockElement(
        SetterDataInterface $adapter,
        Concrete $element,
        UserInterface $user,
        Data $fieldDefinition,
        string $elementName,
        bool $isPatch,
        ?array $blockElement,
        ?FieldContextData $fieldContextData = null
    ): ?BlockElement {
        $elementType = $fieldDefinition->getFieldtype();
        $elementData = $blockElement[$elementName] ?? null;

        $data = $adapter->getDataForSetter(
            $element,
            $fieldDefinition,
            $elementName,
            [$elementName => $elementData],
            $user,
            $fieldContextData,
            $isPatch
        );
        if (!$this->validateEncryptedField($fieldDefinition, $data)) {
            return null;
        }

        return new BlockElement(
            $elementName,
            $elementType,
            $data
        );
    }

    public function getPreviewFieldData(mixed $value, Data $fieldDefinition, array $data): array
    {
        return [];
    }
}
