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

namespace Pimcore\Bundle\StudioBackendBundle\Asset\Service\ExecutionEngine;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use ZipArchive;

/**
 * @internal
 */
interface ZipArchiveExtractorInterface
{
    /**
     * Extracts the entries of an uploaded archive into the target path and returns them
     * as list of name, path, sourcePath and type.
     * The entry count, the extracted size and the compression ratio are bound by the configured upload limits.
     *
     * @throws EnvironmentException|MaxFileSizeExceededException
     */
    public function extract(ZipArchive $archive, string $targetPath): array;
}
