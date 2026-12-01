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

/**
 * Holds the writes to other objects an edit of a data object implies (e.g. the owners of a reverse relation)
 * until the edited object itself is saved, so a refused save leaves those objects unchanged.
 *
 * @internal
 */
interface OwnerWriteQueueInterface
{
    /**
     * @param callable(): void $write
     */
    public function defer(Concrete $element, callable $write): void;

    /**
     * Runs the writes deferred for the element, in the order they were deferred.
     */
    public function flush(Concrete $element): void;

    /**
     * Drops the writes deferred for the element without running them.
     */
    public function discard(Concrete $element): void;
}
