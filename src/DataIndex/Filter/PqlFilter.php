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

use Pimcore\Bundle\GenericDataIndexBundle\Enum\QueryLanguage\QueryTokenType;
use Pimcore\Bundle\GenericDataIndexBundle\QueryLanguage\Pql\Lexer;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\AssetQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DocumentQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\QueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\Filter\TreePqlServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnType;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\ParentIdParameterInterface;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\PqlParameterInterface;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\SimpleColumnFiltersParameterInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LocalizedFieldViewPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use function is_string;

/**
 * @internal
 */
final readonly class PqlFilter implements FilterInterface
{
    use LocalizedFieldViewPermissionTrait;

    public function __construct(
        private TreePqlServiceInterface $treePqlService,
        private SecurityServiceInterface $securityService,
        private LocalizedFieldViewPermissionServiceInterface $localizedFieldViewPermissionService,
    ) {
    }

    public function apply(mixed $parameters, QueryInterface $query): QueryInterface
    {
        if (!$parameters instanceof SimpleColumnFiltersParameterInterface &&
            !$parameters instanceof PqlParameterInterface
        ) {
            return $query;
        }

        $filterValue = $this->getFilterValue($parameters);
        if ($filterValue === null) {
            return $query;
        }

        $this->assertPqlViewable($filterValue, $query);

        if ($parameters instanceof ParentIdParameterInterface && $parameters->getParentId() !== null) {
            return $this->applyTreePqlFilter($parameters->getParentId(), $filterValue, $query);
        }

        return $query->filterByPql($filterValue);
    }

    /**
     * @throws InvalidArgumentException
     */
    private function getFilterValue(
        SimpleColumnFiltersParameterInterface|PqlParameterInterface $parameters,
    ): ?string {
        if ($parameters instanceof PqlParameterInterface) {
            return $parameters->getPqlQuery();
        }

        $filter = $parameters->getSimpleColumnFilterByType(ColumnType::SYSTEM_PQL_QUERY->value);
        if (!$filter) {
            return null;
        }

        $filterValue = $filter->getFilterValue();
        if (!is_string($filterValue)) {
            throw new InvalidArgumentException('Invalid PQL filter. Filter value must be a string.');
        }

        return $filterValue;
    }

    /**
     * Rejects PQL that addresses localized field languages the current user may not view.
     * Language view permissions (lView) only exist for data objects.
     *
     * @throws ForbiddenException
     */
    private function assertPqlViewable(string $pqlQuery, QueryInterface $query): void
    {
        if ($query instanceof AssetQueryInterface || $query instanceof DocumentQueryInterface) {
            return;
        }

        $allowedLanguages = $this->localizedFieldViewPermissionService->getAllowedLanguages(
            $this->resolveQueryUser($query, $this->securityService)
        );
        if ($allowedLanguages === null) {
            return;
        }

        $lexer = new Lexer();
        $lexer->setQuery($pqlQuery);
        foreach ($lexer->getTokens() as $token) {
            if ($token->isA(QueryTokenType::T_QUERY_STRING)) {
                // Raw query strings are not validated and are therefore not allowed for restricted users.
                throw $this->createLanguageForbiddenException();
            }

            if ($token->isA(QueryTokenType::T_FIELDNAME, QueryTokenType::T_RELATION_FIELD)) {
                $this->assertFieldPathViewable(
                    (string)$token->value,
                    $allowedLanguages,
                    $this->localizedFieldViewPermissionService
                );
            }
        }
    }

    private function applyTreePqlFilter(
        int $parentId,
        string $pqlQuery,
        QueryInterface $query,
    ): QueryInterface {
        $elementType = $this->resolveElementType($query);
        if ($elementType === null) {
            return $query->filterByPql($pqlQuery);
        }

        $relevantFolderKeys = $this->treePqlService->getRelevantChildFolderKeys(
            $parentId,
            $pqlQuery,
            $elementType,
            $query->getSearch()->getUser(),
        );

        return $query->filterByTreePql($pqlQuery, $relevantFolderKeys);
    }

    private function resolveElementType(QueryInterface $query): ?string
    {
        return match (true) {
            $query instanceof AssetQueryInterface => ElementTypes::TYPE_ASSET,
            $query instanceof DataObjectQueryInterface => ElementTypes::TYPE_OBJECT,
            $query instanceof DocumentQueryInterface => ElementTypes::TYPE_DOCUMENT,
            default => null,
        };
    }
}
