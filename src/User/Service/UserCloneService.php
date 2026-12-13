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
use Pimcore\Bundle\StudioBackendBundle\User\Event\UserTreeNodeEvent;
use Pimcore\Bundle\StudioBackendBundle\User\Hydrator\UserTreeNodeHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\UserRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class UserCloneService implements UserCloneServiceInterface
{
    use DatabaseErrorTrait;

    public function __construct(
        private readonly WorkspaceCloneServiceInterface $workspaceCloneService,
        private readonly UserTreeNodeHydratorInterface $userTreeNodeHydrator,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly SecurityServiceInterface $securityService,
        private readonly UserRepositoryInterface $userRepository,
        private readonly UpdateServiceInterface $updateService
    ) {
    }

    /** @phpstan-ignore property.unusedType */
    private ?User $user;

    /** @phpstan-ignore property.unusedType */
    private ?User $userToClone;

    /**
     * @throws DatabaseException|ForbiddenException|NotFoundException
     */
    public function cloneUser(int $userId, string $userName): TreeNode
    {
        $userToClone = $this->userRepository->getPersonById($userId);
        if (!$userToClone instanceof User) {
            throw new NotFoundException('User', $userId);
        }
        $this->userToClone = $userToClone;

        $this->createUser();
        $this->setUserProperties($userName);

        try {
            $this->user->save(); // save user to get id
            $this->cloneAndAssignWorkspaces();
            $this->user->save(); // save user with workspaces
        } catch (Exception $e) {
            throw new DatabaseException('Could not save user: ' . $e->getMessage(), previous: $this->databaseCause($e));
        }

        $treeNode = $this->userTreeNodeHydrator->hydrate($this->user);

        $this->eventDispatcher->dispatch(
            new UserTreeNodeEvent($treeNode),
            UserTreeNodeEvent::EVENT_NAME
        );

        return $treeNode;
    }

    private function createUser(): void
    {
        $this->user = new User();
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    private function setUserProperties(string $userName): void
    {
        $this->user->setParentId($this->userToClone->getParentId());
        $this->user->setName($userName);
        $this->user->setActive($this->userToClone->getActive());
        $this->user->setPerspectives($this->userToClone->getPerspectives());
        $this->user->setAdmin(false);
        if ($this->securityService->getCurrentUser()->isAdmin()) {
            $this->user->setAdmin($this->userToClone->isAdmin());
        }
        $this->setPermissionsAndRoles();
        $this->user->setWelcomeScreen($this->userToClone->getWelcomescreen());
        $this->user->setMemorizeTabs($this->userToClone->getMemorizeTabs());
        $this->user->setCloseWarning($this->userToClone->getCloseWarning());
        $this->user->setWebsiteTranslationLanguagesView($this->userToClone->getWebsiteTranslationLanguagesView());
        $this->user->setWebsiteTranslationLanguagesEdit($this->userToClone->getWebsiteTranslationLanguagesEdit());

        if ($this->userToClone->getClasses()) {
            $this->user->setClasses(implode(',', $this->userToClone->getClasses()));
        }

        if ($this->userToClone->getDocTypes()) {
            $this->user->setDocTypes(implode(',', $this->userToClone->getDocTypes()));
        }
    }

    /**
     * Copies them under the same rules as an update of the user.
     *
     * @throws ForbiddenException|NotFoundException
     */
    private function setPermissionsAndRoles(): void
    {
        $permissions = $this->userToClone->getPermissions();

        // Stored first, so that keys without a definition are dropped instead of reported as not found
        $this->user->setPermissions($permissions);
        $this->updateService->updatePermissions($permissions, $this->user);
        $this->updateService->updateRoles($this->userToClone->getRoles(), $this->user);
    }

    /**
     * @throws Exception
     */
    private function cloneAndAssignWorkspaces(): void
    {
        $this->cloneAndAssignAssetWorkspace();
        $this->cloneAndAssignDocumentWorkspace();
        $this->cloneAndAssignDataObjectWorkspace();
    }

    /**
     * @throws Exception
     */
    private function cloneAndAssignAssetWorkspace(): void
    {
        $assetWorkspace = $this->userToClone->getWorkspacesAsset();
        $workspaces = [];
        foreach ($assetWorkspace as $workspace) {
            $clonedWorkspace = $this->workspaceCloneService->cloneAssetWorkspace($workspace);
            $clonedWorkspace->setUserId($this->user->getId());
            $workspaces[] = $clonedWorkspace;
        }
        $this->user->setWorkspacesAsset($workspaces);
    }

    /**
     * @throws Exception
     */
    private function cloneAndAssignDocumentWorkspace(): void
    {
        $documentWorkspace = $this->userToClone->getWorkspacesDocument();
        $workspaces = [];
        foreach ($documentWorkspace as $workspace) {
            $clonedWorkspace = $this->workspaceCloneService->cloneDocumentWorkspace($workspace);
            $clonedWorkspace->setUserId($this->user->getId());
            $workspaces[] = $clonedWorkspace;
        }
        $this->user->setWorkspacesDocument($workspaces);
    }

    /**
     * @throws Exception
     */
    private function cloneAndAssignDataObjectWorkspace(): void
    {
        $dataObjectWorkspace = $this->userToClone->getWorkspacesObject();
        $workspaces = [];
        foreach ($dataObjectWorkspace as $workspace) {
            $clonedWorkspace = $this->workspaceCloneService->cloneDataObjectWorkspace($workspace);
            $clonedWorkspace->setUserId($this->user->getId());
            $workspaces[] = $clonedWorkspace;
        }
        $this->user->setWorkspacesObject($workspaces);
    }
}
