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

namespace Pimcore\Bundle\StudioBackendBundle\Util\Trait;

use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;

/**
 * Export runs in the messenger worker, so view access is checked against the explicit export user
 * instead of the session user (see GHSA-pg5f-74vr-w237 for the redaction rule).
 *
 * @internal
 */
trait ExportViewAccessTrait
{
    private function isViewableForExport(ElementInterface $target, UserInterface $user): bool
    {
        return $user instanceof User && $target->isAllowed('view', $user);
    }
}
