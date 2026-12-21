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

namespace Pimcore\Bundle\StudioBackendBundle\Tag\Event;

use Pimcore\Bundle\StudioBackendBundle\Event\AbstractPreResponseEvent;
use Pimcore\Bundle\StudioBackendBundle\Tag\Schema\TagImportResult;

final class TagImportResultEvent extends AbstractPreResponseEvent
{
    public const string EVENT_NAME = 'pre_response.tag_import_result';

    public function __construct(
        private readonly TagImportResult $tagImportResult
    ) {
        parent::__construct($tagImportResult);
    }

    /**
     * Use this to get additional infos out of the response object
     */
    public function getTagImportResult(): TagImportResult
    {
        return $this->tagImportResult;
    }
}
