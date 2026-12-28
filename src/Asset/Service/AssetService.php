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

namespace Pimcore\Bundle\StudioBackendBundle\Asset\Service;

use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\Permission\PermissionTypes;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Event\PreResponse\AssetEvent;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\Asset;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\AssetPermissions;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\Type\Archive;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\Type\AssetFolder;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\Type\Audio;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\Type\Document;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\Type\Image;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\Type\Text;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\Type\Unknown;
use Pimcore\Bundle\StudioBackendBundle\Asset\Schema\Type\Video;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Provider\AssetQueryProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Request\ElementParameters;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\SearchIndexFilterInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\AssetSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Filter\Service\FilterServiceProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\WorkflowPermissionMergerInterface;
use Pimcore\Bundle\StudioBackendBundle\Response\Collection;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementViewPermissionTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\UserPermissionTrait;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowStateServiceInterface;
use Pimcore\Model\Asset as AssetModel;
use Pimcore\Model\UserInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function trim;

/**
 * @internal
 */
final readonly class AssetService implements AssetServiceInterface
{
    use DatabaseErrorTrait;
    use ElementProviderTrait;
    use ElementViewPermissionTrait;
    use UserPermissionTrait;

    public function __construct(
        private AssetQueryProviderInterface $assetQueryProvider,
        private AssetSearchServiceInterface $assetSearchService,
        private AssetServiceResolverInterface $assetServiceResolver,
        private EventDispatcherInterface $eventDispatcher,
        private FilterServiceProviderInterface $filterServiceProvider,
        private SecurityServiceInterface $securityService,
        private ServiceResolverInterface $serviceResolver,
        private WorkflowDetailsServiceInterface $workflowDetailsService,
        private WorkflowStateServiceInterface $workflowStateService,
        private WorkflowPermissionMergerInterface $workflowPermissionMerger,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getAssets(ElementParameters $parameters): Collection
    {
        /** @var SearchIndexFilterInterface $filterService */
        $filterService = $this->filterServiceProvider->create(SearchIndexFilterInterface::SERVICE_TYPE);

        $assetQuery = $this->assetQueryProvider->createAssetQuery();
        // The user has to be set before filtering, filters apply the user's permissions.
        $assetQuery->setUser($this->securityService->getCurrentUser());
        $assetQuery = $filterService->applyFilters(
            $assetQuery,
            $parameters,
            ElementTypes::TYPE_ASSET
        );

        $assetQuery->orderFoldersFirst();
        $assetQuery->orderByPath('asc');

        $result = $this->assetSearchService->searchAssets(
            $assetQuery,
            $this->getTreePermissionType($parameters)
        );

        $items = $result->getItems();

        $this->workflowStateService->applyVisibleStates($items, ElementTypes::TYPE_ASSET);

        foreach ($items as $item) {
            $this->dispatchAssetEvent($item);
        }

        return new Collection($result->getTotalItems(), $items);
    }

    /**
     * {@inheritdoc}
     */
    public function getAsset(
        int $id,
        bool $getWorkflowAvailable = true,
        bool $applyWorkflowPermissions = true
    ): Asset|Archive|Audio|Document|AssetFolder|Image|Text|Unknown|Video {

        $user = $this->securityService->getCurrentUser();
        $this->assertElementViewPermission(ElementTypes::TYPE_ASSET, $id, $user);
        $asset = $this->assetSearchService->getAssetById($id, $user);

        if ($applyWorkflowPermissions) {
            $this->applyWorkflowPermissions($asset);
        }

        if ($getWorkflowAvailable) {
            $asset->setHasWorkflowAvailable($this->workflowDetailsService->hasElementWorkflowsById(
                $id,
                ElementTypes::TYPE_ASSET,
                $user
            ));
        }
        $this->dispatchAssetEvent($asset);

        return $asset;
    }

    /**
     * {@inheritdoc}
     */
    public function getAssetForUser(
        int $id,
        UserInterface $user
    ): Asset|Archive|Audio|Document|AssetFolder|Image|Text|Unknown|Video {
        $this->assertElementViewPermission(ElementTypes::TYPE_ASSET, $id, $user);
        $asset = $this->assetSearchService->getAssetById($id, $user);

        // the workflow place conditions are evaluated for the current request user only: for any other user
        // the permissions stay the workspace permissions instead of mixing two user contexts
        if ($this->isCurrentUser($user)) {
            $this->applyWorkflowPermissions($asset);
        }

        $this->dispatchAssetEvent($asset);

        return $asset;
    }

    /**
     * {@inheritdoc}
     */
    public function getAssetFolder(int $id, bool $checkPermissionsForCurrentUser = true): AssetFolder
    {
        $asset = $this->assetSearchService->getAssetById(
            $id,
            $this->getUserForPermissionCheck($this->securityService, $checkPermissionsForCurrentUser)
        );

        if (!$asset instanceof AssetFolder) {
            throw new NotFoundException(ElementTypes::TYPE_FOLDER, $id);
        }

        $this->dispatchAssetEvent($asset);

        return $asset;
    }

    /**
     * {@inheritdoc}
     */
    public function getAssetFolderForUser(int $id, UserInterface $user): AssetFolder
    {
        $asset = $this->assetSearchService->getAssetById($id, $user);

        if (!$asset instanceof AssetFolder) {
            throw new NotFoundException(ElementTypes::TYPE_FOLDER, $id);
        }

        $this->dispatchAssetEvent($asset);

        return $asset;
    }

    /**
     * {@inheritdoc}
     */
    public function assetFolderExists(int $id, bool $checkPermissionsForCurrentUser = true): bool
    {
        try {
            $this->getAssetFolder($id, $checkPermissionsForCurrentUser);

            return true;
        } catch (NotFoundException) {
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function assetFolderExistsForUser(int $id, UserInterface $user): bool
    {
        try {
            $this->getAssetFolderForUser($id, $user);

            return true;
        } catch (NotFoundException) {
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getAssetElement(
        UserInterface $user,
        int $assetId,
    ): AssetModel {
        $asset = $this->getElement($this->serviceResolver, ElementTypes::TYPE_ASSET, $assetId);
        $this->securityService->hasElementPermission($asset, $user, ElementPermissions::VIEW_PERMISSION);

        if (!$asset instanceof AssetModel) {
            throw new InvalidElementTypeException($asset->getType());
        }

        return $asset;
    }

    /**
     * {@inheritdoc}
     */
    public function getAssetElementByPath(
        UserInterface $user,
        string $path,
    ): AssetModel {
        $asset = $this->getElementByPath($this->serviceResolver, ElementTypes::TYPE_ASSET, $path);
        $this->securityService->hasElementPermission($asset, $user, ElementPermissions::VIEW_PERMISSION);

        if (!$asset instanceof AssetModel) {
            throw new InvalidElementTypeException($asset->getType());
        }

        return $asset;
    }

    public function getUniqueAssetName(string $targetPath, string $filename): string
    {
        $pathInfo = pathinfo($filename);
        $extension = empty($pathInfo['extension']) ? '' : '.' . $pathInfo['extension'];
        $count = 1;

        if ($targetPath === '/') {
            $targetPath = '';
        }

        while (true) {
            if ($this->assetServiceResolver->pathExists($targetPath . '/' . $filename)) {
                $filename = $pathInfo['filename'] . '_' . $count . $extension;
                $count++;
            } else {
                return $filename;
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function clearThumbnails(int $id): void
    {
        $asset = $this->getAsset($id);

        if (!$asset->getPermissions()->isPublish()) {
            throw new ForbiddenException('Not allowed to clear thumbnails for this asset');
        }

        $asset = $this->serviceResolver->getElementById('asset', $id);

        $asset->clearThumbnails(true); // force clear

        try {
            $asset->save();
        } catch (Exception $e) {
            throw new DatabaseException($e->getMessage(), previous: $this->databaseCause($e));
        }
    }

    /**
     * The permissions of the search index only know the user's workspace permissions. Restrict them by the
     * current workflow place so that the response matches what the save/publish endpoints enforce.
     * The stored element is evaluated, not a version of it, as the workflow state lives on the element.
     *
     * @throws NotFoundException
     */
    private function applyWorkflowPermissions(Asset $asset): void
    {
        if (!$asset->getHasWorkflowWithPermissions()) {
            return;
        }

        $element = $this->getElement($this->serviceResolver, ElementTypes::TYPE_ASSET, $asset->getId());
        $permissions = $this->workflowPermissionMerger->mergeWorkflowPermissions(
            $asset->getPermissions(),
            $element
        );

        if ($permissions instanceof AssetPermissions) {
            $asset->setPermissions($permissions);
        }
    }

    private function isCurrentUser(UserInterface $user): bool
    {
        return $this->securityService->isLoggedIn()
            && $this->securityService->getCurrentUser()->getId() === $user->getId();
    }

    private function dispatchAssetEvent(mixed $asset): void
    {
        $this->eventDispatcher->dispatch(
            new AssetEvent($asset),
            AssetEvent::EVENT_NAME
        );
    }

    /**
     * Tree searches with a PQL filter use the view permission, all others the list permission.
     */
    private function getTreePermissionType(ElementParameters $parameters): PermissionTypes
    {
        $pqlQuery = $parameters->getPqlQuery();
        if ($pqlQuery !== null && trim($pqlQuery) !== '') {
            return PermissionTypes::VIEW;
        }

        return PermissionTypes::LIST;
    }
}
