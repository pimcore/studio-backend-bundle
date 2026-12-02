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

use function array_values;

/**
 * What one apply decided about every label column of the file, keyed by the canonical column.
 *
 * @internal
 */
final readonly class LabelColumnBindings
{
    /**
     * @param array<string, LabelColumnBinding> $bindings
     */
    public function __construct(
        private LabelColumnInferenceInterface $inference,
        private array $bindings = [],
    ) {
    }

    /**
     * The language this column's labels are written in, and null for every column nothing confirms.
     */
    public function languageOf(string $sourceColumn): ?string
    {
        $binding = $this->bindings[$this->inference->canonicalize($sourceColumn)] ?? null;

        return $binding?->getLanguage();
    }

    /**
     * @return list<LabelColumnBinding>
     */
    public function all(): array
    {
        return array_values($this->bindings);
    }
}
