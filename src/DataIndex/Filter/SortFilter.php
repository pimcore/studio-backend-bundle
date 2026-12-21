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

namespace Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter;

use Pimcore\Bundle\GenericDataIndexBundle\Enum\Search\SortDirection;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\AssetQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DocumentQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\QueryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\SortFilter as SortFilterParameter;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\SortFilterParameterInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LocalizedFieldViewPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use function array_filter;
use function array_map;
use function preg_match;
use function strtolower;

/**
 * @internal
 */
final class SortFilter implements FilterInterface
{
    use LocalizedFieldViewPermissionTrait;
    use MapsSystemColumnFieldTrait;

    public function __construct(
        private readonly SecurityServiceInterface $securityService,
        private readonly LocalizedFieldViewPermissionServiceInterface $localizedFieldViewPermissionService,
    ) {
    }

    public function apply(mixed $parameters, QueryInterface $query): QueryInterface
    {
        if (!$parameters instanceof SortFilterParameterInterface) {
            return $query;
        }

        $sortFilters = $parameters->getSortFilters();
        $this->assertSortFiltersViewable($sortFilters, $query);

        foreach ($sortFilters as $sortFilter) {
            $sortDirection = SortDirection::ASC;

            if (strtolower($sortFilter->getDirection()) === SortDirection::DESC->value) {
                $sortDirection = SortDirection::DESC;
            }

            $query->orderByField(
                $this->mapColumnKeyToIndexField($sortFilter->getKey()),
                $sortDirection,
            );
        }

        return $query;
    }

    /**
     * Rejects sort keys that address localized field languages the current user may not view.
     *
     * @param SortFilterParameter[] $sortFilters
     *
     * @throws ForbiddenException
     */
    private function assertSortFiltersViewable(array $sortFilters, QueryInterface $query): void
    {
        if ($query instanceof AssetQueryInterface || $query instanceof DocumentQueryInterface) {
            return;
        }

        $fieldPaths = array_filter(
            array_map(static fn (SortFilterParameter $sortFilter): string => $sortFilter->getKey(), $sortFilters),
            static fn (string $fieldPath): bool => preg_match('/[.:]/', $fieldPath) === 1
        );
        if ($fieldPaths === []) {
            return;
        }

        $allowedLanguages = $this->localizedFieldViewPermissionService->getAllowedLanguages(
            $this->resolveQueryUser($query, $this->securityService)
        );
        if ($allowedLanguages === null) {
            return;
        }

        foreach ($fieldPaths as $fieldPath) {
            $this->assertFieldPathViewable($fieldPath, $allowedLanguages, $this->localizedFieldViewPermissionService);
        }
    }
}
