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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Model\DataObject\Concrete;

/**
 * Resolves the object a layout is asked for, for the current user.
 *
 * @internal
 */
interface LayoutObjectResolverInterface
{
    /**
     * An omitted object ID is served without an object in context (null). An ID that was supplied has to resolve to
     * an object the user may view: a missing one and one the user may not even list are both a 404, so a hidden object
     * cannot be told from a missing one; one that is only listable is a 403.
     *
     * @throws NotFoundException|ForbiddenException
     */
    public function resolve(?int $objectId): ?Concrete;
}
