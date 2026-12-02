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

use function sprintf;

/**
 * One system language a source column could mean, and the reading that got there.
 *
 * @internal
 */
final readonly class LabelColumnCandidate
{
    public function __construct(
        private string $language,
        private LabelColumnReading $reading,
    ) {
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function getReading(): LabelColumnReading
    {
        return $this->reading;
    }

    public function describe(): string
    {
        return sprintf('language "%s" (%s)', $this->language, $this->reading->value);
    }
}
