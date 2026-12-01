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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data;

use Pimcore\Model\DataObject\Concrete;
use WeakMap;

/**
 * @internal
 */
final class OwnerWriteQueue implements OwnerWriteQueueInterface
{
    /**
     * Keyed by the edited instance: a copy that is never saved takes its writes with it.
     *
     * @var WeakMap<Concrete, list<callable(): void>>
     */
    private WeakMap $writes;

    public function __construct()
    {
        $this->writes = new WeakMap();
    }

    public function defer(Concrete $element, callable $write): void
    {
        $writes = $this->writes[$element] ?? [];
        $writes[] = $write;
        $this->writes[$element] = $writes;
    }

    public function flush(Concrete $element): void
    {
        $writes = $this->writes[$element] ?? [];
        // removed first: a write that saves the edited object again must not run the writes twice
        unset($this->writes[$element]);
        foreach ($writes as $write) {
            $write();
        }
    }

    public function discard(Concrete $element): void
    {
        unset($this->writes[$element]);
    }
}
