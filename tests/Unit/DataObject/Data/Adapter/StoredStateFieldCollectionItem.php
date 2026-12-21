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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Data\Adapter;

use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData;

/**
 * A field collection item with the stored state the core keeps since pimcore/pimcore#6359. It declares the two
 * methods itself, so the test runs against a core with and without them.
 *
 * @internal
 */
final class StoredStateFieldCollectionItem extends AbstractData
{
    public const string TYPE = 'storedStateTest';

    protected string $type = self::TYPE;

    private bool $storedState = false;

    public function isStored(): bool
    {
        return $this->storedState;
    }

    public function markStored(bool $stored = true): static
    {
        $this->storedState = $stored;

        return $this;
    }
}
