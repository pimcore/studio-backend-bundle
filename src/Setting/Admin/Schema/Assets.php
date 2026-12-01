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

namespace Pimcore\Bundle\StudioBackendBundle\Setting\Admin\Schema;

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;

#[Schema(
    schema: 'Assets',
    title: 'Assets',
    required: ['hide_edit_image', 'disable_tree_preview'],
    type: 'object'
)]
final readonly class Assets
{
    /**
     * Public so the response carries the documented keys; the getters keep the camelCase keys existing clients read.
     */
    public function __construct(
        #[Property(description: 'Hide edit image button', type: 'boolean', example: false)]
        public bool $hide_edit_image, // NOSONAR: snake_case is the documented response key
        #[Property(description: 'Disable tree preview', type: 'boolean', example: true)]
        public bool $disable_tree_preview, // NOSONAR: snake_case is the documented response key
    ) {
    }

    public function getHideEditImage(): bool
    {
        return $this->hide_edit_image;
    }

    public function getDisableTreePreview(): bool
    {
        return $this->disable_tree_preview;
    }
}
