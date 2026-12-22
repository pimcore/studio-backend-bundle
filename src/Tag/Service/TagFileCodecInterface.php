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

namespace Pimcore\Bundle\StudioBackendBundle\Tag\Service;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use Pimcore\Bundle\StudioBackendBundle\Tag\Model\TagTreeNode;

/**
 * Reads and writes the tag export file: `{"type": "pimcore-tags", "version": 1, "tags": [{"name", "children"}]}`.
 *
 * @internal
 */
interface TagFileCodecInterface
{
    /**
     * Bytes.
     */
    public const int MAX_FILE_SIZE = 10 * 1024 * 1024;

    /**
     * @param array<int, TagTreeNode> $tags
     *
     * @throws InvalidArgumentException
     */
    public function encode(array $tags): string;

    /**
     * Checks the whole file before it returns, so that a refused file changes nothing.
     *
     * @throws InvalidArgumentException|MaxFileSizeExceededException
     *
     * @return array<int, TagTreeNode>
     */
    public function decode(string $json): array;
}
