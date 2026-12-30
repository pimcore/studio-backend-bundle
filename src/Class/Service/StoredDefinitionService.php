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

namespace Pimcore\Bundle\StudioBackendBundle\Class\Service;

use Pimcore\Bundle\StaticResolverBundle\Lib\PimcoreResolverInterface;

/**
 * Loads a definition as it is stored on disk.
 *
 * In admin mode (every Studio API request), several data definitions materialize
 * display-only values while they are loaded — e.g. an empty "valid units" setting of a
 * quantity value field is filled with every existing unit (see
 * AbstractQuantityValue::configureOptions()). The definition editors must receive the
 * stored configuration instead, otherwise the next save persists the materialized
 * values in place of the source.
 *
 * @internal
 */
final readonly class StoredDefinitionService implements StoredDefinitionServiceInterface
{
    public function __construct(
        private PimcoreResolverInterface $pimcoreResolver
    ) {
    }

    public function loadStored(callable $loader): mixed
    {
        if (!$this->pimcoreResolver->inAdmin()) {
            return $loader();
        }

        $this->pimcoreResolver->unsetAdminMode();

        try {
            return $loader();
        } finally {
            $this->pimcoreResolver->setAdminMode();
        }
    }
}
