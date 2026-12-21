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

use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectDetail;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\Type\DataObjectFolder;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\FieldValidationFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\Collection\ColumnCollection;
use Pimcore\Bundle\StudioBackendBundle\Version\Schema\DataObjectVersion;
use Pimcore\Model\DataObject as DataObjectModel;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version as DataObjectVersionModal;

/**
 * Reads and writes data object field values in the shape of the Studio API, one data adapter per field type.
 * Supported for other bundles, see doc/03_Extending/06_Data_Objects/03_Using_Data_Services_in_Bundles.md.
 */
interface DataServiceInterface
{
    /**
     * @throws DatabaseException|NotFoundException
     */
    public function setObjectDetailData(
        DataObjectFolder|DataObjectDetail|DataObjectVersion $dataObject,
        DataObjectModel $element,
        ?DataObjectVersionModal $version = null,
    ): void;

    public function getNormalizedValue(
        mixed $value,
        Data $fieldDefinition
    ): mixed;

    /**
     * @param UserInterface|null $user whose permissions apply (e.g. the allowed languages); null uses the context
     *                                 data's user, else the current Studio user
     */
    public function getDetailValue(
        Concrete $object,
        mixed $value,
        Data $fieldDefinition,
        ?FieldContextData $contextData = null,
        ?UserInterface $user = null,
    ): mixed;

    /**
     * @throws DatabaseException|NotFoundException
     */
    public function getPreviewObjectData(Concrete $dataObject): array;

    /**
     * @throws DatabaseException|NotFoundException
     */
    public function getPreviewFieldData(
        mixed $value,
        Data $fieldDefinition,
        array $data
    ): mixed;

    public function getPreviewFieldName(Data $fieldDefinition): string;

    /**
     * @param UserInterface $user whose permissions apply, passed on to every data adapter
     * @param bool $applyRemoteChanges false skips fields that persist other elements (e.g. reverse relations)
     *
     * @throws ElementSavingFailedException|FieldValidationFailedException|ForbiddenException
     */
    public function updateEditableData(
        Concrete $element,
        array $editableData,
        UserInterface $user,
        bool $applyRemoteChanges = true
    ): void;

    /**
     * @throws DatabaseException|NotFoundException
     */
    public function handleDraftData(Concrete $draftElement, Concrete $element, ?string $task = null): void;

    /**
     * @throws DatabaseException|NotFoundException
     */
    public function getExportObjectData(Concrete $dataObject, ColumnCollection $columnCollection): array;

    /**
     * Targets of element reference fields (relations, images, galleries) that the user of $contextData may not
     * view are left out. Without such a user the current security user is used; without any user these targets
     * are left out.
     */
    public function getExportFieldValue(
        Concrete $dataObject,
        Data $fieldDefinition,
        string $key,
        ?FieldContextData $contextData = null
    ): string;
}
