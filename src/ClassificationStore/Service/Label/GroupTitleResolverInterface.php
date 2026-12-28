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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label;

use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;

/**
 * @internal
 */
interface GroupTitleResolverInterface
{
    /**
     * The title stored for a group together with the rung it came from, the group's technical name
     * where no label row answers. A group that cannot be loaded resolves to nothing rather than to a
     * fabricated title.
     */
    public function resolve(int $groupId, string $language): ResolvedLabel;

    /**
     * One statement for the labels of all the groups, instead of one per group resolved afterwards.
     *
     * @param int[] $groupIds
     */
    public function preload(array $groupIds, string $language): void;
}
