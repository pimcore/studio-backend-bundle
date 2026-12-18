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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\Objectbrick\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Filter\SortFilter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\AssetQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\SortFilter as SortFilterParameter;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\SortFilterParameterInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LocalizedFieldViewPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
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
            'language of a brick attribute' => [[new SortFilterParameter('bricks.Engine.title', 'asc', 'de')]],
            'brick called like a forbidden language' => [[new SortFilterParameter('bricks.de.power')]],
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
            'getSearch' => $this->searchOf(null),
            'orderByField' => Expected::never(),
        ]);

        $this->expectException(ForbiddenException::class);
        $this->buildFilter(['en'])->apply($this->parameter($sortFilters), $query);
    }

    public function testAllowedLanguageAndPlainKeysStillWork(): void
    {
        $sorted = [];
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'getSearch' => $this->searchOf(null),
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
        $filter = new SortFilter(
            $this->makeEmpty(ClassDefinitionResolverInterface::class),
            $this->makeEmpty(DefinitionResolverInterface::class),
            $security,
            $permissions,
        );
        $filter->apply($this->parameter([new SortFilterParameter('notes', 'asc', 'de')]), $query);
    }

    public function testBrickAttributesCalledLikeALanguageAreNotMistakenForOne(): void
    {
        $sorted = [];
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'getSearch' => $this->searchOf(null),
            'orderByField' => Expected::exactly(2, function (string $field) use (&$sorted, &$query) {
                $sorted[] = $field;

                return $query;
            }),
        ]);

        $this->buildFilter(['en'])->apply($this->parameter([
            new SortFilterParameter('bricks.Engine.id'),
            new SortFilterParameter('bricks.Engine.title', 'asc', 'en'),
        ]), $query);

        $this->assertSame(['bricks.Engine.id', 'bricks.Engine.title.en'], $sorted);
    }

    public function testUnrestrictedUserKeepsAllLanguages(): void
    {
        $query = $this->makeEmpty(DataObjectQueryInterface::class, [
            'getSearch' => $this->searchOf(null),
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
    private function searchOf(?User $owner): SearchInterface
    {
        return $this->makeEmpty(SearchInterface::class, ['getUser' => $owner]);
    }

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
