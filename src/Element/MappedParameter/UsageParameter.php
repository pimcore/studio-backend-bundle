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

namespace Pimcore\Bundle\StudioBackendBundle\Element\MappedParameter;

use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementUsageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use function sprintf;

/**
 * @internal
 */
final readonly class UsageParameter
{
    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        private int $page = 1,
        private int $pageSize = 50,
        private ?string $sortBy = null,
        private ?string $sortOrder = null
    ) {
        $this->validate();
    }

    public function getPage(): int
    {
        return $this->page;
    }

    public function getPageSize(): int
    {
        return $this->pageSize;
    }

    public function getSortBy(): ?string
    {
        return $this->sortBy;
    }

    public function getSortOrder(): ?string
    {
        return $this->sortOrder;
    }

    private function validate(): void
    {
        if ($this->page < 1) {
            throw new InvalidArgumentException('page must be a positive integer');
        }

        if ($this->pageSize < 1 || $this->pageSize > ElementUsageServiceInterface::MAX_PAGE_SIZE) {
            throw new InvalidArgumentException(
                sprintf('pageSize must be between 1 and %d', ElementUsageServiceInterface::MAX_PAGE_SIZE)
            );
        }
    }
}
