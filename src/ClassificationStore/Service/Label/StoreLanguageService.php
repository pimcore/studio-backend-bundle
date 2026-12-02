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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\StoreRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\StoreLabelLanguages;

/**
 * @internal
 */
final readonly class StoreLanguageService implements StoreLanguageServiceInterface
{
    public function __construct(
        private StoreRepositoryInterface $storeRepository,
        private StoreLanguageStorageInterface $storeLanguageStorage,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getStoreLanguages(int $storeId): StoreLabelLanguages
    {
        // asked first, so a store that is not there is a 404 rather than a store holding nothing
        $this->storeRepository->getById($storeId);

        return new StoreLabelLanguages($storeId, $this->storeLanguageStorage->getLanguages($storeId));
    }
}
