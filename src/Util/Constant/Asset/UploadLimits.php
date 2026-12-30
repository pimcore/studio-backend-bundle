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

namespace Pimcore\Bundle\StudioBackendBundle\Util\Constant\Asset;

use Pimcore\Bundle\StudioBackendBundle\Util\Trait\EnumToValueArrayTrait;

/**
 * @internal
 */
enum UploadLimits: string
{
    use EnumToValueArrayTrait;

    case MAX_ZIP_ENTRIES = 'zip_entry_limit';
    case MAX_ZIP_EXTRACTED_SIZE = 'zip_size_limit';
    case MAX_ZIP_COMPRESSION_RATIO = 'zip_ratio_limit';

    public function defaultValue(): int
    {
        return match ($this) {
            self::MAX_ZIP_ENTRIES => 10000,
            self::MAX_ZIP_EXTRACTED_SIZE => 10 * 1024 * 1024 * 1024,
            self::MAX_ZIP_COMPRESSION_RATIO => 200,
        };
    }
}
