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
interface KeyTitleResolverInterface
{
    /**
     * The title stored for a key together with the rung it came from, so that a payload can say
     * both what to render and whether it is already written in $language. A key that cannot be
     * loaded resolves to nothing rather than to a fabricated title.
     */
    public function resolve(int $keyId, string $language): ResolvedLabel;
}
