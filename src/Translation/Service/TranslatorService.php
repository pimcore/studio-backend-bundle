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

namespace Pimcore\Bundle\StudioBackendBundle\Translation\Service;

use Exception;
use InvalidArgumentException;
use Locale;
use Pimcore\Bundle\StaticResolverBundle\Lib\CacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidLocaleException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException as StudioNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Filter\FilterType;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\FilterMapperServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\ListingFilterInterface;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\CollectionFilterParameter;
use Pimcore\Bundle\StudioBackendBundle\Response\Collection;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Event\TranslationsEvent;
use Pimcore\Bundle\StudioBackendBundle\Translation\Hydrator\TranslationsHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\MappedParameter\UpdateParameter;
use Pimcore\Bundle\StudioBackendBundle\Translation\Repository\TranslationRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Schema\CreateTranslation;
use Pimcore\Bundle\StudioBackendBundle\Translation\Schema\Translation;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\PublicTranslations;
use Pimcore\Config;
use Pimcore\Model\Exception\NotFoundException;
use Pimcore\Model\Translation\Listing;
use Pimcore\Translation\Translator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use function array_key_exists;
use function in_array;

/**
 * @internal
 */
final readonly class TranslatorService implements TranslatorServiceInterface
{
    private const string API_DOCS_DOMAIN = 'studio_api_docs';

    private const string BYPASS_LISTING_CACHE_CONDITION = '1 = 1';

    private TranslatorBagInterface $translatorBag;

    public function __construct(
        private Config $config,
        private TranslatorInterface $translator,
        private TranslationRepositoryInterface $translationRepository,
        private SecurityServiceInterface $securityService,
        private LanguageServiceInterface $languageService,
        private ListingFilterInterface $listingFilter,
        private FilterMapperServiceInterface $filterMapper,
        private TranslationsHydratorInterface $translationsHydrator,
        private EventDispatcherInterface $eventDispatcher,
        private CacheResolverInterface $cacheResolver,
        private ToolResolverInterface $toolResolver,
    ) {
        $this->translatorBag = $this->getTranslatorBag();
    }

    /**
     * {@inheritdoc}
     */
    public function createTranslations(CreateTranslation $parameter): void
    {
        // Checked for every domain before the first row is written, so a refused payload creates nothing
        foreach ($parameter->getTranslationData() as $translationData) {
            $this->assertDomainAccess($translationData->getDomain());
        }

        $this->translationRepository->createTranslations(
            $parameter->isErrorOnDuplicate(),
            $parameter->getTranslationData()
        );
    }

    /**
     * {@inheritdoc}
     */
    public function updateTranslations(string $domain, UpdateParameter $parameter): void
    {
        foreach ($parameter->getData() as $updateData) {
            $this->translationRepository->updateTranslations($domain, $updateData);
        }
    }

    /**
     * @throws InvalidLocaleException
     */
    public function getAllTranslationsByLocale(string $locale, bool $useFallback): Translation
    {
        try {
            if ($this->translatorBag instanceof Translator) {
                $this->translatorBag->lazyInitialize(self::DOMAIN, $locale);
            }

            if (!$this->securityService->isLoggedIn()) {
                return $this->getTranslationsForKeys($locale, PublicTranslations::PUBLIC_KEYS);
            }

            $catalogue = $this->translatorBag->getCatalogue($locale)->all(self::DOMAIN);

        } catch (InvalidArgumentException) {
            throw new InvalidLocaleException($locale);
        }

        if ($useFallback) {
            $catalogue = $this->applyFallback($locale, $catalogue);
        }

        return new Translation(
            $locale,
            $catalogue,
            $useFallback
        );
    }

    /**
     * @throws InvalidLocaleException
     */
    public function getTranslationsForKeys(string $locale, array $keys): Translation
    {
        $translations = [];

        foreach ($keys as $key) {
            $translations[$key] = $this->translate($key);
        }

        return new Translation($locale, $translations);
    }

    public function deleteTranslationByKey(string $key, string $domain): void
    {
        $this->translationRepository->deleteTranslation($key, $domain);
    }

    public function translate(string $message, array $params = []): string
    {
        return $this->translator->trans($message, $params, self::DOMAIN);
    }

    public function translateApiDocs(string $message, string $locale = 'en'): string
    {
        return $this->translator->trans($message, [], self::API_DOCS_DOMAIN, $locale);
    }

    public function getAvailableDomains(): array
    {
        $domains = array_values(array_unique($this->config['translations']['domains'] ?? []));

        $availableDomains = [];
        foreach ($domains as $domain) {
            $availableDomains[] = [
                'domain' => $domain,
                'isFrontendDomain' => $domain !== 'studio',
            ];
        }

        return $availableDomains;
    }

    public function getAvailableLocales(): array
    {
        try {
            $locales = $this->toolResolver->getSupportedLocales();
        } catch (Exception) {
            $locales = [];
        }

        $availableLocales = [];
        foreach ($locales as $locale => $name) {
            $availableLocales[] = [
                'locale' => $locale,
                'displayName' => $name,
            ];
        }

        return $availableLocales;
    }

    public function listTranslations(string $domain, CollectionFilterParameter $parameter): Collection
    {
        $translations = [];
        $allowedLanguages = $this->getAllowedLanguages($domain);
        $list = $this->getTranslationList($domain, $parameter);
        foreach ($list->getTranslations() as $translation) {
            // The core listing ignores the requested languages for the admin domain and returns every language.
            $translation = $this->translationsHydrator->hydrate(
                $translation
            )->withLanguages($allowedLanguages);

            $this->eventDispatcher->dispatch(
                new TranslationsEvent($translation),
                TranslationsEvent::EVENT_NAME
            );

            $translations[] = $translation;
        }

        return new Collection(
            $list->count(),
            $translations
        );
    }

    public function getTranslationList(string $domain, CollectionFilterParameter $parameter): Listing
    {
        $validLanguages = $this->getAllowedLanguages($domain);

        $list = $this->translationRepository->getTranslationList($domain);
        $list->setLanguages($validLanguages);
        // The core listing caches loaded translations by query only, not by languages.
        // Any condition param bypasses that cache, so users with different languages never share results.
        $list->addConditionParam(self::BYPASS_LISTING_CACHE_CONDITION);

        $filters = $parameter->getFilters();
        if (null === $filters) {
            return $list;
        }

        $joins = [];
        foreach ($filters->getSortFilters() as $sortFilter) {
            if (in_array($sortFilter->getKey(), $validLanguages, true)) {
                $joins[] = $sortFilter->getKey();
            }
        }

        foreach ($filters->getColumnFilters() as $columnFilter) {
            if (
                !array_key_exists('key', $columnFilter) ||
                !in_array($columnFilter['key'], $validLanguages, true)
            ) {
                continue;
            }
            $joins[] = $columnFilter['key'];
        }

        $this->translationRepository->joinLanguageColumns($list, $joins, $domain);

        $searchFilter = $filters->getSimpleColumnFilterByType(FilterType::SEARCH->value);

        if ($searchFilter) {
            $list = $this->translationRepository->addSearchCondition($list, $searchFilter->getFilterValue());
        }

        $list = $this->listingFilter->applyFilters(
            $this->filterMapper->getFilterParameters($parameter),
            $list
        );

        if ($joins === []) {
            return $list;
        }

        return $this->translationRepository->qualifyMainTableOrderKeys($list);
    }

    /**
     * @return string[]
     */
    private function getAllowedLanguages(string $domain): array
    {
        $this->assertDomainAccess($domain);

        return $this->languageService->getTranslationAllowedLanguages(
            $this->securityService->getCurrentUser(),
            $domain
        );
    }

    /**
     * The `admin` domain needs the `admin_translations` permission on top of `translations`.
     */
    private function assertDomainAccess(string $domain): void
    {
        $this->languageService->validateAdminPermission($this->securityService->getCurrentUser(), $domain);
    }

    private function getTranslatorBag(): TranslatorBagInterface
    {
        if (!$this->translator instanceof TranslatorBagInterface) {
            throw new InvalidArgumentException('Translator must implement TranslatorBagInterface');
        }

        return $this->translator;
    }

    private function applyFallback(string $locale, array $translations): array
    {
        $fallbackLanguages = $this->getFallbackLocals($locale);

        foreach ($fallbackLanguages as $fallbackLanguage) {
            if ($this->translatorBag instanceof Translator) {
                $this->translatorBag->lazyInitialize(self::DOMAIN, $locale);
            }

            $catalogue = $this->translatorBag->getCatalogue($fallbackLanguage)->all(self::DOMAIN);
            foreach ($catalogue as $key => $value) {
                if (empty($translations[$key])) {
                    $translations[$key] = $value;
                }
            }
        }

        return $translations;
    }

    private function getFallbackLocals(string $local): array
    {
        $fallbackLanguages  = [];
        if (null !== Locale::getRegion($local)) {
            $fallbackLanguages[] = Locale::getPrimaryLanguage($local);
        }

        if ($local !== 'en') {
            $fallbackLanguages[] = 'en';
        }

        return $fallbackLanguages;
    }

    public function cleanup(string $domain): void
    {
        try {
            $list = $this->translationRepository->getTranslationList($domain);
            $list->cleanup();
        } catch (NotFoundException) {
            throw new StudioNotFoundException('Translation Domain', $domain);
        }

        $this->cacheResolver->clearTags(['translator', 'translate']);
    }
}
