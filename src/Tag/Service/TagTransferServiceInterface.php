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

namespace Pimcore\Bundle\StudioBackendBundle\Tag\Service;

use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Schema\JsonExport;
use Pimcore\Bundle\StudioBackendBundle\Tag\Schema\TagImportResult;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Export and import of the whole tag tree as a file, names and nesting only.
 *
 * @internal
 */
interface TagTransferServiceInterface
{
    /**
     * @throws InvalidArgumentException
     */
    public function exportTags(): JsonExport;

    /**
     * Adds the tags of the file that are missing under the same parent. Tags that exist are kept as they are, nothing
     * is deleted. A name matches an existing tag of the same parent as the database compares them.
     *
     * The file is checked as a whole first; a refused file changes nothing. A file that is too large is refused
     * before it is read. If saving a tag fails, the tags created before it stay, and importing the file again adds
     * the rest.
     *
     * @throws ElementSavingFailedException|InvalidArgumentException|MaxFileSizeExceededException
     */
    public function importTags(UploadedFile $file): TagImportResult;
}
