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
 * Declares the stored state itself, so the tests also run against a core without it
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
