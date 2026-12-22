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

namespace Pimcore\Bundle\StudioBackendBundle\Version\Service;

use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementPublishingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\CollectionParameters;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\ElementParameters;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Bundle\StudioBackendBundle\Version\Event\VersionEvent;
use Pimcore\Bundle\StudioBackendBundle\Version\Hydrator\VersionHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Version\Repository\VersionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Version\Response\Collection;
use Pimcore\Model\Element\AbstractElement;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @internal
 */
final readonly class VersionService implements VersionServiceInterface
{
    use ElementProviderTrait;

    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private VersionRepositoryInterface $repository,
        private ServiceResolverInterface $serviceResolver,
        private ServiceProviderInterface $versionPublisherLocator,
        private VersionHydratorInterface $versionHydrator,
        private SecurityServiceInterface $securityService
    ) {
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    public function getVersions(
        ElementParameters $elementParameters,
        CollectionParameters $parameters,
        UserInterface $user
    ): Collection {
        $element = $this->getElement(
            $this->serviceResolver,
            $elementParameters->getType(),
            $elementParameters->getId(),
        );
        $scheduledTasks = $this->getScheduledTasks($element);

        $list = $this->repository->listVersions($element, $elementParameters->getType(), $parameters, $user);

        $versions = [];
        $versionObjects = $list->load();
        foreach ($versionObjects as $versionObject) {
            $hydratedVersion = $this->versionHydrator->hydrate(
                $versionObject,
                $scheduledTasks,
                $element->getVersionCount(),
                $element->getModificationDate()
            );

            $this->eventDispatcher->dispatch(
                new VersionEvent(
                    $hydratedVersion
                ),
                VersionEvent::EVENT_NAME
            );

            $versions[] = $hydratedVersion;
        }

        return new Collection(
            $versions,
            $parameters->getPage(),
            $parameters->getPageSize(),
            $list->getTotalCount()
        );
    }

    /**
     * @throws ForbiddenException
     * @throws NotFoundException
     * @throws InvalidElementTypeException
     * @throws ElementPublishingFailedException
     */
    public function publishVersion(
        int $versionId,
        UserInterface $user
    ): int {
        $version = $this->repository->getVersionById($versionId);
        $element = $this->repository->getElementFromVersion(
            $version,
            $user
        );
        $elementId = $element->getId();

        $currentElement = $this->getElement(
            $this->serviceResolver,
            $this->getElementType($element),
            $elementId,
        );

        $this->securityService->hasElementPermission(
            $currentElement,
            $user,
            ElementPermissions::PUBLISH_PERMISSION
        );

        $class = $this->getElementClass($currentElement);
        if (!$this->versionPublisherLocator->has($class)) {
            throw new InvalidElementTypeException($class);
        }

        $existingVersion = $this->supportsPublishingInPlace() && $this->isPreparedVersion($version, $currentElement)
            ? $version
            : null;
        $this->versionPublisherLocator->get($class)->publish(
            $element,
            $user,
            $existingVersion
        );

        // a prepared version is published in place: no new version is created, the published one is the version itself
        if ($existingVersion !== null) {
            return $existingVersion->getId();
        }

        // any other version is published as a new version
        $lastVersion = $this->repository->getLastVersion(
            $elementId,
            $this->getElementType($element, true),
            $user
        );

        if (!$lastVersion) {
            throw new ElementPublishingFailedException(
                $elementId,
                'No last version was found'
            );
        }

        return $lastVersion->getId();
    }

    /**
     * Publishing in place needs the core's `existingVersion` save parameter (pimcore/pimcore 12.3.28, LTS). With an
     * older core it would be ignored and a new version created, so every version is published as a new version then
     */
    private function supportsPublishingInPlace(): bool
    {
        return method_exists(AbstractElement::class, 'resolveExistingVersionParameter');
    }

    /**
     * A version prepared for the element is newer than its persisted state (the draft rule of the core's
     * getLatestVersion()), it is published in place. An older version (a rollback) is published as a new version, so
     * the history keeps it as it was, and so is an auto-save version: it is rewritten by the editor of its user at
     * any time
     */
    private function isPreparedVersion(Version $version, ElementInterface $currentElement): bool
    {
        if ($version->isAutoSave()) {
            return false;
        }

        return $version->getVersionCount() > $currentElement->getVersionCount()
            || $version->getDate() > (int) $currentElement->getModificationDate();
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    public function deleteVersion(
        int $versionId,
        UserInterface $user
    ): void {
        $version = $this->repository->getVersionById($versionId);
        if ($version->isAutoSave()) {
            $this->handleDraft($version, $user);

            return;
        }

        $this->repository->getElementFromVersion(
            $version,
            $user
        );

        $version->delete();
    }

    /**
     * @throws ForbiddenException
     */
    private function handleDraft(Version $version, UserInterface $user): void
    {
        if ($version->getUserId() !== $user->getId()) {
            throw new ForbiddenException('You are not allowed to delete this version');
        }

        $version->delete();
    }

    private function getScheduledTasks(ElementInterface $element): array
    {
        $scheduledTasks = $element->getScheduledTasks();
        $schedules = [];
        foreach ($scheduledTasks as $task) {
            if ($task->getActive()) {
                $schedules[$task->getVersion()] = $task->getDate();
            }
        }

        return $schedules;
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    public function cleanupVersions(
        ElementParameters $elementParameters,
        UserInterface $user
    ): array {
        $element = $this->getElement(
            $this->serviceResolver,
            $elementParameters->getType(),
            $elementParameters->getId()
        );

        $this->securityService->hasElementPermission(
            $element,
            $user,
            ElementPermissions::PUBLISH_PERMISSION
        );

        $this->securityService->hasElementPermission(
            $element,
            $user,
            ElementPermissions::VERSIONS_PERMISSION
        );

        return $this->repository->cleanupVersions(
            $elementParameters,
            $element->getModificationDate(),
            $user
        );
    }
}
