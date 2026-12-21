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

namespace Pimcore\Bundle\StudioBackendBundle\Tag\Model;

/**
 * A tag of a tag export file: its name and the tags below it. Ids are not part of the file, they differ per instance.
 *
 * @internal
 */
final readonly class TagTreeNode
{
    /**
     * @param array<int, TagTreeNode> $children
     */
    public function __construct(
        private string $name,
        private array $children = []
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return array<int, TagTreeNode>
     */
    public function getChildren(): array
    {
        return $this->children;
    }
}
