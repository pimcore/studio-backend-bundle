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

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Schema\TreeNode;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Hydrator\UserTreeNodeHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\CreateParameter;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\UserFolderRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use function sprintf;

/**
 * @internal
 */
final readonly class UserFolderService implements UserFolderServiceInterface
{
    use DatabaseErrorTrait;

    public function __construct(
        private SecurityServiceInterface $securityService,
        private UserFolderRepositoryInterface $userFolderRepository,
        private UserTreeNodeHydratorInterface $userTreeNodeHydrator
    ) {
    }

    /**
     * @throws ForbiddenException|NotFoundException|DatabaseException
     */
    public function deleteUserFolderById(int $folderId): void
    {
        if (!$this->securityService->getCurrentUser()->isAdmin()) {
            throw new ForbiddenException('Only admin users are allowed to delete user folders');
        }

        $folder = $this->userFolderRepository->getUserFolderById($folderId);

        try {
            $this->userFolderRepository->deleteUserFolder($folder);
        } catch (Exception $e) {
            throw new DatabaseException(
                sprintf('Failed to delete user folder with id %d: %s', $folderId, $e->getMessage()),
                previous: $this->databaseCause($e)
            );
        }
    }

    /**
     * @throws DatabaseException|NotFoundException
     */
    public function createUserFolder(CreateParameter $createParameter): TreeNode
    {
        $parentFolderId = 0;

        // Check if parent folder exists
        if ($createParameter->getParentId() !== 0) {
            $parentFolderId = $this->userFolderRepository->getUserFolderById($createParameter->getParentId())->getId();
        }

        try {
            $folder = $this->userFolderRepository->createUserFolder($createParameter->getName(), $parentFolderId);
        } catch (Exception $e) {
            throw new DatabaseException(
                sprintf('Failed to create user folder: %s', $e->getMessage()),
                previous: $this->databaseCause($e)
            );
        }

        return $this->userTreeNodeHydrator->hydrate($folder);
    }
}
