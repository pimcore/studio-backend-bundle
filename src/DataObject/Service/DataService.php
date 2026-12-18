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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\LocalizedFieldsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataExportInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\LightweightDetailDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\ClassData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\RemoteStorageDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SearchPreviewDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectDetail;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectDraftData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\Type\DataObjectFolder;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\DetailValueTrait;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\ValidateObjectDataTrait;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\AbstractApiException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\FieldValidationFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\Collection\ColumnCollection;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\TranslatorServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementSaveTasks;
use Pimcore\Bundle\StudioBackendBundle\Version\Schema\DataObjectVersion;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\DataObject as DataObjectModel;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\EqualComparisonInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version as DataObjectVersionModel;
use Symfony\Contracts\Translation\TranslatorInterface;
use function array_key_exists;
use function strlen;

/**
 * @internal
 */
final readonly class DataService implements DataServiceInterface
{
    use DetailValueTrait;
    use ValidateObjectDataTrait;

    public function __construct(
        private ClassDefinitionResolverInterface $classDefinitionResolver,
        private DataAdapterServiceInterface $dataAdapterService,
        private InheritanceServiceInterface $inheritanceService,
        private WorkflowDetailsServiceInterface $workflowDetailsService,
        private LabelLanguageResolverInterface $labelLanguageResolver,
        private TranslatorInterface $translator,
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
        $dataObject->setObjectData($this->getDetailObjectData(
            $element,
            $fieldDefinitions,
            // a version detail shows what the version stores, the edit view shows live values
            $dataObject instanceof DataObjectVersion ? new FieldContextData(historicalVersion: true) : null
        ));

        if ($dataObject instanceof DataObjectDetail) {
            $dataObject->setDraftData($this->getDraftData($element, $version));

            if ($dataObject->getAllowInheritance()) {
                $dataObject->setInheritanceData(
                    $this->inheritanceService->getInheritanceData($element, $fieldDefinitions, true)
                );
            }
        }
    }

    public function getNormalizedValue(
        mixed $value,
        Data $fieldDefinition
    ): mixed {
        return $this->normalizeFieldValue($this->dataAdapterService, $value, $fieldDefinition);
    }

    public function getDetailValue(
        Concrete $object,
        mixed $value,
        Data $fieldDefinition,
        ?FieldContextData $contextData = null,
        ?UserInterface $user = null,
    ): mixed {
        if ($user !== null) {
            $contextData = ($contextData ?? new FieldContextData())->withUser($user);
        }

        return $this->resolveDetailValue($this->dataAdapterService, $object, $value, $fieldDefinition, $contextData);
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
        $title = $fieldDefinition->getTitle();
        if (empty($title)) {
            return $fieldDefinition->getName();
        }

        // Pimcore's translator throws instead of creating a missing key longer than 190 characters
        if (strlen($title) > 190) {
            return $title;
        }

        return $this->translator->trans(
            $title,
            [],
            TranslatorServiceInterface::DOMAIN,
            $this->labelLanguageResolver->getLabelLanguage() ?: null
        );
    }

    /**
     * {@inheritdoc}
     */
    public function updateEditableData(
        Concrete $element,
        array $editableData,
        UserInterface $user,
        bool $applyRemoteChanges = true
    ): void {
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

                if (!$applyRemoteChanges && $adapter instanceof RemoteStorageDataInterface) {
                    continue;
                }

                $value = $adapter->getDataForSetter($element, $fieldDefinition, $key, $editableData, $user);
                if (!$this->validateEncryptedField($fieldDefinition, $value)) {
                    continue;
                }

                $element->setValue($key, $value);
            }

        } catch (ValidationException $e) {
            throw new FieldValidationFailedException($e->getMessage(), previous: $e);
        } catch (AbstractApiException $e) {
            // an exception that already states its own status and error key is the answer: wrapping
            // it would report a 500 and the generic error key for something the API decided about.
            // ForbiddenException was passed through here for that reason before this widened to
            // every such exception, which the Classification Store's own refusals needed - a value
            // naming a variant the key does not declare answers 422 with that error key rather than
            // a 500 a client cannot tell from a broken database.
            throw $e;
        } catch (Exception $e) {
            throw new ElementSavingFailedException($element->getId(), $e->getMessage(), previous: $e);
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

        return $fieldDefinition->getForCsvExport(
            $dataObject,
            $contextData ? $contextData->getLegacyParameters() : []
        );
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
    private function getDetailObjectData(
        Concrete $dataObject,
        array $fieldDefinitions,
        ?FieldContextData $contextData = null
    ): array {
        $data = [];
        foreach ($fieldDefinitions as $key => $fieldDefinition) {
            $data[$key] = $this->getLightweightDetailValue($dataObject, $fieldDefinition, $key)
                ?? $this->getDetailValue(
                    $dataObject,
                    $this->getValidFieldValue($dataObject, $key),
                    $fieldDefinition,
                    $contextData
                );
        }

        return $data;
    }

    private function getLightweightDetailValue(Concrete $dataObject, Data $fieldDefinition, string $key): mixed
    {
        $adapter = $this->dataAdapterService->tryDataAdapter($fieldDefinition->getFieldType());
        if (!$adapter instanceof LightweightDetailDataInterface) {
            return null;
        }

        return $adapter->getLightweightDetailData($dataObject, $fieldDefinition, $key);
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
