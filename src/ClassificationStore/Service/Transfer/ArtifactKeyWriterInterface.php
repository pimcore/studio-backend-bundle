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

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;

/**
 * One key entry against the key row it was matched to, or against none. A save that changes the
 * key's resolved search index flag is noted for the remap the apply hands over when it ends
 * ({@see SearchIndexRemapTriggerInterface}); a dry run, an unchanged key and a key the file
 * creates note nothing - a created key is in no mapping yet and holds no value.
 *
 * @internal
 */
interface ArtifactKeyWriterInterface
{
    /**
     * @param array<string, mixed> $entry
     *
     * @throws ElementSavingFailedException
     * @throws InvalidArgumentException
     */
    public function write(ApplyContext $context, ?KeyConfig $target, array $entry): void;
}
