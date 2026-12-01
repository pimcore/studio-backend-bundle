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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\EventSubscriber;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\DataObject\EventSubscriber\OwnerWriteSubscriber;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerWriteQueue;
use Pimcore\Event\DataObjectEvents;
use Pimcore\Event\Model\DataObjectEvent;
use Pimcore\Model\DataObject\Concrete;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
final class OwnerWriteSubscriberTest extends Unit
{
    /**
     * Saving only a version dispatches PRE_UPDATE and POST_UPDATE with saveVersionOnly, as core's saveVersion does:
     * the owners are written once, after the version is saved.
     *
     * @throws Exception
     */
    public function testAVersionSaveWritesTheOwnersOnceAfterTheVersionIsSaved(): void
    {
        [$dispatcher, $queue] = $this->createDispatcher();
        $element = $this->makeEmpty(Concrete::class);
        $written = 0;
        $queue->defer($element, static function () use (&$written): void {
            $written++;
        });
        $arguments = ['saveVersionOnly' => true, 'isAutoSave' => false];

        $dispatcher->dispatch(new DataObjectEvent($element, $arguments), DataObjectEvents::PRE_UPDATE);
        $this->assertSame(0, $written);

        $dispatcher->dispatch(new DataObjectEvent($element, $arguments), DataObjectEvents::POST_UPDATE);
        $this->assertSame(1, $written);

        $dispatcher->dispatch(new DataObjectEvent($element, $arguments), DataObjectEvents::POST_UPDATE);
        $this->assertSame(1, $written);
    }

    /**
     * @throws Exception
     */
    public function testAFailedVersionSaveDropsTheOwnerWrites(): void
    {
        [$dispatcher, $queue] = $this->createDispatcher();
        $element = $this->makeEmpty(Concrete::class);
        $written = 0;
        $queue->defer($element, static function () use (&$written): void {
            $written++;
        });

        $dispatcher->dispatch(
            new DataObjectEvent($element, ['saveVersionOnly' => true, 'exception' => new Exception('refused')]),
            DataObjectEvents::POST_UPDATE_FAILURE
        );
        $queue->flush($element);

        $this->assertSame(0, $written);
    }

    /**
     * A listener of a bundle registered before this one, such as the search index, sees the owners written.
     *
     * @throws Exception
     */
    public function testTheOwnersAreWrittenBeforeADefaultPriorityListenerRegisteredFirst(): void
    {
        $queue = new OwnerWriteQueue();
        $dispatcher = new EventDispatcher();
        $writtenWhenIndexed = [];
        $written = 0;
        foreach ([DataObjectEvents::POST_ADD, DataObjectEvents::POST_UPDATE] as $eventName) {
            $dispatcher->addListener($eventName, static function () use (&$written, &$writtenWhenIndexed): void {
                $writtenWhenIndexed[] = $written;
            });
        }
        $dispatcher->addSubscriber(new OwnerWriteSubscriber($queue));
        $element = $this->makeEmpty(Concrete::class);

        foreach ([DataObjectEvents::POST_ADD, DataObjectEvents::POST_UPDATE] as $eventName) {
            $queue->defer($element, static function () use (&$written): void {
                $written++;
            });
            $dispatcher->dispatch(new DataObjectEvent($element), $eventName);
        }

        $this->assertSame([1, 2], $writtenWhenIndexed);
    }

    /**
     * @return array{0: EventDispatcher, 1: OwnerWriteQueue}
     */
    private function createDispatcher(): array
    {
        $queue = new OwnerWriteQueue();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new OwnerWriteSubscriber($queue));

        return [$dispatcher, $queue];
    }
}
