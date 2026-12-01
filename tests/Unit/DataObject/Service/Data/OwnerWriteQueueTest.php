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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Service\Data;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerWriteQueue;
use Pimcore\Model\DataObject\Concrete;

/**
 * @internal
 */
final class OwnerWriteQueueTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testFlushRunsTheElementsWritesInOrderOnce(): void
    {
        $queue = new OwnerWriteQueue();
        $element = $this->makeEmpty(Concrete::class);
        $other = $this->makeEmpty(Concrete::class);
        $runs = [];
        $queue->defer($element, static function () use (&$runs): void {
            $runs[] = 'first';
        });
        $queue->defer($other, static function () use (&$runs): void {
            $runs[] = 'other';
        });
        $queue->defer($element, static function () use (&$runs): void {
            $runs[] = 'second';
        });

        $queue->flush($element);
        $queue->flush($element);

        $this->assertSame(['first', 'second'], $runs);
    }

    /**
     * @throws Exception
     */
    public function testAWriteThatSavesTheElementAgainDoesNotRunTheWritesTwice(): void
    {
        $queue = new OwnerWriteQueue();
        $element = $this->makeEmpty(Concrete::class);
        $runs = 0;
        $queue->defer($element, static function () use ($queue, $element, &$runs): void {
            $runs++;
            $queue->flush($element);
        });

        $queue->flush($element);

        $this->assertSame(1, $runs);
    }

    /**
     * @throws Exception
     */
    public function testDiscardDropsOnlyTheElementsWrites(): void
    {
        $queue = new OwnerWriteQueue();
        $element = $this->makeEmpty(Concrete::class);
        $other = $this->makeEmpty(Concrete::class);
        $runs = [];
        $queue->defer($element, static function () use (&$runs): void {
            $runs[] = 'element';
        });
        $queue->defer($other, static function () use (&$runs): void {
            $runs[] = 'other';
        });

        $queue->discard($element);
        $queue->flush($element);
        $queue->flush($other);

        $this->assertSame(['other'], $runs);
    }
}
