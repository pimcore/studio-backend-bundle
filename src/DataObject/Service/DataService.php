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

use Closure;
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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\Collection\ColumnCollection;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementSaveTasks;
use Pimcore\Bundle\StudioBackendBundle\Version\Schema\DataObjectVersion;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject as DataObjectModel;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField as EncryptedFieldDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\EqualComparisonInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\Hotspotimage as HotspotimageDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Image as ImageDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\ImageGallery as ImageGalleryDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\Relations\AbstractRelations;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\EncryptedField;
use Pimcore\Model\DataObject\Data\Hotspotimage as HotspotimageData;
use Pimcore\Model\DataObject\Data\ImageGallery as ImageGalleryData;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData as FieldCollectionData;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\DataObject\Objectbrick\Data\AbstractData as ObjectBrickData;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Service as ElementService;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version as DataObjectVersionModel;
use Pimcore\Normalizer\NormalizerInterface;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_values;
use function count;
use function implode;
use function is_iterable;

/**
 * @internal
 */
final readonly class DataService implements DataServiceInterface
{
    use ValidateObjectDataTrait;

    public function __construct(
        private ClassDefinitionResolverInterface $classDefinitionResolver,
        private DataAdapterServiceInterface $dataAdapterService,
        private InheritanceServiceInterface $inheritanceService,
        private WorkflowDetailsServiceInterface $workflowDetailsService,
        private SecurityServiceInterface $securityService,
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
            $markingFieldNames = $this->workflowDetailsService->getMarkingFieldNames($element);
            foreach ($editableData as $key => $value) {
                $fieldDefinition = $class->getFieldDefinition($key);
                if ($fieldDefinition === null || !array_key_exists($key, $editableData)) {
                    continue;
                }

                if ($this->isReadOnlyField($fieldDefinition, (string)$key, $markingFieldNames)) {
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
        ?FieldContextData $contextData = null,
        ?UserInterface $user = null
    ): string {
        if ($fieldDefinition instanceof ImageGalleryDefinition) {
            // check and serialize the same (column locale) value, never re-read it in the adapter
            return $this->getImageGalleryExportValue($dataObject, $fieldDefinition, $key, $contextData, $user);
        }

        if ($this->isElementReferenceField($fieldDefinition)) {
            $restrictedValue = $this->getRestrictedExportValue(
                $dataObject,
                $fieldDefinition,
                $key,
                $contextData,
                $user
            );
            if ($restrictedValue !== null) {
                return $restrictedValue;
            }
        }

        if ($fieldDefinition instanceof EncryptedFieldDefinition) {
            // Resolve the delegate here so the explicit export user is kept (the adapter has no user context)
            $data = $this->getValidFieldValue($dataObject, $key, $contextData);
            if (!$data instanceof EncryptedField) {
                return '';
            }

            return $this->getExportFieldValue(
                $dataObject,
                $fieldDefinition->getDelegate(),
                $data->getPlain(),
                new FieldContextData(legacyParameters: ['injectedData' => $data]),
                $user
            );
        }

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

    private function isElementReferenceField(Data $fieldDefinition): bool
    {
        return $fieldDefinition instanceof AbstractRelations ||
            $fieldDefinition instanceof ImageDefinition ||
            $fieldDefinition instanceof HotspotimageDefinition ||
            $fieldDefinition instanceof ImageGalleryDefinition;
    }

    /**
     * GHSA-pg5f-74vr-w237: an export must not reveal the path of a referenced element the user may not view.
     * Returns null when every referenced element is viewable, so the regular export output is used unchanged.
     *
     * @throws Exception
     */
    private function getRestrictedExportValue(
        Concrete $dataObject,
        Data $fieldDefinition,
        string $key,
        ?FieldContextData $contextData,
        ?UserInterface $user
    ): ?string {
        $targets = $this->getReferencedElements(
            $this->getExportRawValue($dataObject, $fieldDefinition, $key, $contextData)
        );
        if ($targets === []) {
            return null;
        }

        $user = $this->getExportUser($user);
        $viewableTargets = array_values(array_filter(
            $targets,
            static fn (ElementInterface $target): bool => $user instanceof User &&
                $target->isAllowed(ElementPermissions::VIEW_PERMISSION, $user)
        ));

        if (count($viewableTargets) === count($targets)) {
            return null;
        }

        return match (true) {
            $fieldDefinition instanceof ManyToManyObjectRelation => implode(',', array_map(
                static fn (ElementInterface $target): string => $target->getRealFullPath(),
                $viewableTargets
            )),
            $fieldDefinition instanceof ManyToManyRelation => implode(',', array_map(
                static fn (ElementInterface $target): string => ElementService::getElementType($target) .
                    ':' . $target->getRealFullPath(),
                $viewableTargets
            )),
            // single target fields (many-to-one, image, hotspot image) and unknown relation types
            default => '',
        };
    }

    /**
     * Serializes the gallery as frontend image paths joined with ', ', leaving out images the user may not view.
     * The permission check and the serialization use the same value, loaded with the column locale.
     *
     * @throws Exception
     */
    private function getImageGalleryExportValue(
        Concrete $dataObject,
        ImageGalleryDefinition $fieldDefinition,
        string $key,
        ?FieldContextData $contextData,
        ?UserInterface $user
    ): string {
        $gallery = $this->getExportRawValue($dataObject, $fieldDefinition, $key, $contextData);
        if (!$gallery instanceof ImageGalleryData) {
            return '';
        }

        $images = array_values(array_filter(
            array_map(
                static fn (mixed $item): ?Asset => $item instanceof HotspotimageData &&
                    $item->getImage() instanceof Asset ? $item->getImage() : null,
                $gallery->getItems()
            )
        ));
        if ($images === []) {
            return '';
        }

        $user = $this->getExportUser($user);
        $paths = [];
        foreach ($images as $image) {
            if (!$user instanceof User || !$image->isAllowed(ElementPermissions::VIEW_PERMISSION, $user)) {
                continue;
            }

            $path = $image->getFrontendFullPath();
            if ($path !== '') {
                $paths[] = $path;
            }
        }

        return implode(', ', $paths);
    }

    /**
     * Loads the field value the same way the core CSV export does.
     *
     * @throws Exception
     */
    private function getExportRawValue(
        Concrete $dataObject,
        Data $fieldDefinition,
        string $key,
        ?FieldContextData $contextData
    ): mixed {
        $container = $contextData?->getContextObject() ?? $dataObject;
        if (
            !$container instanceof Concrete &&
            !$container instanceof Localizedfield &&
            !$container instanceof FieldCollectionData &&
            !$container instanceof ObjectBrickData
        ) {
            return $this->getValidFieldValue($dataObject, $key, $contextData);
        }

        $loader = Closure::bind(
            static fn (Data $definition, object $object, array $params): mixed =>
                $definition->getDataFromObjectParam($object, $params),
            null,
            Data::class
        );

        $value = $loader($fieldDefinition, $container, $contextData?->getLegacyParameters() ?? []);

        // the delegate of an encrypted field receives the encrypted wrapper as injected data
        return $value instanceof EncryptedField ? $value->getPlain() : $value;
    }

    /**
     * @return list<ElementInterface>
     */
    private function getReferencedElements(mixed $value): array
    {
        if ($value instanceof ElementInterface) {
            return [$value];
        }

        if ($value instanceof HotspotimageData) {
            return $this->getReferencedElements($value->getImage());
        }

        if ($value instanceof ImageGalleryData) {
            $value = $value->getItems();
        }

        if (!is_iterable($value)) {
            return [];
        }

        $elements = [];
        foreach ($value as $item) {
            $element = match (true) {
                $item instanceof ElementMetadata => $item->getElement(),
                $item instanceof ObjectMetadata => $item->getObject(),
                $item instanceof HotspotimageData => $item->getImage(),
                default => $item,
            };
            if ($element instanceof ElementInterface) {
                $elements[] = $element;
            }
        }

        return $elements;
    }

    private function getExportUser(?UserInterface $user): ?UserInterface
    {
        if ($user !== null) {
            return $user;
        }

        try {
            return $this->securityService->getCurrentUser();
        } catch (UserNotFoundException) {
            return null;
        }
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
