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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait;

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField as EncryptedFieldDefinition;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\EncryptedField;
use function in_array;

/**
 * @internal
 */
trait ValidateObjectDataTrait
{
    private function validateEncryptedField(Data $fieldDefinition, mixed $value): bool
    {
        return !($fieldDefinition instanceof EncryptedFieldDefinition && (!$value instanceof EncryptedField));
    }

    /**
     * Read-only fields (noteditable or workflow marking fields) are ignored on write.
     *
     * @param string[] $markingFieldNames
     */
    private function isReadOnlyField(Data $fieldDefinition, string $key, array $markingFieldNames = []): bool
    {
        return $fieldDefinition->getNoteditable() || in_array($key, $markingFieldNames, true);
    }

    private function getValidFieldValue(
        Concrete $object,
        string $key,
        ?FieldContextData $contextData = null,
    ): mixed {
        try {
            if ($contextData && $contextData->getContextObject() !== null) {
                return $contextData->getFieldValueFromContextObject($key);
            }

            return $object->get($key, $contextData?->getLanguage());
        } catch (Exception) {
            /*
                do not throw exception, in case only the child element has e.g. an object brick and the parent does not
                this might lead to an unwanted side effect that you cannot load the child element anymore
                See ticket https://github.com/pimcore/studio-backend-bundle/issues/879
            */
            return null;
        }
    }

    /**
     * @throws DatabaseException|NotFoundException
     */
    private function getValidClass(
        ClassDefinitionResolverInterface $classDefinitionResolver,
        string $classId
    ): ClassDefinition {
        try {
            $class = $classDefinitionResolver->getById($classId);
        } catch (Exception $exception) {
            throw new DatabaseException($exception->getMessage());
        }

        if (!$class) {
            throw new NotFoundException(ElementTypes::TYPE_CLASS_DEFINITION, $classId);
        }

        return $class;
    }
}
