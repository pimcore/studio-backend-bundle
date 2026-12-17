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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataIndex\Filter\DataObject;

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use PHPUnit\Framework\Attributes\DataProvider;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Interfaces\SearchInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\DataObject\ColumnFilterLanguageFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\AssetQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\ColumnFiltersParameterInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LocalizedFieldViewPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class ColumnFilterLanguageFilterTest extends Unit
{
    /**
     * @return array<string, array{array<int, mixed>}>
     */
    public static function forbiddenColumnFiltersProvider(): array
    {
        return [
            'string filter' => [[self::column('notes', 'system.string', 'de')]],
            'upper case language' => [[self::column('notes', 'system.string', 'DE')]],
            'boolean filter' => [[self::column('flag', 'system.boolean', 'fr')]],
            'integer filter' => [[self::column('amount', 'system.integer', 'de')]],
            'number filter' => [[self::column('price', 'system.number', 'de')]],
            'date time filter' => [[self::column('released', 'system.datetime', 'de')]],
            'select filter' => [[self::column('color', 'system.select', 'de')]],
            'quantity value filter' => [[self::column('weight', 'system.quantity_value', 'de')]],
            'classification store filter' => [[self::column('classification', 'classificationstore.string', 'de')]],
            'empty operator' => [[['key' => 'notes', 'type' => 'system.string', 'operator' => 'empty', 'locale' => 'de']]],
            'not empty operator' => [[['key' => 'notes', 'type' => 'system.string', 'operator' => 'notEmpty', 'locale' => 'de']]],
            'language of a brick attribute' => [[self::column('bricks.Engine.title.de', 'system.string', null)]],
            'brick called like a forbidden language' => [[self::column('bricks.de.power', 'system.number', null)]],
            'field below a language' => [[self::column('price.de.value', 'system.quantity_value', null)]],
            'localized relation field' => [[self::column('rel.de:Product.title', 'dataobject.relation', null)]],
            'language in the key' => [[self::column('notes.de', 'system.string', null)]],
            'relation path' => [[self::column('rel:Product.notes.de', 'dataobject.relation', null)]],
            'one of several filters' => [[
                self::column('sku', 'system.string', null),
                self::column('name', 'system.string', 'en'),
                self::column('notes', 'system.string', 'fr'),
            ]],
        ];
    }

    /**
     * @param array<int, mixed> $columnFilters
     *
     * @dataProvider forbiddenColumnFiltersProvider
     */
    #[DataProvider('forbiddenColumnFiltersProvider')]
    public function testForbiddenLanguageIsRejected(array $columnFilters): void
    {
        $this->expectException(ForbiddenException::class);
        $this->buildFilter(['en'])->apply(
            $this->parameter($columnFilters),
            $this->makeEmpty(DataObjectQueryInterface::class, ['getSearch' => $this->searchOf(null)])
        );
    }

    public function testAllowedLanguagesAndPlainColumnsStillWork(): void
    {
        $query = $this->makeEmpty(DataObjectQueryInterface::class, ['getSearch' => $this->searchOf(null)]);

        $result = $this->buildFilter(['en'])->apply($this->parameter([
            self::column('sku', 'system.string', null),
            self::column('id', 'system.integer', null),
            self::column('id', 'system.integer', 'en'),
            self::column('name', 'system.string', 'en'),
            self::column('name', 'system.string', 'EN'),
            self::column('brick.field', 'system.string', 'en'),
            self::column('bricks.Engine.id', 'system.integer', null),
            self::column('bricks.Engine.title', 'system.string', 'en'),
            self::column('pql', 'system.pql', null),
            'not a column filter',
            ['type' => 'system.string', 'locale' => ['de'], 'key' => 5],
        ]), $query);

        $this->assertSame($query, $result);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function requestUserProvider(): array
    {
        return [
            'without a request user' => [false],
            'with another request user' => [true],
        ];
    }

    /**
     * @dataProvider requestUserProvider
     */
    #[DataProvider('requestUserProvider')]
    public function testTheUserOfTheQueryIsUsedNotTheRequestUser(bool $hasOtherRequestUser): void
    {
        $owner = new User();
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $hasOtherRequestUser
                ? new User()
                : static function (): never {
                    throw new UserNotFoundException();
                },
        ]);
        $permissions = $this->makeEmpty(LocalizedFieldViewPermissionServiceInterface::class, [
            'getAllowedLanguages' => Expected::once(function (UserInterface $user) use ($owner): array {
                $this->assertSame($owner, $user);

                return ['en'];
            }),
            'getValidLanguages' => ['en', 'de', 'fr', 'id'],
        ]);
        $query = $this->makeEmpty(DataObjectQueryInterface::class, ['getSearch' => $this->searchOf($owner)]);

        $this->expectException(ForbiddenException::class);
        (new ColumnFilterLanguageFilter($security, $permissions))->apply(
            $this->parameter([self::column('notes', 'system.string', 'de')]),
            $query
        );
    }

    public function testUnrestrictedUserKeepsAllLanguages(): void
    {
        $query = $this->makeEmpty(DataObjectQueryInterface::class, ['getSearch' => $this->searchOf(null)]);

        $result = $this->buildFilter(null)->apply(
            $this->parameter([self::column('notes', 'system.string', 'de')]),
            $query
        );

        $this->assertSame($query, $result);
    }

    public function testLanguageViewPermissionsOnlyApplyToDataObjects(): void
    {
        $query = $this->makeEmpty(AssetQueryInterface::class);

        $result = $this->buildFilter(['en'])->apply(
            $this->parameter([self::column('title', 'system.string', 'de')]),
            $query
        );

        $this->assertSame($query, $result);
    }

    public function testOtherParametersAreIgnored(): void
    {
        $query = $this->makeEmpty(DataObjectQueryInterface::class, ['getSearch' => $this->searchOf(null)]);

        $this->assertSame($query, $this->buildFilter(['en'])->apply('not a filter parameter', $query));
    }

    public function testPermissionsAreOnlyLookedUpIfColumnsAreFiltered(): void
    {
        $permissions = $this->makeEmpty(LocalizedFieldViewPermissionServiceInterface::class, [
            'getAllowedLanguages' => Expected::never(),
        ]);
        $query = $this->makeEmpty(DataObjectQueryInterface::class, ['getSearch' => $this->searchOf(null)]);

        $result = $this->createFilter($permissions)->apply($this->parameter([]), $query);

        $this->assertSame($query, $result);
    }

    /**
     * @return array<string, mixed>
     */
    private static function column(string $key, string $type, ?string $locale): array
    {
        return ['key' => $key, 'type' => $type, 'filterValue' => 'marker*', 'locale' => $locale];
    }

    /**
     * @param string[]|null $allowedLanguages
     */
    private function searchOf(?User $owner): SearchInterface
    {
        return $this->makeEmpty(SearchInterface::class, ['getUser' => $owner]);
    }

    private function buildFilter(?array $allowedLanguages): ColumnFilterLanguageFilter
    {
        return $this->createFilter($this->makeEmpty(LocalizedFieldViewPermissionServiceInterface::class, [
            'getAllowedLanguages' => $allowedLanguages,
            'getValidLanguages' => ['en', 'de', 'fr', 'id'],
        ]));
    }

    private function createFilter(
        LocalizedFieldViewPermissionServiceInterface $permissions
    ): ColumnFilterLanguageFilter {
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $this->makeEmpty(UserInterface::class),
        ]);

        return new ColumnFilterLanguageFilter($security, $permissions);
    }

    /**
     * @param array<int, mixed> $columnFilters
     */
    private function parameter(array $columnFilters): ColumnFiltersParameterInterface
    {
        return $this->makeEmpty(ColumnFiltersParameterInterface::class, [
            'getColumnFilters' => $columnFilters,
        ]);
    }
}
