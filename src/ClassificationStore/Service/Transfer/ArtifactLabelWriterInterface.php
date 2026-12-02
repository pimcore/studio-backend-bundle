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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;

/**
 * @internal
 */
interface ArtifactLabelWriterInterface
{
    /**
     * Writes an entry's labels - the languages its reserved metadata pairs name, and, on a key, the
     * labels of its options. Each one is an upsert of its own, so a file carrying one language
     * leaves the other languages of the same entity where they are. A dry run writes none.
     *
     * @param array<string, mixed> $entry
     *
     * @throws InvalidArgumentException
     */
    public function writeLabels(ApplyContext $context, ArtifactSection $section, int $entityId, array $entry): void;
}
