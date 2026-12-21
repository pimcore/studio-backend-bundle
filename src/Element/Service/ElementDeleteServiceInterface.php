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

namespace Pimcore\Bundle\StudioBackendBundle\Element\Service;

use Pimcore\Bundle\StudioBackendBundle\Element\Schema\DeleteInfo;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementDeletionFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\ElementParameters;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\IdsParameter;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;

interface ElementDeleteServiceInterface
{
    /**
     * @throws ElementDeletionFailedException
     * @throws EnvironmentException
     * @throws ForbiddenException
     * @throws InvalidElementTypeException
     * @throws NotFoundException
     */
    public function deleteElements(
        ElementParameters $elementParameters,
        UserInterface $user
    ): ?int;

    /**
     * @throws ForbiddenException|InvalidElementTypeException|NotFoundException
     */
    public function batchDeleteElements(IdsParameter $elementIds, string $elementType, UserInterface $user): ?int;

    /**
     * @throws ElementDeletionFailedException|EnvironmentException|ForbiddenException|InvalidElementTypeException
     */
    public function processBatchDelete(ElementInterface $parentElement, UserInterface $user, string $elementType): void;

    /**
     * @throws ElementDeletionFailedException|EnvironmentException|ForbiddenException|InvalidElementTypeException
     */
    public function deleteParentElement(
        ElementInterface $element,
        UserInterface $user
    ): void;

    /**
     * @throws ElementDeletionFailedException|EnvironmentException|ForbiddenException
     */
    public function deleteElement(
        ElementInterface $element,
        UserInterface $user,
        bool $skipChildrenCheck = false
    ): void;

    public function addElementToRecycleBin(
        ElementInterface $element,
        UserInterface $user
    ): void;

    /**
     * The first descendant of the element that the user may not delete (no delete permission, or locked), if any.
     * Checked before a recycle bin snapshot of the element is written, so a refused child delete leaves none behind.
     */
    public function findUndeletableDescendant(
        ElementInterface $element,
        string $elementType,
        UserInterface $user
    ): ?ElementInterface;

    /**
     * @throws InvalidElementTypeException
     */
    public function getElementDeleteInfo(
        ElementInterface $element,
        UserInterface $user
    ): DeleteInfo;
}
