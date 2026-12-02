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

use Pimcore\Model\DataObject\Classificationstore\KeyConfig;

/**
 * @internal
 */
interface OptionLabelPrunerInterface
{
    /**
     * Drops the option labels of values the key no longer declares.
     *
     * An option label is addressed by the option's VALUE, which the key definition owns and a
     * definition update may rewrite. Nothing else holds those rows to the definition - the only
     * foreign key is on the key id - so a renamed or removed option leaves labels that no reader
     * ever reaches and no writer ever clears.
     */
    public function pruneRemovedValues(KeyConfig $keyConfig): void;
}
