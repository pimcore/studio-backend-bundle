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

namespace Pimcore\Bundle\StudioBackendBundle\Version\Repository;

use Closure;
use Error;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Version\VersionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\CollectionParameters;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\ElementParameters;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Context\McpCallContextInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\VersionCoauthor;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Bundle\StudioBackendBundle\Version\MappedParameter\UpdateVersionParameter;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;
use Pimcore\Model\Version\Listing as VersionListing;
use function trigger_deprecation;

/**
 * @internal
 */
final readonly class VersionRepository implements VersionRepositoryInterface
{
    use DatabaseErrorTrait;

    public function __construct(
        private SecurityServiceInterface $securityService,
        private VersionResolverInterface $versionResolver,
        private McpCallContextInterface $mcpCallContext,
        private ?Closure $versionListingFactory = null,
    ) {

    }

    /**
     * @throws ForbiddenException
     */
    public function listVersions(
        ElementInterface $element,
        string $originalType,
        CollectionParameters $parameters,
        UserInterface $user
    ): VersionListing {
        $this->securityService->hasElementPermission(
            $element,
            $user,
            ElementPermissions::VERSIONS_PERMISSION
        );

        $limit = $parameters->getPageSize();
        $page = $parameters->getPage();
        $list = $this->getElementVersionsListing(
            $element->getId(),
            $originalType,
            $user->getId()
        );
        $paginatedList = $list;
        $paginatedList->setLimit($limit);
        $paginatedList->setOffset(($page - 1) * $limit);

        return $paginatedList;
    }

    public function getLastVersion(
        int $elementId,
        string $elementType,
        UserInterface $user
    ): ?Version {
        $list = $this->getElementVersionsListing(
            $elementId,
            $elementType,
            $user->getId()
        );
        $list->setLimit(1);
        $versions = $list->load();

        if (empty($versions)) {
            return null;
        }

        return $versions[0];
    }

    /**
     * @throws ForbiddenException
     */
    public function getElementFromVersion(
        Version $version,
        UserInterface $user
    ): ElementInterface {
        // an auto-save draft belongs to its user: the version list hides it from everyone else, so does access by id
        if ($version->isAutoSave() && $this->getOwnerId($version) !== $user->getId()) {
            throw new ForbiddenException('You are not allowed to access this version');
        }

        $element = $version->getData();
        $this->securityService->hasElementModulePermission($element, $user);
        $this->securityService->hasElementPermission(
            $element,
            $user,
            ElementPermissions::VERSIONS_PERMISSION
        );

        return $element;
    }

    /**
     * The core leaves the user of a version unset when it has none (saved without a user) or the user is gone.
     */
    private function getOwnerId(Version $version): ?int
    {
        try {
            return $version->getUserId();
        } catch (Error) {
            return null;
        }
    }

    /**
     * @throws NotFoundException
     */
    public function getVersionById(
        int $id
    ): Version {
        $version = $this->versionResolver->getById($id);
        if (!$version) {
            throw new NotFoundException('Version', $id);
        }

        return $version;
    }

    /**
     * @throws ElementSavingFailedException|InvalidArgumentException
     */
    public function updateVersion(
        Version $version,
        UpdateVersionParameter $parameter
    ): void {
        if ($parameter->getNote() !== null) {
            $version->setNote($parameter->getNote());
        }

        if ($parameter->isPublic() !== null) {
            $version->setPublic($parameter->isPublic());
        }

        $this->applyCoauthor($version, $parameter);

        try {
            $version->save();
        } catch (Exception $exception) {
            throw new ElementSavingFailedException(
                $version->getId(),
                $exception->getMessage(),
                previous: $this->databaseCause($exception)
            );
        }
    }

    public function cleanupVersions(
        ElementParameters $elementParameters,
        ?int $modificationDate,
        UserInterface $user
    ): array {
        $deletedVersions = [];
        $userId = $user->getId();
        $list = $this->getVersionListing(
            'cid = ? AND ctype = ? AND date <> ? AND (autoSave = 0 OR (autoSave = 1 AND userId = ?))',
            [
                $elementParameters->getId(),
                $elementParameters->getType(),
                $modificationDate,
                $userId,
            ]
        );
        $versions = $list->load();

        foreach ($versions as $version) {
            // never delete autosave drafts of other users
            if ($version->isAutoSave() && $version->getUserId() !== $userId) {
                continue;
            }

            // keep the version matching the element's modification date (mirrors `date <> ?`)
            if ($modificationDate !== null && $version->getDate() === $modificationDate) {
                continue;
            }

            $deletedVersions[] = $version->getId();
            $version->delete();
        }

        return $deletedVersions;
    }

    /**
     * Deprecated payload coauthor: inside an MCP tool call it is ignored, the MCP server alone stamps it.
     */
    private function applyCoauthor(Version $version, UpdateVersionParameter $parameter): void
    {
        $coauthorType = $parameter->getCoauthorType();
        $coauthor = $parameter->getCoauthor();

        if ($coauthorType === null && $coauthor === null) {
            return;
        }

        if ($this->mcpCallContext->isInMcpCall()) {
            return;
        }

        if ($coauthorType !== null) {
            VersionCoauthor::assertPayloadMayClaimType('coauthorType', $coauthorType);
        }

        trigger_deprecation(
            'pimcore/studio-backend-bundle',
            '2026.4',
            'Sending "coauthorType" and "coauthor" when updating a version is deprecated and will be removed in ' .
            '2027.1 (https://github.com/pimcore/platform-version/issues/814).'
        );

        if ($coauthorType !== null) {
            $version->setCoauthorType($coauthorType === '' ? null : $coauthorType);
        }

        if ($coauthor !== null) {
            $version->setCoauthor($coauthor === '' ? null : $coauthor);
        }
    }

    private function getElementVersionsListing(
        int $elementId,
        string $elementType,
        int $userId
    ): VersionListing {
        return $this->getVersionListing(
            'cid = ? AND ctype = ? AND (autoSave=0 OR (autoSave=1 AND userId = ?))',
            [
                $elementId,
                $elementType,
                $userId,
            ]
        );
    }

    private function getVersionListing(
        string $condition,
        array $params,
    ): VersionListing {
        $list = $this->versionListingFactory !== null
            ? ($this->versionListingFactory)()
            : new VersionListing();
        $list->setLoadAutoSave(true);
        $list->setCondition($condition, $params)
            ->setOrderKey('id')
            ->setOrder('DESC');

        return $list;
    }
}
