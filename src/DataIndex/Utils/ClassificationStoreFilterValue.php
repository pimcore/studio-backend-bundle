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

namespace Pimcore\Bundle\StudioBackendBundle\DataIndex\Utils;

/**
 * @internal
 */
final readonly class ClassificationStoreFilterValue
{
    public function __construct(
        private readonly int $groupId,
        private readonly int $keyId,
        private readonly string|array $value,
        private readonly ?string $variant = null,
        private readonly ?ClassificationStoreGroupScope $groupScope = null
    ) {

    }

    /**
     * How many of the key's groups have to answer, or null for the one group the column is
     * anchored to. The group id stays the anchor in every case - it is what identifies the
     * column - so only the query built from it differs.
     */
    public function getGroupScope(): ?ClassificationStoreGroupScope
    {
        return $this->groupScope;
    }

    /**
     * Whether the filter asks the key of the groups it is assigned to rather than of the anchored
     * one alone. It says nothing about how many of them must answer; that is the scope itself.
     */
    public function spansGroups(): bool
    {
        return $this->groupScope !== null;
    }

    public function getGroupId(): int
    {
        return $this->groupId;
    }

    public function getKeyId(): int
    {
        return $this->keyId;
    }

    /**
     * The variant of a `multiValue` key the filter addresses, null for the key's own (default) slot.
     * The sibling field it names is resolved by
     * {@see \Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\ClassificationStoreSegmentResolverInterface},
     * because the search index names it from the key's identifier and not from the key's name.
     */
    public function getVariant(): ?string
    {
        return $this->variant;
    }

    public function getValue(): string|array
    {
        return $this->value;
    }
}
