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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer;

/**
 * @internal
 */
// PARKED with LabelColumnInference: nothing reads it since labels travel as metadata pairs.
interface LabelColumnInferenceInterface
{
    /**
     * The form a source column is held and looked up under, so that the same column spelled
     * `de-DE`, `de_DE` and `DE_de` is one column of one store.
     */
    public function canonicalize(string $sourceColumn): string;

    /**
     * Every system language the column could mean, with the reading that got there, and an empty
     * list where nothing does. A proposal is never a binding: it is what a person confirms.
     *
     * @param string[] $configuredLanguages
     *
     * @return list<LabelColumnCandidate>
     */
    public function propose(string $sourceColumn, array $configuredLanguages): array;
}
