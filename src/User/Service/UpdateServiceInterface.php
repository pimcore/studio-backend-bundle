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

namespace Pimcore\Bundle\StudioBackendBundle\User\Service;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ParseException;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UserDataObjectWorkspace;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UserDocumentWorkspace;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UserWorkspace;
use Pimcore\Model\User\UserRoleInterface;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
interface UpdateServiceInterface
{
    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param T $user
     *
     * @throws ForbiddenException|NotFoundException
     *
     * @return T
     */
    public function updatePermissions(
        array $permissionsToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface;

    /**
     * @throws ForbiddenException|NotFoundException
     */
    public function updateRoles(array $rolesToSet, UserInterface $user): UserInterface;

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param T $user
     *
     * @throws ForbiddenException|NotFoundException
     *
     * @return T
     */
    public function updateClasses(
        array $classesToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface;

    /**
     * An empty list means "all document types". A non-admin caller may not set more than they are allowed
     * themselves.
     *
     * @param string[] $docTypesToSet
     *
     * @throws ForbiddenException
     */
    public function updateDocTypes(array $docTypesToSet, UserInterface|UserRoleInterface $user): void;

    /**
     * Empty lists mean "all languages". A non-admin caller may not set more than they are allowed themselves.
     *
     * @param string[] $languagesEditToSet
     * @param string[] $languagesViewToSet
     *
     * @throws ForbiddenException
     */
    public function updateWebsiteTranslationLanguages(
        array $languagesEditToSet,
        array $languagesViewToSet,
        UserInterface|UserRoleInterface $user
    ): void;

    /**
     * Refuses a non-admin caller to copy a user or role that holds a permission, role, restriction or workspace
     * right the caller does not hold themselves. Superusers are exempt.
     *
     * @throws ForbiddenException
     */
    public function denyCopyBeyondCallersOwnPrivileges(UserInterface|UserRoleInterface $source): void;

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param UserWorkspace[] $assetWorkspacesToSet
     * @param T $user
     *
     * @throws ForbiddenException|ParseException
     *
     * @return T
     */
    public function updateAssetWorkspaces(
        array $assetWorkspacesToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface;

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param UserDataObjectWorkspace[] $objectWorkspacesToSet
     * @param T $user
     *
     * @throws ForbiddenException|ParseException
     *
     * @return T
     */
    public function updateDataObjectWorkspaces(
        array $objectWorkspacesToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface;

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param UserDocumentWorkspace[] $documentWorkspacesToSet
     * @param T $user
     *
     * @throws ForbiddenException|ParseException
     *
     * @return T
     */
    public function updateDocumentWorkspaces(
        array $documentWorkspacesToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface;

    /**
     * @template T of UserInterface|UserRoleInterface
     *
     * @param T $user
     *
     * @return T
     */
    public function updatePerspectives(
        array $perspectivesToSet,
        UserInterface|UserRoleInterface $user
    ): UserInterface|UserRoleInterface;
}
