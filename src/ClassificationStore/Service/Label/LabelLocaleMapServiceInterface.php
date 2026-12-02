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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMap;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapConfirm;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapForget;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;

/**
 * The deciding side of the label locale map: what a store has confirmed about its imported label
 * columns, and the writes a person changes it with. Inference proposes and this decides; nothing
 * here guesses a binding.
 *
 * @internal
 */
interface LabelLocaleMapServiceInterface
{
    /**
     * @throws NotFoundException
     * @throws DatabaseException
     */
    public function getMap(int $storeId): LabelLocaleMap;

    /**
     * Records the decision and hands back the whole map, replacing an earlier decision about the
     * same column rather than refusing the second one.
     *
     * @throws NotFoundException
     * @throws InvalidArgumentException
     * @throws DatabaseException
     */
    public function confirm(int $storeId, LabelLocaleMapConfirm $parameters): LabelLocaleMap;

    /**
     * Withdraws the decision about one column. A column nothing confirmed is already not bound,
     * so forgetting it changes nothing and is not an error.
     *
     * @throws NotFoundException
     * @throws InvalidArgumentException
     * @throws DatabaseException
     */
    public function forget(int $storeId, LabelLocaleMapForget $parameters): void;
}
