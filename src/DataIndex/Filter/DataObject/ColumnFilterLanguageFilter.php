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

namespace Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DataObject;

use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\FilterInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\LocalizedFieldViewPermissionTrait;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\QueryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\ColumnFiltersParameterInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LocalizedFieldViewPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use function is_array;
use function is_string;
use function preg_match;

/**
 * Rejects column filters that address localized field languages the current user may not view.
 * It looks at the requested columns instead of the single filter types, so it covers every type
 * of column filter, including the ones added by extensions.
 *
 * @internal
 */
final readonly class ColumnFilterLanguageFilter implements FilterInterface
{
    use LocalizedFieldViewPermissionTrait;

    public function __construct(
        private SecurityServiceInterface $securityService,
        private LocalizedFieldViewPermissionServiceInterface $localizedFieldViewPermissionService,
    ) {
    }

    /**
     * @throws ForbiddenException
     */
    public function apply(mixed $parameters, QueryInterface $query): QueryInterface
    {
        if (!$parameters instanceof ColumnFiltersParameterInterface || !$query instanceof DataObjectQueryInterface) {
            return $query;
        }

        $columnFilters = $parameters->getColumnFilters();
        if ($columnFilters === []) {
            return $query;
        }

        $allowedLanguages = $this->localizedFieldViewPermissionService->getAllowedLanguages(
            $this->resolveQueryUser($query, $this->securityService)
        );
        if ($allowedLanguages === null) {
            return $query;
        }

        foreach ($columnFilters as $columnFilter) {
            if (!is_array($columnFilter)) {
                continue;
            }

            $this->assertColumnFilterViewable($columnFilter, $allowedLanguages);
        }

        return $query;
    }

    /**
     * @param string[] $allowedLanguages
     *
     * @throws ForbiddenException
     */
    private function assertColumnFilterViewable(array $columnFilter, array $allowedLanguages): void
    {
        $locale = $columnFilter['locale'] ?? null;
        if (is_string($locale)) {
            $this->assertLanguageViewable($locale, $allowedLanguages, $this->localizedFieldViewPermissionService);
        }

        $key = $columnFilter['key'] ?? null;
        if (is_string($key) && preg_match('/[.:]/', $key) === 1) {
            $this->assertFieldPathViewable($key, $allowedLanguages, $this->localizedFieldViewPermissionService);
        }
    }
}
