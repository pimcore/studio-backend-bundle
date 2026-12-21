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
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Interfaces\SearchInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\PqlFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\AssetQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DocumentQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\Filter\TreePqlServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\ParentIdParameterInterface;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\PqlParameterInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LocalizedFieldViewPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class PqlFilterTest extends Unit
{
    /**
     * @return array<string, array{string}>
     */
    public static function forbiddenQueryProvider(): array
    {
        return [
            'plain field' => ['notes.de like "marker*"'],
            'upper case language' => ['notes.DE like "marker*"'],
            'nested condition' => ['sku = "a" and (name.en = "x" or (notes.de = "b"))'],
            'relation path' => ['rel:Product.notes.de = "b"'],
            'inside a function' => ['lower(notes.de) = "x"'],
            'list operand' => ['notes.de IN ("a", "b")'],
            'localized relation field' => ['rel.de:Product.title = "x"'],
            'field below a language' => ['price.de.value > 3'],
            'language of a brick attribute' => ['bricks.Engine.title.de = "x"'],
            'brick called like a forbidden language' => ['bricks.de.power > 3'],
            'raw query string' => ['QUERY("standard_fields.notes.de:marker*")'],
        ];
    }

    /**
     * @dataProvider forbiddenQueryProvider
     */
    #[DataProvider('forbiddenQueryProvider')]
    public function testForbiddenLanguageIsRejected(string $pql): void
    {
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'getSearch' => $this->searchOf(null),
            'filterByPql' => Expected::never(),
        ]);

        $this->expectException(ForbiddenException::class);
        $this->buildFilter(['en'])->apply($this->pqlParameter($pql), $query);
    }

    public function testTreePathRejectsBeforeAggregation(): void
    {
        $treeService = $this->makeEmpty(TreePqlServiceInterface::class, [
            'getRelevantChildFolderKeys' => Expected::never(),
        ]);
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'getSearch' => $this->searchOf(null),
            'filterByPql' => Expected::never(),
            'filterByTreePql' => Expected::never(),
        ]);
        $parameter = $this->makeEmpty(TreePqlParameter::class, [
            'getPqlQuery' => 'notes.de like "marker*"',
            'getParentId' => 2,
        ]);

        $this->expectException(ForbiddenException::class);
        $this->buildFilter(['en'], $treeService)->apply($parameter, $query);
    }

    public function testRestrictedToNoLanguageRejectsEveryLanguage(): void
    {
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'getSearch' => $this->searchOf(null),
            'filterByPql' => Expected::never(),
        ]);

        $this->expectException(ForbiddenException::class);
        $this->buildFilter([])->apply($this->pqlParameter('name.en = "x"'), $query);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function namesLikeLanguagesProvider(): array
    {
        return [
            'field called like a language' => ['id = 123'],
            'field called like a forbidden language' => ['de = "x"'],
            'field called like a language in a condition' => ['sku = "a" and id > 5'],
            'entity called like a language' => ['rel:de.title = "x"'],
            'field called like a language behind a relation' => ['rel:Product.id = "x"'],
            'brick attribute called like a language' => ['bricks.Engine.id = 1'],
            'brick attribute behind a relation' => ['rel:Product.bricks.Engine.id = 1'],
            'allowed language of a relation field' => ['rel.en:Product.title = "x"'],
        ];
    }

    /**
     * @dataProvider namesLikeLanguagesProvider
     */
    #[DataProvider('namesLikeLanguagesProvider')]
    public function testNamesThatLookLikeLanguagesAreNotMistakenForOne(string $pql): void
    {
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'getSearch' => $this->searchOf(null),
            'filterByPql' => Expected::once(function (string $value) use ($pql) {
                $this->assertSame($pql, $value);

                return $this->makeEmpty(DataObjectQueryInterface::class, ['getSearch' => $this->searchOf(null)]);
            }),
        ]);

        $this->buildFilter(['en'])->apply($this->pqlParameter($pql), $query);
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
        $this->buildFilterWith($security, $permissions)->apply($this->pqlParameter('notes.de = "x"'), $query);
    }

    public function testAllowedLanguageStillWorks(): void
    {
        $pql = 'sku = "a" and notes.en like "b*" and notes.EN = "c" and path = "/de/en"';
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'getSearch' => $this->searchOf(null),
            'filterByPql' => Expected::once(function (string $value) use ($pql) {
                $this->assertSame($pql, $value);

                return $this->makeEmpty(DataObjectQueryInterface::class, ['getSearch' => $this->searchOf(null)]);
            }),
        ]);

        $this->buildFilter(['en'])->apply($this->pqlParameter($pql), $query);
    }

    public function testUnrestrictedUserKeepsAllLanguagesAndQueryStrings(): void
    {
        $pql = 'notes.de like "b*" and QUERY("x")';
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'getSearch' => $this->searchOf(null),
            'filterByPql' => Expected::once(function (string $value) use ($pql) {
                $this->assertSame($pql, $value);

                return $this->makeEmpty(DataObjectQueryInterface::class, ['getSearch' => $this->searchOf(null)]);
            }),
        ]);

        $this->buildFilter(null)->apply($this->pqlParameter($pql), $query);
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function nonDataObjectQueryProvider(): array
    {
        return [
            'asset' => [AssetQueryInterface::class],
            'document' => [DocumentQueryInterface::class],
        ];
    }

    /**
     * @dataProvider nonDataObjectQueryProvider
     */
    #[DataProvider('nonDataObjectQueryProvider')]
    public function testLanguageViewPermissionsOnlyApplyToDataObjects(string $queryClass): void
    {
        $pql = 'title.de like "b*" and QUERY("x")';
        $query = $this->makeEmpty($queryClass, [
            'filterByPql' => Expected::once(function (string $value) use ($pql, $queryClass) {
                $this->assertSame($pql, $value);

                return $this->makeEmpty($queryClass);
            }),
        ]);

        $this->buildFilter(['en'])->apply($this->pqlParameter($pql), $query);
    }

    /**
     * @param string[]|null $allowedLanguages
     */
    private function searchOf(?User $owner): SearchInterface
    {
        return $this->makeEmpty(SearchInterface::class, ['getUser' => $owner]);
    }

    private function buildFilterWith(
        SecurityServiceInterface $security,
        LocalizedFieldViewPermissionServiceInterface $permissions,
    ): PqlFilter {
        return new PqlFilter($this->makeEmpty(TreePqlServiceInterface::class), $security, $permissions);
    }

    private function buildFilter(?array $allowedLanguages, ?TreePqlServiceInterface $treeService = null): PqlFilter
    {
        $user = $this->makeEmpty(UserInterface::class);
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $user,
        ]);
        $permissions = $this->makeEmpty(LocalizedFieldViewPermissionServiceInterface::class, [
            'getAllowedLanguages' => $allowedLanguages,
            'getValidLanguages' => ['en', 'de', 'fr', 'id'],
        ]);

        return new PqlFilter(
            $treeService ?? $this->makeEmpty(TreePqlServiceInterface::class),
            $security,
            $permissions,
        );
    }

    private function pqlParameter(string $pql): PqlParameterInterface
    {
        return $this->makeEmpty(PqlParameterInterface::class, [
            'getPqlQuery' => $pql,
        ]);
    }
}

/**
 * @internal
 */
interface TreePqlParameter extends PqlParameterInterface, ParentIdParameterInterface
{
}
