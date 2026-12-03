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

namespace Pimcore\Bundle\StudioBackendBundle\Notification\Service;

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Notification\Schema\SendNotificationParameters;
use Pimcore\Bundle\StudioBackendBundle\Role\Repository\RoleRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\UserRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Notification;
use Pimcore\Model\Notification\Service\UserService;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use function sprintf;

/**
 * @internal
 */
final readonly class SendNotificationService implements SendNotificationServiceInterface
{
    use DatabaseErrorTrait;

    public function __construct(
        private ElementServiceInterface $elementService,
        private RoleRepositoryInterface $roleRepository,
        private UserRepositoryInterface $userRepository,
        private UserService $userService
    ) {
    }

    /**
     * @throws ForbiddenException
     * @throws InvalidArgumentException
     * @throws UserNotFoundException
     * @throws NotFoundException
     */
    public function sendNotification(
        SendNotificationParameters $parameters,
        ?UserInterface $sender,
        ?string $payload = null
    ): void {
        $this->validateParameters($parameters);

        try {
            $recipients = $this->getRecipients($parameters, $sender?->getId());
        } catch (NotFoundException) {
            throw new NotFoundException('recipient (user nor role)', $parameters->getRecipientId());
        }

        $attachment = $this->getAttachment($parameters, $sender);

        foreach ($recipients as $recipient) {
            $this->sendNotificationToUser($recipient, $sender, $attachment, $parameters, $payload);
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private function validateParameters(SendNotificationParameters $parameters): void
    {
        if ($parameters->getMessage() === '') {
            throw new InvalidArgumentException('Message cannot be empty');
        }

        if ($parameters->getTitle() === '') {
            throw new InvalidArgumentException('Title cannot be empty');
        }
    }

    /**
     * @throws NotFoundException
     */
    private function getRecipients(SendNotificationParameters $parameters, ?int $senderId): array
    {
        try {
            $user = $this->userRepository->getUserById($parameters->getRecipientId());
            if (!$user->isAllowed(UserPermissions::NOTIFICATIONS->value) || $user->getId() === $senderId) {
                return [];
            }

            return [$user];
        } catch (NotFoundException) {
            $role = $this->roleRepository->getRoleById($parameters->getRecipientId());
            $roleUsers = $this->userRepository->getUserListingByRoleId($role->getId(), $senderId);

            return $this->userService->filterUsersWithPermission($roleUsers->getUsers());
        }
    }

    /**
     * @throws ForbiddenException
     * @throws NotFoundException
     */
    private function getAttachment(SendNotificationParameters $parameters, ?UserInterface $sender): ?ElementInterface
    {
        if ($sender === null || $parameters->getAttachmentId() === null || $parameters->getAttachmentType() === null) {
            return null;
        }

        return $this->elementService->getAllowedElementById(
            $parameters->getAttachmentType(),
            $parameters->getAttachmentId(),
            $sender
        );
    }

    /**
     * @throws DatabaseException
     */
    private function sendNotificationToUser(
        UserInterface $recipient,
        ?UserInterface $sender,
        ?ElementInterface $element,
        SendNotificationParameters $parameters,
        ?string $payload = null
    ): void {
        try {
            $notification = new Notification();
            /** @var User $recipient */
            $notification->setRecipient($recipient);
            /** @var User $sender */
            $notification->setSender($sender);
            $notification->setTitle($parameters->getTitle());
            $notification->setMessage($parameters->getMessage());
            $notification->setLinkedElement($element);
            if ($payload !== null) {
                $notification->setPayload($payload);
                $notification->setIsStudio(true);
            }
            $notification->save();
        } catch (Exception $e) {
            throw new DatabaseException(
                sprintf('Failed to send notification: %s', $e->getMessage()),
                previous: $this->databaseCause($e)
            );
        }
    }
}
