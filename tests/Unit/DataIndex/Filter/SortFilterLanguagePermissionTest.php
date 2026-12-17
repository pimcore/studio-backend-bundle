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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter;

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use PHPUnit\Framework\Attributes\DataProvider;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\Objectbrick\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\SortFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\AssetQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\SortFilter as SortFilterParameter;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\SortFilterParameterInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LocalizedFieldViewPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class SortFilterLanguagePermissionTest extends Unit
{
    /**
     * @return array<string, array{SortFilterParameter[]}>
     */
    public static function forbiddenSortProvider(): array
    {
        return [
            'locale parameter' => [[new SortFilterParameter('notes', 'asc', 'de')]],
            'locale in the key' => [[new SortFilterParameter('notes.de')]],
            'upper case locale' => [[new SortFilterParameter('notes', 'desc', 'DE')]],
            'relation path' => [[new SortFilterParameter('rel:Product.notes.de')]],
            'field below a language' => [[new SortFilterParameter('price.de.value')]],
            'one of several keys' => [[
                new SortFilterParameter('id'),
                new SortFilterParameter('name', 'asc', 'en'),
                new SortFilterParameter('notes', 'asc', 'fr'),
            ]],
        ];
    }

    /**
     * @param SortFilterParameter[] $sortFilters
     *
     * @dataProvider forbiddenSortProvider
     */
    #[DataProvider('forbiddenSortProvider')]
    public function testForbiddenLanguageIsRejected(array $sortFilters): void
    {
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'orderByField' => Expected::never(),
        ]);

        $this->expectException(ForbiddenException::class);
        $this->buildFilter(['en'])->apply($this->parameter($sortFilters), $query);
    }

    public function testAllowedLanguageAndPlainKeysStillWork(): void
    {
        $sorted = [];
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'orderByField' => Expected::exactly(4, function (string $field) use (&$sorted, &$query) {
                $sorted[] = $field;

                return $query;
            }),
        ]);

        $this->buildFilter(['en'])->apply($this->parameter([
            new SortFilterParameter('id'),
            new SortFilterParameter('id', 'asc', 'en'),
            new SortFilterParameter('notes', 'asc', 'en'),
            new SortFilterParameter('classname'),
        ]), $query);

        $this->assertSame(['id', 'id.en', 'notes.en', 'className'], $sorted);
    }

    public function testUnrestrictedUserKeepsAllLanguages(): void
    {
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'orderByField' => Expected::once(function () use (&$query) {
                return $query;
            }),
        ]);

        $this->buildFilter(null)->apply($this->parameter([new SortFilterParameter('notes', 'asc', 'de')]), $query);
    }

    public function testLanguageViewPermissionsOnlyApplyToDataObjects(): void
    {
        $query = $this->makeEmpty(AssetQueryInterface::class, [
            'orderByField' => Expected::once(function () use (&$query) {
                return $query;
            }),
        ]);

        $this->buildFilter(['en'])->apply($this->parameter([new SortFilterParameter('title', 'asc', 'de')]), $query);
    }

    /**
     * @param string[]|null $allowedLanguages
     */
    private function buildFilter(?array $allowedLanguages): SortFilter
    {
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $this->makeEmpty(UserInterface::class),
        ]);
        $permissions = $this->makeEmpty(LocalizedFieldViewPermissionServiceInterface::class, [
            'getAllowedLanguages' => $allowedLanguages,
            'getValidLanguages' => ['en', 'de', 'fr', 'id'],
        ]);

        return new SortFilter(
            $this->makeEmpty(ClassDefinitionResolverInterface::class),
            $this->makeEmpty(DefinitionResolverInterface::class),
            $security,
            $permissions,
        );
    }

    /**
     * @param SortFilterParameter[] $sortFilters
     */
    private function parameter(array $sortFilters): SortFilterParameterInterface
    {
        return $this->makeEmpty(SortFilterParameterInterface::class, [
            'getSortFilters' => $sortFilters,
        ]);
    }
}
