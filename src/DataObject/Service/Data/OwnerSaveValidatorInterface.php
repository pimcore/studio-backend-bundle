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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;

/**
 * Runs the validation core runs on an owner's save while an edit of a related object can still be refused,
 * as the owner itself is written only after that object is saved.
 *
 * @internal
 */
interface OwnerSaveValidatorInterface
{
    /**
     * The owner is written on behalf of the given user, so it has to be an object of the owner class and the
     * user needs the save permission on it, plus the publish permission when the owner is published.
     *
     * @throws ForbiddenException|ValidationException
     */
    public function assertOwnerWritable(Concrete $owner, string $ownerClassName, UserInterface $user): void;

    /**
     * @param array<int, mixed>|null $remainingData the owner's relation data after the removal, null for a cleared
     *                                              single relation
     * @param array<int, mixed> $plannedValues the post-removal values of every owner in this edit, by id
     *
     * @throws ValidationException
     */
    public function assertRemovalAllowed(
        Concrete $owner,
        Concrete $element,
        string $ownerFieldName,
        ?array $remainingData,
        array $plannedValues
    ): void;

    /**
     * @param string $action 'add' or 'remove', named in the refusal
     * @param array{value: mixed}|null $planned the owner field's value after the edit, null when it stays
     *
     * @throws ValidationException
     */
    public function assertSaveAllowed(
        Concrete $owner,
        Concrete $element,
        string $ownerFieldName,
        string $action,
        ?array $planned
    ): void;
}
