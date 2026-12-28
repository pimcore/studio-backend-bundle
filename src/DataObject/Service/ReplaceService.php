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

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Service as DataObjectService;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final readonly class ReplaceService implements ReplaceServiceInterface
{
    use DatabaseErrorTrait;

    public function __construct(
        private DataObjectServiceInterface $dataObjectService,
        private SecurityServiceInterface $securityService,
    ) {
    }

    /**
     * @throws ForbiddenException
     * @throws ElementSavingFailedException
     * @throws InvalidElementTypeException
     * @throws UserNotFoundException
     * @throws NotFoundException
     */
    public function replaceContents(
        int $sourceId,
        int $targetId,
    ): void {
        $user = $this->securityService->getCurrentUser();
        $source = $this->getConcreteElement($user, $sourceId);
        $target = $this->getConcreteElement($user, $targetId);
        $this->securityService->hasElementPermission($target, $user, ElementPermissions::CREATE_PERMISSION);
        // replacing contents saves the target, so a published target is changed live
        $this->securityService->hasElementPermission($target, $user, ElementPermissions::SAVE_PERMISSION);
        if ($target->isPublished()) {
            $this->securityService->hasElementPermission($target, $user, ElementPermissions::PUBLISH_PERMISSION);
        }

        $canChangeProperties = $this->hasPropertiesPermission($target, $user);

        try {
            if ($source->getLatestVersion()) {
                $source = $source->getLatestVersion()->loadData();
                $source->setPublished(false);
            } else {
                // do not mutate the (cached) live source object
                $source = clone $source;
            }
            // replacing contents keeps the target's own schedule; the source's tasks stay on the source
            $source->setScheduledTasks($target->getScheduledTasks());
            if (!$canChangeProperties) {
                // copyContents() replaces the target's properties with the source's ones; keep the target's own
                $source->setProperties($target->getProperties());
            }
            /** @var User $user */
            (new DataObjectService($user))->copyContents($target, $source);
        } catch (Exception $e) {
            throw new ElementSavingFailedException($targetId, $e->getMessage(), previous: $this->databaseCause($e));
        }
    }

    private function hasPropertiesPermission(Concrete $target, UserInterface $user): bool
    {
        try {
            $this->securityService->hasElementPermission($target, $user, ElementPermissions::PROPERTIES_PERMISSION);
        } catch (ForbiddenException) {
            return false;
        }

        return true;
    }

    /**
     * @throws ForbiddenException
     * @throws InvalidElementTypeException
     * @throws NotFoundException
     */
    private function getConcreteElement(UserInterface $user, int $id): Concrete
    {
        $element = $this->dataObjectService->getDataObjectElement($user, $id);
        if (!$element instanceof Concrete) {
            throw new InvalidElementTypeException($element->getType());
        }

        return $element;
    }
}
