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
 * The events `ArtifactFileReader` yields for a top level member of the file.
 *
 * @internal
 */
interface ArtifactFileReaderEventInterface
{
    public const string BEGIN = 'begin';

    public const string DOCUMENT = 'document';

    public const string ELEMENT = 'element';

    public const string END = 'end';

    public const string VALUE = 'value';
}
