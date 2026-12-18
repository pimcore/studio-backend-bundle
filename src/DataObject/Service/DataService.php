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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Service;

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\LocalizedFieldsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataExportInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DetailDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\ClassData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SearchPreviewDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectDetail;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectDraftData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\Type\DataObjectFolder;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\ValidateObjectDataTrait;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\Collection\ColumnCollection;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementSaveTasks;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ExportViewAccessTrait;
use Pimcore\Bundle\StudioBackendBundle\Version\Schema\DataObjectVersion;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\Asset\Image as AssetImage;
use Pimcore\Model\DataObject as DataObjectModel;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\EqualComparisonInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\Hotspotimage as HotspotimageDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Image as ImageDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToOneRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\Hotspotimage as HotspotimageData;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Service as ElementService;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version as DataObjectVersionModel;
use Pimcore\Normalizer\NormalizerInterface;
use ReflectionMethod;
use function array_key_exists;
use function is_array;

/**
 * @internal
 */
final readonly class DataService implements DataServiceInterface
{
    use ValidateObjectDataTrait;
    use ExportViewAccessTrait;

    public function __construct(
        private ClassDefinitionResolverInterface $classDefinitionResolver,
        private DataAdapterServiceInterface $dataAdapterService,
        private InheritanceServiceInterface $inheritanceService,
        private WorkflowDetailsServiceInterface $workflowDetailsService,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function setObjectDetailData(
        DataObjectFolder|DataObjectDetail|DataObjectVersion $dataObject,
        DataObjectModel $element,
        ?DataObjectVersionModel $version = null,
    ): void {
        $dataObject->setHasWorkflowAvailable($this->workflowDetailsService->hasElementWorkflows($element));
        if ($dataObject instanceof DataObjectFolder || !$element instanceof Concrete) {
            return;
        }

        $class = $this->getValidClass($this->classDefinitionResolver, $element->getClassId());
        $classData = $this->getObjectClassData($class);
        $fieldDefinitions = $class->getFieldDefinitions();

        $dataObject->setAllowInheritance($classData->getAllowInheritance());
        $dataObject->setAllowVariants($classData->getAllowVariants());
        $dataObject->setShowVariants($classData->getShowVariants());
        $dataObject->setHasPreview($classData->getHasPreview());
        $dataObject->setShowAppLoggerTab($classData->getShowAppLoggerTab());
        $dataObject->setObjectData($this->getDetailObjectData($element, $fieldDefinitions));

        if ($dataObject instanceof DataObjectDetail) {
            $dataObject->setDraftData($this->getDraftData($element, $version));

            if ($dataObject->getAllowInheritance()) {
                $dataObject->setInheritanceData(
                    $this->inheritanceService->getInheritanceData($element, $fieldDefinitions)
                );
            }
        }
    }

    public function getNormalizedValue(
        mixed $value,
        Data $fieldDefinition
    ): mixed {
        $adapter = $this->dataAdapterService->tryDataAdapter($fieldDefinition->getFieldType());
        if ($adapter instanceof DataNormalizerInterface) {
            return $adapter->normalize($value, $fieldDefinition);
        }

        if (!$fieldDefinition instanceof NormalizerInterface) {
            return null;
        }

        return $fieldDefinition->normalize($value);
    }

    public function getDetailValue(
        Concrete $object,
        mixed $value,
        Data $fieldDefinition,
        ?FieldContextData $contextData = null,
    ): mixed {
        $adapter = $this->dataAdapterService->tryDataAdapter($fieldDefinition->getFieldType());
        if ($adapter instanceof DetailDataInterface) {
            return $adapter->getDetailData($object, $value, $fieldDefinition, $contextData);
        }

        return $this->getNormalizedValue($value, $fieldDefinition);
    }

    /**
     * {@inheritdoc}
     */
    public function getPreviewObjectData(Concrete $dataObject): array
    {
        $class = $this->getValidClass($this->classDefinitionResolver, $dataObject->getClassId());
        $data = [];
        foreach ($class->getFieldDefinitions() as $key => $fieldDefinition) {
            $data = $this->getPreviewFieldData(
                $this->getValidFieldValue($dataObject, $key),
                $fieldDefinition,
                $data
            );
        }

        return $this->removeEmptyValues($data);
    }

    /**
     * {@inheritdoc}
     */
    public function getPreviewFieldData(
        mixed $value,
        Data $fieldDefinition,
        array $data
    ): array {
        $adapter = $this->dataAdapterService->tryDataAdapter($fieldDefinition->getFieldType());
        if ($adapter instanceof SearchPreviewDataInterface) {
            $adapterData = $adapter->getPreviewFieldData($value, $fieldDefinition, $data);
            if (empty($adapterData)) {
                return $data;
            }

            return $adapterData;
        }

        $data[$this->getPreviewFieldName($fieldDefinition)] = $fieldDefinition->getVersionPreview($value);

        return $data;
    }

    public function getPreviewFieldName(Data $fieldDefinition): string
    {
        return !empty($fieldDefinition->getTitle()) ? $fieldDefinition->getTitle() : $fieldDefinition->getName();
    }

    /**
     * {@inheritdoc}
     */
    public function updateEditableData(Concrete $element, array $editableData, UserInterface $user): void
    {
        try {
            $class = $element->getClass();
            foreach ($editableData as $key => $value) {
                $fieldDefinition = $class->getFieldDefinition($key);
                if ($fieldDefinition === null || !array_key_exists($key, $editableData)) {
                    continue;
                }

                $adapter = $this->dataAdapterService->tryDataAdapter($fieldDefinition->getFieldtype());
                if ($adapter === null) {
                    continue;
                }

                $value = $adapter->getDataForSetter($element, $fieldDefinition, $key, $editableData, $user);
                if (!$this->validateEncryptedField($fieldDefinition, $value)) {
                    continue;
                }

                $element->setValue($key, $value);
            }

        } catch (Exception $e) {
            throw new ElementSavingFailedException($element->getId(), $e->getMessage());
        }
    }

    /**
     * {@inheritdoc}
     */
    public function handleDraftData(Concrete $draftElement, Concrete $element, ?string $task = null): void
    {
        if ($task === ElementSaveTasks::AUTOSAVE->value || $task === ElementSaveTasks::UNPUBLISH->value) {
            return;
        }

        $getter = 'get' . ucfirst(LocalizedFieldsAdapter::LOCALIZED_FIELDS_KEY);
        if (method_exists($draftElement, $getter)) {
            $draftElement->$getter()->setLoadedAllLazyData();
        }

        $class = $this->getValidClass($this->classDefinitionResolver, $element->getClassId());
        foreach ($class->getFieldDefinitions() as $fieldName => $fieldDefinition) {
            $getter = 'get' . ucfirst($fieldName);
            $oldValue = $element->$getter();
            $newValue = $draftElement->$getter();
            $isEqual = $fieldDefinition instanceof EqualComparisonInterface
                ? $fieldDefinition->isEqual($oldValue, $newValue)
                : $oldValue === $newValue;

            if (!$isEqual) {
                $draftElement->markFieldDirty($fieldName);
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getExportObjectData(Concrete $dataObject, ColumnCollection $columnCollection): array
    {
        $class = $this->getValidClass($this->classDefinitionResolver, $dataObject->getClassId());
        $exportData = [];

        foreach ($columnCollection->getColumns() as $column) {
            $fieldDefinition = $class->getFieldDefinition($column->getKey());
            if ($fieldDefinition === null) {
                continue;
            }

            $exportData[] = $this->getExportFieldValue($dataObject, $fieldDefinition, $column->getKey()
            );
        }

        return $exportData;
    }

    public function getExportFieldValue(
        Concrete $dataObject,
        Data $fieldDefinition,
        string $key,
        ?FieldContextData $contextData = null
    ): string {
        $adapter = $this->dataAdapterService->tryDataAdapter($fieldDefinition->getFieldType());
        if ($adapter instanceof DataExportInterface) {
            return $adapter->getExportData($dataObject, $fieldDefinition, $key, $contextData);
        }

        if ($contextData && $contextData->getContextObject()) {
            $dataObject = $contextData->getContextObject();
        }

        $params = $contextData ? $contextData->getLegacyParameters() : [];
        $user = $contextData?->getUser();
        if ($user !== null && $this->isElementReferenceField($fieldDefinition)) {
            return $this->getRestrictedReferenceExportValue($fieldDefinition, $dataObject, $params, $user);
        }

        return $fieldDefinition->getForCsvExport($dataObject, $params);
    }

    private function isElementReferenceField(Data $fieldDefinition): bool
    {
        return $fieldDefinition instanceof ManyToOneRelation ||
            $fieldDefinition instanceof ManyToManyRelation ||
            $fieldDefinition instanceof ManyToManyObjectRelation ||
            $fieldDefinition instanceof ImageDefinition ||
            $fieldDefinition instanceof HotspotimageDefinition;
    }

    /**
     * Same format as core getForCsvExport(), but elements the export user may not view are written as id only
     * (GHSA-pg5f-74vr-w237). Paths always start with '/', so the placeholder is unambiguous.
     */
    private function getRestrictedReferenceExportValue(
        Data $fieldDefinition,
        mixed $dataObject,
        array $params,
        UserInterface $user
    ): string {
        // read the value exactly like core getForCsvExport() does (contexts, localized fields, injected data)
        $data = (new ReflectionMethod($fieldDefinition, 'getDataFromObjectParam'))
            ->invoke($fieldDefinition, $dataObject, $params);

        if ($fieldDefinition instanceof HotspotimageDefinition) {
            $image = $data instanceof HotspotimageData ? $data->getImage() : null;
            if (!$image instanceof AssetImage) {
                return '';
            }

            return $this->isViewableForExport($image, $user)
                ? $image->getFrontendFullPath()
                : (string) $image->getId();
        }

        $withType = $fieldDefinition instanceof ManyToOneRelation ||
            $fieldDefinition instanceof ManyToManyRelation;

        if ($fieldDefinition instanceof ManyToOneRelation || $fieldDefinition instanceof ImageDefinition) {
            return $data instanceof ElementInterface ? $this->getElementExportValue($data, $withType, $user) : '';
        }

        if (!is_array($data)) {
            return '';
        }

        $values = [];
        foreach ($data as $item) {
            $element = $item instanceof ElementMetadata || $item instanceof ObjectMetadata
                ? $item->getElement()
                : $item;
            if ($element instanceof ElementInterface) {
                $values[] = $this->getElementExportValue($element, $withType, $user);
            }
        }

        return implode(',', $values);
    }

    private function getElementExportValue(ElementInterface $element, bool $withType, UserInterface $user): string
    {
        $value = $this->isViewableForExport($element, $user)
            ? $element->getRealFullPath()
            : (string) $element->getId();

        return $withType ? ElementService::getElementType($element) . ':' . $value : $value;
    }

    private function removeEmptyValues(array $previewFields): array
    {
        foreach ($previewFields as $previewFieldName => $previewField) {
            if (empty($previewField)) {
                unset($previewFields[$previewFieldName]);
            }
        }

        return $previewFields;
    }

    /**
     * @throws NotFoundException
     */
    private function getDetailObjectData(Concrete $dataObject, array $fieldDefinitions): array
    {
        $data = [];
        foreach ($fieldDefinitions as $key => $fieldDefinition) {
            $data[$key] = $this->getDetailValue(
                $dataObject,
                $this->getValidFieldValue($dataObject, $key),
                $fieldDefinition
            );
        }

        return $data;
    }

    private function getObjectClassData(ClassDefinition $class): ClassData
    {

        return new ClassData(
            $class->getAllowInherit(),
            $class->getAllowVariants(),
            $class->getShowVariants(),
            $class->getLinkGeneratorReference() || $class->getPreviewGeneratorReference(),
            $class->getShowAppLoggerTab()
        );
    }

    private function getDraftData(
        DataObjectModel $dataObject,
        ?DataObjectVersionModel $version = null
    ): ?DataObjectDraftData {
        if (!$version || $dataObject->getModificationDate() < $version->getDate()) {
            return null;
        }

        return new DataObjectDraftData(
            $version->getId(),
            $version->getDate(),
            $version->isAutoSave()
        );
    }
}
