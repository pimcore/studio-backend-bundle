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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label;

use function array_values;
use function explode;
use function trim;

/**
 * The entities one read of the grid asks the labels for, as the query string spells them.
 *
 * @internal
 */
final readonly class StoreEntityLabelsParameters
{
    private const string SEPARATOR = ',';

    public function __construct(
        private string $entityIds = '',
    ) {
    }

    /**
     * The ids as the grid means them: each once, in the order they were named, and anything that is
     * not a positive integer dropped rather than reaching the statement.
     *
     * @return int[]
     */
    public function getEntityIds(): array
    {
        $ids = [];

        foreach (explode(self::SEPARATOR, $this->entityIds) as $candidate) {
            $trimmed = trim($candidate);
            $id = (int) $trimmed;

            if ($trimmed === '' || $id <= 0 || (string) $id !== $trimmed) {
                continue;
            }

            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    public function getRawEntityIds(): string
    {
        return $this->entityIds;
    }
}
