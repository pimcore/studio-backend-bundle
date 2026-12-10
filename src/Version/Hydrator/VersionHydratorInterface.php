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

namespace Pimcore\Bundle\StudioBackendBundle\Version\Hydrator;

use Pimcore\Bundle\StudioBackendBundle\Version\Schema\Version;
use Pimcore\Model\Version as PimcoreVersion;

/**
 * @internal
 */
interface VersionHydratorInterface
{
    public function hydrate(
        PimcoreVersion $version,
        array $scheduledTasks,
        int $elementVersionCount,
        ?int $elementModificationDate,
        bool $isDraft = false
    ): Version;
}
