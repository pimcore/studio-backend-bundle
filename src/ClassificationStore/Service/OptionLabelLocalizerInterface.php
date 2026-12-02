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
}
