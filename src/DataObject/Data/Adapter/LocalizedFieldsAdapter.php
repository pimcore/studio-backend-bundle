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
use InvalidArgumentException;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataInheritanceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DetailDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\BlockData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SearchPreviewDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\ValidateObjectDataTrait;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData as FieldCollectionData;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use function in_array;
use function sprintf;

/**
 * @internal
 */
#[AutoconfigureTag(DataAdapterLoaderInterface::ADAPTER_TAG)]
final readonly class LocalizedFieldsAdapter implements
    SetterDataInterface,
    DataNormalizerInterface,
    DetailDataInterface,
    DataInheritanceInterface,
    SearchPreviewDataInterface
{
    use DatabaseErrorTrait;
    use ValidateObjectDataTrait;

    public const string LOCALIZED_FIELDS_KEY = 'localizedfields';

    public function __construct(
        private DataAdapterServiceInterface $dataAdapterService,
        private DataServiceInterface $dataService,
        private InheritanceServiceInterface $inheritanceService,
        private LanguageServiceInterface $languageService,
        private SecurityServiceInterface $securityService,
        private ToolResolverInterface $toolResolver,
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
    ): ?Localizedfield {
        if (!$fieldDefinition instanceof Localizedfields) {
            return null;
        }

        // localized fields without any value are sent as null (see resolveLocalizedData()), nothing to set then
        $languageData = $this->getAllowedLanguages($element, $user, $data[$key] ?? []);
        $localizedField = $this->getLocalizedField($contextData, $element);
        $this->keepReadOnlyFieldCollectionValues($localizedField, $fieldDefinition, $contextData, $element);

        foreach ($languageData as $name => $localizedData) {
            foreach ($localizedData as $language => $fieldData) {
                $childFieldDefinition = $fieldDefinition->getFieldDefinition($name);
                if ($childFieldDefinition === null || $childFieldDefinition->getNoteditable()) {
                    continue;
                }

                $adapter = $this->dataAdapterService->tryDataAdapter($childFieldDefinition->getFieldType());
                if (!$adapter) {
                    continue;
                }

                $value = $adapter->getDataForSetter(
                    $element,
                    $childFieldDefinition,
                    $name,
                    [$name => $fieldData],
                    $user,
                    new FieldContextData($contextData?->getContextObject(), $language),
                    $isPatch
                );
                if (!$this->validateEncryptedField($childFieldDefinition, $value)) {
                    continue;
                }
                $localizedField->setLocalizedValue($name, $value, $language);
                $localizedField->markLanguageAsDirty($language);
            }
        }

        return $localizedField;
    }

    public function normalize(
        mixed $value,
        Data $fieldDefinition,
        ?UserInterface $user = null
    ): ?array {
        if (!$value instanceof Localizedfield || !$fieldDefinition instanceof Localizedfields) {
            return null;
        }

        return $this->resolveLocalizedData(
            $value,
            $fieldDefinition,
            fn (mixed $val, Data $fd, string $lang) => $this->dataService->getNormalizedValue($val, $fd),
            $user,
        );
    }

    public function getDetailData(
        Concrete $object,
        mixed $value,
        Data $fieldDefinition,
        ?FieldContextData $contextData = null,
    ): ?array {
        if (!$value instanceof Localizedfield || !$fieldDefinition instanceof Localizedfields) {
            return null;
        }

        return $this->resolveLocalizedData(
            $value,
            $fieldDefinition,
            fn (mixed $val, Data $fd, string $lang) => $this->dataService->getDetailValue(
                $value->getObject(),
                $val,
                $fd,
                new FieldContextData(
                    language: $lang,
                    // only the localized fields of the object itself are part of a version's stored data,
                    // the ones of a container (object brick, field collection) are computed live
                    historicalVersion: $contextData?->getContextObject() === null
                        && ($contextData?->isHistoricalVersion() ?? false),
                    user: $contextData?->getUser(),
                ),
            ),
            $contextData?->getUser(),
        );
    }

    public function getFieldInheritance(
        Concrete $object,
        Data $fieldDefinition,
        string $key,
        ?FieldContextData $contextData = null
    ): array {
        if (!$fieldDefinition instanceof Localizedfields) {
            return [];
        }

        $inheritedData = [];
        $contextObject = $contextData?->getContextObject();
        // getChildren() only knows the first localizedfields container, getFieldDefinitions() merges in the others
        $fields = array_values($fieldDefinition->getFieldDefinitions());
        $resolveInheritedValue = $contextData?->shouldResolveInheritedValue() ?? false;

        // the inheritable/inherited flags are structural metadata for every configured language, same as
        // elsewhere - but an actual inherited value is real localized content, so it must be restricted to
        // the languages the current user is allowed to view, exactly like the object's own field values are
        $languages = $resolveInheritedValue
            ? $this->languageService->getUserAllowedLanguages(
                $object,
                $contextData->getUser() ?? $this->securityService->getCurrentUser(),
                ElementPermissions::LANGUAGE_VIEW_PERMISSIONS
            )
            : $this->toolResolver->getValidLanguages();

        foreach ($fields as $field) {
            foreach ($languages as $language) {
                $fieldKey = $field->getName();
                $inheritedData[$fieldKey][$language] = $this->inheritanceService->processFieldDefinition(
                    $object,
                    $field,
                    $fieldKey,
                    new FieldContextData(
                        contextObject: $contextObject,
                        language: $language,
                        resolveInheritedValue: $resolveInheritedValue,
                        user: $contextData?->getUser()
                    )
                );
            }
        }

        return $inheritedData;
    }

    public function getPreviewFieldData(
        mixed $value,
        Data $fieldDefinition,
        array $data,
        ?UserInterface $user = null
    ): array {
        if (!$value instanceof Localizedfield || !$fieldDefinition instanceof Localizedfields) {
            return $data;
        }

        $originalValue = $fieldDefinition->normalize($value);
        if ($originalValue === null) {
            return $data;
        }
        $language = $this->getPreviewLanguage($value, $user);
        $attributes = array_keys(array_merge(...array_values($originalValue)));

        foreach ($attributes as $attribute) {
            try {
                $localizedValue = $value->getLocalizedValue($attribute, $language);
            } catch (Exception $exception) {
                throw new DatabaseException(
                    sprintf(
                        'Error while getting localized field preview data: %s',
                        $exception->getMessage()
                    ),
                    previous: $this->databaseCause($exception)
                );
            }
            $fieldDefinition = $value->getFieldDefinition($attribute, $value->getContext());
            if ($fieldDefinition === null) {
                throw new NotFoundException(type: 'Field Definition', id: $attribute);
            }

            $fieldName = $this->dataService->getPreviewFieldName($fieldDefinition);
            $localizedValue = $this->dataService->getPreviewFieldData($localizedValue, $fieldDefinition, $data);
            $key = sprintf('%s (%s)', $fieldName, $language);
            $data[$key] = $localizedValue[$fieldName];
        }

        return $data;
    }

    /**
     * @throws DatabaseException|NotFoundException
     */
    private function resolveLocalizedData(
        Localizedfield $value,
        Localizedfields $fieldDefinition,
        callable $valueResolver,
        ?UserInterface $user = null,
    ): ?array {
        $value->loadLazyData();
        $originalValue = $fieldDefinition->normalize($value);
        if (empty($originalValue)) {
            return null;
        }

        $languages = $this->languageService->getUserAllowedLanguages(
            $value->getObject(),
            $user ?? $this->securityService->getCurrentUser(),
            ElementPermissions::LANGUAGE_VIEW_PERMISSIONS
        );

        $attributes = array_keys(array_merge(...array_values($originalValue)));
        $result = [];
        foreach ($attributes as $attribute) {
            foreach ($languages as $language) {
                try {
                    $localizedValue = $value->getLocalizedValue($attribute, $language);
                } catch (Exception $exception) {
                    throw new DatabaseException(
                        sprintf(
                            'Error while normalizing localized field: %s',
                            $exception->getMessage()
                        ),
                        previous: $this->databaseCause($exception)
                    );
                }

                $childFieldDefinition = $value->getFieldDefinition($attribute, $value->getContext());
                if ($childFieldDefinition === null) {
                    throw new NotFoundException(type: 'Field Definition', id: $attribute);
                }

                $result[$attribute][$language] = $valueResolver($localizedValue, $childFieldDefinition, $language);
            }
        }

        return $result;
    }

    private function getAllowedLanguages(
        Concrete $element,
        UserInterface $user,
        array $languageData
    ): array {
        if ($user->isAdmin()) {
            return $languageData;
        }

        $userLanguages = $this->languageService->getUserAllowedLanguages(
            $element,
            $user,
            ElementPermissions::LANGUAGE_EDIT_PERMISSIONS
        );

        if (empty($userLanguages)) {
            return [];
        }

        foreach ($languageData as $attribute => $data) {
            foreach ($data as $language => $value) {
                if (!in_array($language, $userLanguages, true)) {
                    unset($languageData[$attribute][$language]);
                }
            }
        }

        return $languageData;
    }

    private function getPreviewLanguage(Localizedfield $value, ?UserInterface $user = null): ?string
    {
        $defaultLanguage = $this->toolResolver->getDefaultLanguage();
        $user ??= $this->securityService->getCurrentUser();
        if ($user->isAdmin()) {
            return $defaultLanguage;
        }

        $userLanguages = $this->languageService->getUserAllowedLanguages(
            $value->getObject(),
            $user,
            ElementPermissions::LANGUAGE_VIEW_PERMISSIONS
        );

        if (empty($userLanguages)) {
            return null;
        }

        return in_array($defaultLanguage, $userLanguages, true) ? $defaultLanguage : reset($userLanguages);
    }

    /**
     * Read-only localized children of a field collection item are not written;
     * the stored values of the same collection item (same index and type) are kept.
     */
    private function keepReadOnlyFieldCollectionValues(
        Localizedfield $localizedField,
        Localizedfields $fieldDefinition,
        ?FieldContextData $contextData,
        Concrete $element
    ): void {
        $newItem = $contextData?->getContextObject();
        if (!$newItem instanceof FieldCollectionData) {
            return;
        }

        $existing = $element->getValueForFieldName($newItem->getFieldname());
        if (!$existing instanceof Fieldcollection) {
            return;
        }

        $existingItem = $existing->get($newItem->getIndex());
        if (!$existingItem instanceof FieldCollectionData || $existingItem->getType() !== $newItem->getType()) {
            return;
        }

        $existingLocalized = $existingItem->get(self::LOCALIZED_FIELDS_KEY);
        if (!$existingLocalized instanceof Localizedfield) {
            return;
        }

        $items = $localizedField->getItems();
        $changed = false;
        foreach ($existingLocalized->getItems() as $language => $values) {
            foreach ($values as $name => $value) {
                $childDefinition = $fieldDefinition->getFieldDefinition((string) $name);
                if ($childDefinition === null || !$childDefinition->getNoteditable()) {
                    continue;
                }

                $items[$language][$name] = $value;
                $changed = true;
            }
        }

        if ($changed) {
            $localizedField->setItems($items);
        }
    }

    /**
     * @throws Exception
     */
    private function getLocalizedField(?FieldContextData $contextData, Concrete $element): Localizedfield
    {
        $contextObject = $contextData?->getContextObject();
        $localizedField = null;

        if ($contextData === null) {
            $localizedField = $this->getValidFieldValue($element, self::LOCALIZED_FIELDS_KEY);
        }

        if ($contextObject !== null) {
            $localizedField = $contextData->getFieldValueFromContextObject(self::LOCALIZED_FIELDS_KEY);
            if (!$localizedField && $contextObject instanceof BlockData) {
                $localizedField = new Localizedfield();
                $localizedField->setContext(
                    $contextObject->getContextData()
                );
            }
        }

        if ($localizedField) {
            $localizedField->setObject($element);

            return $localizedField;
        }

        throw new InvalidArgumentException('Invalid context provided.');
    }
}
