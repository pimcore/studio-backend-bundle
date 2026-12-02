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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\InheritanceData;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;

/**
 * Resolves where a data object field's value comes from (the object itself or a parent) and the inherited value.
 * Supported for other bundles, see doc/03_Extending/06_Data_Objects/03_Using_Data_Services_in_Bundles.md.
 */
interface InheritanceServiceInterface
{
    /**
     * @param bool $resolveInheritedValues also resolve InheritanceData::getInheritedValue() for every field
     * @param UserInterface|null $user whose permissions apply (e.g. the allowed languages); null uses the current
     *                                 Studio user
     *
     * @throws NotFoundException
     */
    public function getInheritanceData(
        Concrete $object,
        array $fieldDefinitions,
        bool $resolveInheritedValues = false,
        ?UserInterface $user = null
    ): array;

    /**
     * @throws NotFoundException
     */
    public function processFieldDefinition(
        Concrete $object,
        Data $fieldDefinition,
        string $key,
        ?FieldContextData $contextData = null
    ): array|InheritanceData;

    /**
     * Resolves the inheritance state of a single, non-container field. The inherited value is only
     * resolved when the context data asks for it (FieldContextData::shouldResolveInheritedValue()).
     *
     * @throws NotFoundException
     */
    public function getFieldInheritanceData(
        Concrete $object,
        Data $fieldDefinition,
        string $key,
        ?FieldContextData $contextData = null
    ): InheritanceData;

    /**
     * @throws NotFoundException
     */
    public function getOriginId(
        Concrete $object,
        Data $fieldDefinition,
        string $key,
        ?FieldContextData $contextData = null
    ): int;
}
