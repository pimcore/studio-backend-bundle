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

namespace Pimcore\Bundle\StudioBackendBundle\Tag\Schema;

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;
use Pimcore\Bundle\StudioBackendBundle\Util\Schema\AdditionalAttributesInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\AdditionalAttributesTrait;

/**
 * @internal
 */
#[Schema(
    title: 'Tag Import Result',
    required: ['created', 'existing'],
    type: 'object',
)]
final class TagImportResult implements AdditionalAttributesInterface
{
    use AdditionalAttributesTrait;

    public function __construct(
        #[Property(description: 'Number of tags the import created', type: 'integer', example: 3)]
        private readonly int $created,
        #[Property(
            description: 'Number of tags of the file that existed already and were kept as they are',
            type: 'integer',
            example: 12
        )]
        private readonly int $existing,
    ) {
    }

    public function getCreated(): int
    {
        return $this->created;
    }

    public function getExisting(): int
    {
        return $this->existing;
    }
}
