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
interface AuthoredOptionsResolverInterface
{
    /**
     * Whether this key's option list is the key's own authored data, and so may be labelled by
     * hand. The answer is the one
     * {@see \Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabelLocalizerInterface::authorsOwnOptions()}
     * gives, read off the key's stored definition: the authoring surface may offer a label for
     * exactly the lists the localizer rewrites, and for no others.
     *
     * A definition that cannot be decoded or rebuilt answers false. Nothing is known about such a
     * key's vocabulary, and refusing to author labels for it is the safe half of not knowing.
     */
    public function authorsOwnOptions(KeyConfig $keyConfig): bool;

    /**
     * The option values this key authors, each as the definition spells it, or null where there is
     * no authored vocabulary to read: a key whose options are not its own, and one whose list
     * cannot be resolved. Null is the answer to "nothing is known here", which a caller writing
     * labels refuses on and a caller deleting them leaves alone.
     *
     * @return string[]|null
     */
    public function declaredValues(KeyConfig $keyConfig): ?array;
}
