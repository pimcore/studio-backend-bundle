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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\OptionLabel\KeyOptionLabels;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\OptionLabel\OptionLabelsUpdate;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;

/**
 * The authoring side of classification store option labels: what one key has stored for each of
 * its options in each language, and the writes that change it.
 *
 * The sibling of
 * {@see \Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelServiceInterface},
 * and deliberately the same shape - an ETIM value description IS the option label, so the two are
 * the same editorial act on different rows.
 *
 * @internal
 */
interface OptionLabelServiceInterface
{
    /**
     * @throws NotFoundException
     * @throws DatabaseException
     */
    public function getOptionLabels(int $keyId): KeyOptionLabels;

    /**
     * Applies every option and language of the body as one unit of work and hands back what the
     * key carries afterwards, so the dialog that sent it needs no second read.
     *
     * Refused for a key whose option list is not its own authored data: a provider-backed list and
     * a locale-backed one belong to whoever fills them. Refused as a whole, too, for a body that
     * names an option the key does not declare, which would otherwise be stored and read back as
     * an option that cannot be chosen.
     *
     * @throws InvalidArgumentException
     * @throws NotFoundException
     * @throws DatabaseException
     * @throws ElementSavingFailedException
     */
    public function updateOptionLabels(int $keyId, OptionLabelsUpdate $parameters): KeyOptionLabels;
}
