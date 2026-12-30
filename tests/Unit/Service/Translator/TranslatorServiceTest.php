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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Service\Translator;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\CacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Filter\MappedParameter\FilterParameter;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\FilterMapperServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\ListingFilterInterface;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\CollectionFilterParameter;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\Filter\SortFilter;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Hydrator\TranslationsHydrator;
use Pimcore\Bundle\StudioBackendBundle\Translation\Hydrator\TranslationsHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Repository\TranslationRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Schema\CreateTranslation;
use Pimcore\Bundle\StudioBackendBundle\Translation\Schema\CreateTranslationData;
use Pimcore\Bundle\StudioBackendBundle\Translation\Schema\Translations;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\TranslatorService;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\TranslatorServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\PublicTranslations;
use Pimcore\Config;
use Pimcore\Model\Translation as TranslationModel;
use Pimcore\Model\Translation\Listing;
use Pimcore\Model\UserInterface;
use Pimcore\Translation\Translator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function count;

final class TranslatorServiceTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testGetAllTranslations(): void
    {
        $translatorService = $this->mockTranslatorService();
        $locale = 'en';

        $translations = $translatorService->getAllTranslationsByLocale($locale, true);

        $this->assertEquals($locale, $translations->getLocale());
        $this->assertEmpty($translations->getKeys());
    }

    public function testGetAllTranslationsNotLoggedIn(): void
    {
        $translatorService = $this->mockTranslatorService(false);
        $locale = 'en';

        $translations = $translatorService->getAllTranslationsByLocale($locale, true);

        $this->assertEquals($locale, $translations->getLocale());
        $this->assertCount(count(PublicTranslations::PUBLIC_KEYS), $translations->getKeys());
    }

    public function testLoginErrorDialogKeysArePublic(): void
    {
        $translatorService = $this->mockTranslatorService(false);

        $keys = $translatorService->getAllTranslationsByLocale('en', true)->getKeys();

        $this->assertArrayHasKey('error', $keys);
        $this->assertArrayHasKey('alert-modal.ok-text', $keys);
    }

    /**
     * The code and setup steps are shown before the login is finished.
     */
    public function testTwoFactorStepKeysArePublic(): void
    {
        $translatorService = $this->mockTranslatorService(false);

        $keys = $translatorService->getAllTranslationsByLocale('en', true)->getKeys();

        foreach ([
            'two-factor-form.description',
            'two-factor-form.code.placeholder',
            'two-factor-form.code.required',
            'two-factor-form.code.invalid-format',
            'two-factor-form.verify',
            'two-factor-form.error',
            'two-factor-form.too-many-attempts',
            'two-factor-form.back',
            'two-factor-setup-form.description',
            'two-factor-setup-form.manual-entry',
            'two-factor-setup-form.confirm',
            'two-factor-setup-form.load-error',
            'two-factor-setup-form.expired',
        ] as $key) {
            $this->assertArrayHasKey($key, $keys);
        }
    }

    /**
     * Maintenance mode can start while the login page is open, so its notice can show before the login.
     */
    public function testMaintenanceModeNoticeKeysArePublic(): void
    {
        $translatorService = $this->mockTranslatorService(false);

        $keys = $translatorService->getAllTranslationsByLocale('en', true)->getKeys();

        foreach ([
            'maintenance-mode.locked-out.title',
            'maintenance-mode.locked-out.text',
            'maintenance-mode.locked-out.reload',
        ] as $key) {
            $this->assertArrayHasKey($key, $keys);
        }
    }

    /**
     * @throws Exception
     */
    public function testGetTranslationsForKeys(): void
    {
        $translatorService = $this->mockTranslatorService();
        $locale = 'fr';
        $keys = PublicTranslations::PUBLIC_KEYS;

        $translations = $translatorService->getTranslationsForKeys($locale, $keys);

        $this->assertEquals($locale, $translations->getLocale());
        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $translations->getKeys());
        }
    }

    /**
     * @throws Exception
     */
    public function testGetTranslationListUsesDomainSpecificLanguages(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $websiteLanguages = ['en', 'fr', 'fr_BE', 'nl_BE'];

        $languageService = $this->createMock(LanguageServiceInterface::class);
        $languageService->expects($this->once())
            ->method('getTranslationAllowedLanguages')
            ->with($user, 'messages')
            ->willReturn($websiteLanguages);

        $listing = $this->createMock(Listing::class);
        $listing->expects($this->once())
            ->method('setLanguages')
            ->with($websiteLanguages);
        $listing->expects($this->once())
            ->method('addConditionParam')
            ->with('1 = 1');

        $repository = $this->createMock(TranslationRepositoryInterface::class);
        $repository->method('getTranslationList')->willReturn($listing);
        $repository->expects($this->once())
            ->method('joinLanguageColumns')
            ->with($listing, ['fr_BE'], 'messages')
            ->willReturn($listing);
        $repository->method('qualifyMainTableOrderKeys')->willReturnArgument(0);

        $listingFilter = $this->makeEmpty(ListingFilterInterface::class, [
            'applyFilters' => $listing,
        ]);

        $filterParameter = new FilterParameter(sortFilter: new SortFilter('fr_BE', 'DESC'));

        $translatorService = $this->mockTranslatorService(
            repository: $repository,
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'isLoggedIn' => true,
                'getCurrentUser' => $user,
            ]),
            languageService: $languageService,
            listingFilter: $listingFilter,
            filterMapper: $this->makeEmpty(FilterMapperServiceInterface::class, [
                'getFilterParameters' => $filterParameter,
            ]),
        );

        $parameter = new CollectionFilterParameter($filterParameter);

        $this->assertSame($listing, $translatorService->getTranslationList('messages', $parameter));
    }

    /**
     * @throws Exception
     */
    public function testListTranslationsOnlyReturnsAllowedLanguages(): void
    {
        $user = $this->makeEmpty(UserInterface::class);

        $translation = new TranslationModel();
        $translation->setKey('pme_key');
        $translation->setType('simple');
        $translation->setTranslations(['en' => 'Car', 'de' => 'Auto', 'cs' => 'Auto cs', 'fr_BE' => 'Voiture']);

        $listing = $this->createMock(Listing::class);
        $listing->method('getTranslations')->willReturn([$translation]);
        $listing->method('count')->willReturn(1);

        $repository = $this->createMock(TranslationRepositoryInterface::class);
        $repository->method('getTranslationList')->willReturn($listing);

        $translatorService = $this->mockTranslatorService(
            repository: $repository,
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'isLoggedIn' => true,
                'getCurrentUser' => $user,
            ]),
            languageService: $this->makeEmpty(LanguageServiceInterface::class, [
                'getTranslationAllowedLanguages' => ['en', 'fr_BE'],
            ]),
            translationsHydrator: new class implements TranslationsHydratorInterface {
                public function hydrate(TranslationModel $translation): Translations
                {
                    $schema = (new TranslationsHydrator())->hydrate($translation);
                    $schema->addAdditionalAttribute('pme_meta', 'kept');

                    return $schema;
                }
            },
        );

        $items = $translatorService->listTranslations('admin', new CollectionFilterParameter())->getItems();

        $this->assertCount(1, $items);
        $this->assertSame('pme_key', $items[0]->getKey());
        $this->assertSame(['en' => 'Car', 'fr_BE' => 'Voiture'], $items[0]->getTranslations());
        $this->assertSame(['pme_meta' => 'kept'], $items[0]->getAdditionalAttributes());
    }

    /**
     * @throws Exception
     */
    public function testGetTranslationListJoinsLanguagesOfAdditionalSortFilters(): void
    {
        $listing = $this->createMock(Listing::class);

        $repository = $this->createMock(TranslationRepositoryInterface::class);
        $repository->method('getTranslationList')->willReturn($listing);
        $repository->expects($this->once())
            ->method('joinLanguageColumns')
            ->with($listing, ['fr_BE', 'nl_BE'], 'messages')
            ->willReturn($listing);

        $filterParameter = new FilterParameter(
            sortFilter: new SortFilter('key', 'ASC'),
            additionalSortFilters: [new SortFilter('fr_BE', 'DESC'), new SortFilter('nl_BE', 'ASC')]
        );

        $translatorService = $this->mockTranslatorService(
            repository: $repository,
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->makeEmpty(UserInterface::class),
            ]),
            languageService: $this->makeEmpty(LanguageServiceInterface::class, [
                'getTranslationAllowedLanguages' => ['en', 'fr_BE', 'nl_BE'],
            ]),
            listingFilter: $this->makeEmpty(ListingFilterInterface::class, [
                'applyFilters' => $listing,
            ]),
            filterMapper: $this->makeEmpty(FilterMapperServiceInterface::class, [
                'getFilterParameters' => $filterParameter,
            ]),
        );

        $translatorService->getTranslationList('messages', new CollectionFilterParameter($filterParameter));
    }

    /**
     * @throws Exception
     */
    public function testGetTranslationListQualifiesMainTableOrderKeysWhenLanguagesAreJoined(): void
    {
        $listing = $this->createMock(Listing::class);

        $repository = $this->createMock(TranslationRepositoryInterface::class);
        $repository->method('getTranslationList')->willReturn($listing);
        $repository->expects($this->once())
            ->method('joinLanguageColumns')
            ->with($listing, ['de'], 'messages')
            ->willReturn($listing);
        // Every joined language table has its own `type` and `key` column, so the sorted listing must be qualified
        $repository->expects($this->once())
            ->method('qualifyMainTableOrderKeys')
            ->with($listing)
            ->willReturn($listing);

        $filterParameter = new FilterParameter(
            sortFilter: new SortFilter('type', 'ASC'),
            additionalSortFilters: [new SortFilter('key', 'ASC'), new SortFilter('de', 'DESC')]
        );

        $translatorService = $this->mockTranslatorService(
            repository: $repository,
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->makeEmpty(UserInterface::class),
            ]),
            languageService: $this->makeEmpty(LanguageServiceInterface::class, [
                'getTranslationAllowedLanguages' => ['en', 'de'],
            ]),
            listingFilter: $this->makeEmpty(ListingFilterInterface::class, [
                'applyFilters' => $listing,
            ]),
            filterMapper: $this->makeEmpty(FilterMapperServiceInterface::class, [
                'getFilterParameters' => $filterParameter,
            ]),
        );

        $this->assertSame(
            $listing,
            $translatorService->getTranslationList('messages', new CollectionFilterParameter($filterParameter))
        );
    }

    /**
     * @throws Exception
     */
    public function testGetTranslationListWithoutFiltersUsesDomainSpecificLanguages(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $websiteLanguages = ['fr_BE'];

        $listing = $this->createMock(Listing::class);
        $listing->expects($this->once())
            ->method('setLanguages')
            ->with($websiteLanguages);
        // The core listing cache is not scoped by languages, so it must be bypassed
        $listing->expects($this->once())
            ->method('addConditionParam')
            ->with('1 = 1');

        $translatorService = $this->mockTranslatorService(
            repository: $this->makeEmpty(TranslationRepositoryInterface::class, [
                'getTranslationList' => $listing,
            ]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $user,
            ]),
            languageService: $this->makeEmpty(LanguageServiceInterface::class, [
                'getTranslationAllowedLanguages' => $websiteLanguages,
            ]),
        );

        $this->assertSame(
            $listing,
            $translatorService->getTranslationList('messages', new CollectionFilterParameter())
        );
    }

    /**
     * The admin domain needs admin_translations: the list and the create ask the language service
     * for the current user and stop before the repository is reached
     *
     * @throws Exception
     */
    public function testListOfADomainTheUserMayNotAccessIsRefused(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $languageService = $this->createMock(LanguageServiceInterface::class);
        $languageService->expects($this->once())
            ->method('validateAdminPermission')
            ->with($user, 'admin')
            ->willThrowException(new ForbiddenException('User does not have permission: admin_translations'));
        $languageService->expects($this->never())->method('getTranslationAllowedLanguages');

        $repository = $this->createMock(TranslationRepositoryInterface::class);
        $repository->expects($this->never())->method('getTranslationList');

        $translatorService = $this->mockTranslatorService(
            repository: $repository,
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'isLoggedIn' => true,
                'getCurrentUser' => $user,
            ]),
            languageService: $languageService,
        );

        $this->expectException(ForbiddenException::class);
        $translatorService->listTranslations('admin', new CollectionFilterParameter());
    }

    /**
     * @throws Exception
     */
    public function testCreateOfADomainTheUserMayNotAccessWritesNothing(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $languageService = $this->createMock(LanguageServiceInterface::class);
        $languageService->method('validateAdminPermission')
            ->willReturnCallback(static function (UserInterface $user, string $domain): void {
                if ($domain === 'admin') {
                    throw new ForbiddenException('User does not have permission: admin_translations');
                }
            });

        $repository = $this->createMock(TranslationRepositoryInterface::class);
        $repository->expects($this->never())->method('createTranslations');

        $translatorService = $this->mockTranslatorService(
            repository: $repository,
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'isLoggedIn' => true,
                'getCurrentUser' => $user,
            ]),
            languageService: $languageService,
        );

        $this->expectException(ForbiddenException::class);
        $translatorService->createTranslations(new CreateTranslation(false, [
            new CreateTranslationData('pme_key', 'simple', 'studio'),
            new CreateTranslationData('pme_key_2', 'simple', 'admin'),
        ]));
    }

    /**
     * @throws Exception
     */
    public function testCreateOfAllowedDomainsReachesTheRepository(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $data = [
            new CreateTranslationData('pme_key', 'simple', 'studio'),
            new CreateTranslationData('pme_key_2', 'simple', 'admin'),
        ];
        $languageService = $this->createMock(LanguageServiceInterface::class);
        $languageService->expects($this->exactly(2))->method('validateAdminPermission');

        $repository = $this->createMock(TranslationRepositoryInterface::class);
        $repository->expects($this->once())->method('createTranslations')->with(true, $data);

        $translatorService = $this->mockTranslatorService(
            repository: $repository,
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'isLoggedIn' => true,
                'getCurrentUser' => $user,
            ]),
            languageService: $languageService,
        );

        $translatorService->createTranslations(new CreateTranslation(true, $data));
    }

    /**
     * @throws Exception
     */
    private function mockTranslatorService(
        bool $loggedIn = true,
        ?TranslationRepositoryInterface $repository = null,
        ?SecurityServiceInterface $securityService = null,
        ?LanguageServiceInterface $languageService = null,
        ?ListingFilterInterface $listingFilter = null,
        ?FilterMapperServiceInterface $filterMapper = null,
        ?TranslationsHydratorInterface $translationsHydrator = null,
    ): TranslatorServiceInterface {
        $translator = $this->makeEmpty(Translator::class);
        $repository ??= $this->makeEmpty(TranslationRepositoryInterface::class);
        $securityService ??= $this->makeEmpty(SecurityServiceInterface::class, [
            'isLoggedIn' => $loggedIn,
        ]);
        $languageService ??= $this->makeEmpty(LanguageServiceInterface::class);
        $listingFilter ??= $this->makeEmpty(ListingFilterInterface::class);
        $filterMapper ??= $this->makeEmpty(FilterMapperServiceInterface::class);
        $translationsHydrator ??= $this->makeEmpty(TranslationsHydratorInterface::class);
        $eventDispatcher = $this->makeEmpty(EventDispatcherInterface::class);
        $cacheResolver = $this->makeEmpty(CacheResolverInterface::class);
        $toolResolver = $this->makeEmpty(ToolResolverInterface::class);

        return new TranslatorService(
            new Config(),
            $translator,
            $repository,
            $securityService,
            $languageService,
            $listingFilter,
            $filterMapper,
            $translationsHydrator,
            $eventDispatcher,
            $cacheResolver,
            $toolResolver
        );
    }
}
