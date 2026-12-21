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
 * How many of the groups a classification store key is assigned to have to answer a filter on it.
 *
 * The third state a filter can be in - asking the one group the column is anchored to - is the
 * absence of a scope rather than a case here, because it is a different query altogether and
 * because these two values are the whole of what the API accepts under `groupScope`.
 *
 * ALL ignores the groups that hold no value for the key: keys are assigned far more widely than
 * they are filled, so demanding a value from every assigned group would match nothing. What it
 * rules out is a group that holds a value and does not match it.
 *
 * @internal
 */
enum ClassificationStoreGroupScope: string
{
    case ANY = 'any';

    case ALL = 'all';
}
