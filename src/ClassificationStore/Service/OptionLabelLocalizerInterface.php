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

use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;

/**
 * @internal
 */
interface OptionLabelLocalizerInterface
{
    /**
     * Replaces the authored label of each option with the one stored for the label language - in
     * place, on the definition that answers for the value - and marks every option it looked at
     * with whether a stored label answered.
     *
     * Only an AUTHORED option list is rewritten. A list a provider fills and one a type such as
     * `country` or `language` generates belong to whoever produces them.
     *
     * To be called after {@see ProvidedOptionNarrowerInterface::narrow()}: the labels that survive
     * narrowing are the ones worth resolving.
     */
    public function localize(Data $definition, KeyGroupRelation $relation): void;

    /**
     * Whether this definition's option list is the key's own authored data - the very predicate
     * {@see self::localize()} decides by, published so that an authoring surface offers a label per
     * option for exactly the lists this one rewrites, and for no others.
     *
     * False for a provider-backed list, for a locale-backed one such as `country`, `language` or
     * `gender`, and for a definition that holds no option vocabulary at all.
     */
    public function authorsOwnOptions(Data $definition): bool;
}
