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

use Pimcore\Bundle\StaticResolverBundle\Models\Element\EditLockResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Event\PreResponse\EditLockEvent;
use Pimcore\Bundle\StudioBackendBundle\Element\Hydrator\EditLockHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\EditLock;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\RequestTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ValidateElementTypeTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
final readonly class EditLockService implements EditLockServiceInterface
{
    use RequestTrait;
    use ValidateElementTypeTrait;

    public function __construct(
        private EditLockResolverInterface $editLockResolver,
        private EditLockHydratorInterface $editLockHydrator,
        private ElementServiceInterface $elementService,
        private EventDispatcherInterface $eventDispatcher,
        private RequestStack $requestStack,
        private SecurityServiceInterface $securityService,
    ) {
    }

    public function getEditLock(int $id, string $elementType): EditLock
    {
        $sessionId = $this->getCurrentSession($this->requestStack)->getId();
        $this->validateStudioTypes($elementType);
        $this->checkElementAccess($id, $elementType);
        $elementType = $this->getCoreElementType($elementType);
        $isLocked = $this->editLockResolver->isLocked($id, $elementType, $sessionId);

        $editLockModel = $isLocked
            ? $this->editLockResolver->getByElement($id, $elementType)
            : null;

        $editLock = $this->editLockHydrator->hydrateEditLock($editLockModel);

        $this->eventDispatcher->dispatch(
            new EditLockEvent($editLock),
            EditLockEvent::EVENT_NAME
        );

        return $editLock;
    }

    public function lockElement(int $id, string $elementType): void
    {
        $sessionId = $this->getCurrentSession($this->requestStack)->getId();
        $this->validateStudioTypes($elementType);
        $this->checkElementWriteAccess($id, $elementType);
        $elementType = $this->getCoreElementType($elementType);
        $this->editLockResolver->lock($id, $elementType, $sessionId);
    }

    public function unlockElement(int $id, string $elementType): void
    {
        $this->validateStudioTypes($elementType);
        $this->checkElementAccess($id, $elementType);
        $elementType = $this->getCoreElementType($elementType);
        $this->editLockResolver->unlock($id, $elementType);
    }

    /**
     * Setting an edit lock keeps other users out of the element, so it needs the right to change it: save, and
     * publish for assets (they have no save permission).
     *
     * @throws NotFoundException|ForbiddenException
     */
    private function checkElementWriteAccess(int $id, string $elementType): void
    {
        $user = $this->securityService->getCurrentUser();
        $element = $this->elementService->getAllowedElementById($elementType, $id, $user);

        $this->securityService->hasElementPermission(
            $element,
            $user,
            $elementType === ElementTypes::TYPE_ASSET
                ? ElementPermissions::PUBLISH_PERMISSION
                : ElementPermissions::SAVE_PERMISSION
        );
    }

    /**
     * @throws NotFoundException|ForbiddenException
     */
    private function checkElementAccess(int $id, string $elementType): void
    {
        $this->elementService->getAllowedElementById(
            $elementType,
            $id,
            $this->securityService->getCurrentUser()
        );
    }
}
