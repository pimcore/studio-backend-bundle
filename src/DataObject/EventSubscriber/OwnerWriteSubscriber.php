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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\EventSubscriber;

use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerWriteQueueInterface;
use Pimcore\Event\DataObjectEvents;
use Pimcore\Event\Model\DataObjectEvent;
use Pimcore\Model\DataObject\Concrete;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Writes the owners of an edited object's reverse relations once its save succeeded, and drops them when it failed.
 *
 * @internal
 */
final readonly class OwnerWriteSubscriber implements EventSubscriberInterface
{
    private const int OWNER_WRITE_PRIORITY = 10;

    public function __construct(
        private OwnerWriteQueueInterface $ownerWriteQueue
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // before the search index listeners, which read the edited object's reverse relations from its owners
            DataObjectEvents::POST_ADD => ['onSaved', self::OWNER_WRITE_PRIORITY],
            DataObjectEvents::POST_UPDATE => ['onSaved', self::OWNER_WRITE_PRIORITY],
            DataObjectEvents::POST_ADD_FAILURE => 'onSaveFailed',
            DataObjectEvents::POST_UPDATE_FAILURE => 'onSaveFailed',
        ];
    }

    public function onSaved(DataObjectEvent $event): void
    {
        $element = $event->getObject();
        if ($element instanceof Concrete) {
            $this->ownerWriteQueue->flush($element);
        }
    }

    public function onSaveFailed(DataObjectEvent $event): void
    {
        $element = $event->getObject();
        if ($element instanceof Concrete) {
            $this->ownerWriteQueue->discard($element);
        }
    }
}
