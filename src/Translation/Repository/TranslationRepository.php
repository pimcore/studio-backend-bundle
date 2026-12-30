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

namespace Pimcore\Bundle\StudioBackendBundle\Translation\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder as DoctrineQueryBuilder;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementExistsException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidLocaleException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Setting\Provider\SettingsProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Schema\CreateTranslationData;
use Pimcore\Bundle\StudioBackendBundle\Translation\Schema\UpdateTranslation;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\TranslatorServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Pimcore\Config;
use Pimcore\Model\Translation;
use Pimcore\Model\Translation\Listing;
use function array_map;
use function array_unique;
use function array_values;
use function in_array;
use function sprintf;
use function trim;

/**
 * @internal
 */
final class TranslationRepository implements TranslationRepositoryInterface
{
    private const array MAIN_TABLE_ORDER_KEYS = ['key', 'type'];

    private ?array $systemSettings = null;

    public function __construct(
        private readonly SettingsProviderInterface $systemSettingsProvider,
        private readonly Connection $db,
        private readonly SecurityServiceInterface $securityService,
        private readonly Config $config,
        private readonly bool $autoCreateMissingKeys = true,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function createTranslations(bool $throwError, array $translationData): void
    {
        $this->assertCreatePermissions($translationData);

        /** @var CreateTranslationData $translation */
        foreach ($translationData as $translation) {
            if ($this->getTranslationByKey($translation->getKey(), $translation->getDomain()) !== null) {
                if ($throwError) {
                    throw new ElementExistsException(
                        sprintf('Translation with the key (%s) already exists.', $translation->getKey())
                    );
                }

                continue;
            }

            $this->createTranslationEntry(
                $translation->getKey(),
                $translation->getType(),
                $translation->getDomain()
            );
        }
    }

    /**
     * The Studio UI reports missing keys of the `studio` domain for every user, so that domain stays open
     * as long as `auto_create_missing_keys` is on. Everything else needs the `translations` permission.
     * Nothing is written before every entry passed.
     *
     * @param CreateTranslationData[] $translationData
     */
    private function assertCreatePermissions(array $translationData): void
    {
        $hasPermissions = $this->securityService->getCurrentUser()->isAllowed(UserPermissions::TRANSLATIONS->value);
        if ($hasPermissions) {
            return;
        }

        foreach ($translationData as $translation) {
            $isOpenStudioDomain = $this->autoCreateMissingKeys
                && $translation->getDomain() === TranslatorServiceInterface::DOMAIN;

            if (!$isOpenStudioDomain) {
                throw new ForbiddenException('You do not have required permissions for this action');
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function updateTranslations(string $domain, UpdateTranslation $updateData): void
    {
        $translation = $this->getTranslationByKey($updateData->getKey(), $domain);
        if ($translation === null) {
            throw new NotFoundException('translation', $updateData->getKey(), 'key');
        }
        if ($updateData->getType() !== null) {
            $translation->setType($updateData->getType());
        }
        $translation->setModificationDate(time());

        foreach ($updateData->getTranslationData() as $data) {
            $this->validateLocale($data->getLocale());
            $translation->addTranslation($data->getLocale(), $data->getTranslation());
        }

        $translation->save();
    }

    public function deleteTranslation(string $key, string $domain): void
    {
        $translation = $this->getTranslationByKey($key, $domain);
        if ($translation === null) {
            throw new NotFoundException('translation', $key, 'key');
        }

        $translation->delete();
    }

    public function createDummyTranslation(string $domain, array $allowedLanguages): Translation
    {
        $translation = new Translation();
        if (in_array($domain, [TranslatorServiceInterface::DOMAIN, 'admin'], true)) {
            $translation->setDomain($domain);
        }

        foreach ($allowedLanguages as $language) {
            $translation->addTranslation($language, '');
        }

        return $translation;
    }

    /**
     * This joins the language by key to their own columns in the listing.
     * This is useful for listing translations in the grid with filters and pagination.
     */
    public function joinLanguageColumns(Listing $listing, array $languages, string $domain): Listing
    {
        $db = $this->db;
        $tableName = $this->getTableNameByDomain($domain);
        $listing->onCreateQueryBuilder(
            function (DoctrineQueryBuilder $select) use ($languages, $tableName, $db) {

                $alreadyJoined = [];
                foreach ($languages as $join) {
                    if (in_array($join, $alreadyJoined, true)) {
                        continue;
                    }

                    $alias = $db->quoteIdentifier($join);
                    $select->addSelect($alias . '.text AS ' . $alias);
                    $select->leftJoin(
                        $tableName,
                        $tableName,
                        $alias,
                        '('
                        . $alias . '.key = ' . $tableName . '.key'
                        . ' and ' . $alias . '.language = ' . $db->quote($join)
                        . ')'
                    );
                    $alreadyJoined[] = $join;
                }
            }
        );

        return $listing;
    }

    public function qualifyMainTableOrderKeys(Listing $listing): Listing
    {
        $tableName = $listing->getDao()->getDatabaseTableName();
        $listing->setOrderKey(
            array_map(
                static fn (string $orderKey): string => in_array(
                    trim($orderKey, '`'),
                    self::MAIN_TABLE_ORDER_KEYS,
                    true
                ) ? $tableName . '.' . $orderKey : $orderKey,
                $listing->getOrderKey()
            ),
            false
        );

        return $listing;
    }

    public function addSearchCondition(Listing $listing, string $searchTerm): Listing
    {
        $tableName = $this->getTableNameByDomain($listing->getDomain());
        $key = $tableName . '.key';
        $text = $tableName . '.text';
        $listing->addConditionParam(
            '(lower(' . $key . ') LIKE :filterTerm OR lower('. $text .') LIKE :filterTerm)',
            ['filterTerm' => '%' . mb_strtolower($searchTerm) . '%']
        );

        return $listing;
    }

    public function getTranslationKeysWithTextFilter(
        string $filterTerm,
        string $language,
        string $domain = TranslatorServiceInterface::DOMAIN,
    ): array {
        $list = $this->getTranslationList($domain);
        $list->addConditionParam('language=? AND text LIKE ?', [$language, '%'.$filterTerm.'%']);

        $keys = [];

        foreach ($list->getTranslations() as $translation) {
            $keys[] = $translation->getKey();
        }

        return $keys;
    }

    public function getTranslationList(string $domain = TranslatorServiceInterface::DOMAIN): Listing
    {
        $this->assertValidDomain($domain);

        $list = new Translation\Listing();
        $list->setDomain($domain);

        return $list;
    }

    private function getTableNameByDomain(string $domain): string
    {
        $translation = new Translation();
        $translation->setDomain($domain);

        return $translation->getDao()->getDatabaseTableName();
    }

    private function createTranslationEntry(string $key, string $type, string $domain): void
    {
        $t = new Translation();
        $t->setDomain($domain);
        $t->setKey($key);
        $t->setType($type);
        $t->setCreationDate(time());
        $t->setModificationDate(time());
        $this->setNewValues($t);
        $t->save();
    }

    private function setNewValues(Translation $translation): void
    {
        foreach ($this->getValidLanguages() as $language) {
            $translation->addTranslation($language, '');
        }
    }

    /**
     * Resolved on first use and memoised: the system settings cannot be read in the constructor,
     * because they throw when a configured error document is missing.
     */
    private function getValidLanguages(): array
    {
        $this->systemSettings ??= $this->systemSettingsProvider->getSettings();

        return $this->systemSettings['validLanguages'] ?? [];
    }

    private function getTranslationByKey(string $key, string $domain): ?Translation
    {
        $list = $this->getTranslationList($domain);
        $list->setLimit(1);
        $list->addConditionParam('`key` = ?', $key);

        return !empty($list->load()) ? $list->current() : null;
    }

    /**
     * @throws InvalidLocaleException
     */
    private function validateLocale(string $locale): void
    {
        if (!in_array($locale, $this->getValidLanguages(), true)) {
            throw new InvalidLocaleException($locale);
        }
    }

    /**
     * @throws NotFoundException
     */
    private function assertValidDomain(string $domain): void
    {
        $allowedDomains = array_values(array_unique($this->config['translations']['domains'] ?? []));
        if (!in_array($domain, $allowedDomains, true)) {
            throw new NotFoundException('Translation Domain', $domain);
        }
    }
}
