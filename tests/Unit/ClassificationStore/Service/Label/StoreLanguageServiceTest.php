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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Label;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\StoreRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreLanguageService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreLanguageStorageInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;

/**
 * What the language endpoint answers with, and the one thing the read alone cannot say: a store
 * that is not there holds no labels, and so does a store that is there and empty. Only the store
 * lookup tells those apart, so it happens first and its absence is a 404 rather than an empty list
 * a picker would show as "this store has no languages".
 *
 * @internal
 */
final class StoreLanguageServiceTest extends Unit
{
    private const int STORE_ID = 7;

    private const string STORE_TYPE = 'store configuration';

    /** Whether the languages were read at all; a 404 must not reach the database. */
    private bool $languagesRead = false;

    protected function _before(): void
    {
        $this->languagesRead = false;
    }

    public function testTheStoresLanguagesAreAnsweredUnderTheStoreTheyWereAskedFor(): void
    {
        $answer = $this->service($this->foundStore(), ['de', 'en'])->getStoreLanguages(self::STORE_ID);

        $this->assertSame(self::STORE_ID, $answer->getStoreId());
        $this->assertSame(['de', 'en'], $answer->getLanguages());
    }

    public function testAStoreHoldingNoLabelsAnswersWithAnEmptyList(): void
    {
        $answer = $this->service($this->foundStore(), [])->getStoreLanguages(self::STORE_ID);

        $this->assertSame([], $answer->getLanguages());
    }

    public function testAStoreThatIsNotThereIsRefusedWithoutReadingAnyLanguage(): void
    {
        $service = $this->service($this->missingStore(), ['de']);

        try {
            $service->getStoreLanguages(self::STORE_ID);
            $this->fail('Expected the unknown store to be refused.');
        } catch (NotFoundException $exception) {
            $this->assertStringContainsString((string) self::STORE_ID, $exception->getMessage());
        }

        $this->assertFalse($this->languagesRead);
    }

    /**
     * @param string[] $languages
     */
    private function service(StoreRepositoryInterface $storeRepository, array $languages): StoreLanguageService
    {
        $storage = $this->makeEmpty(StoreLanguageStorageInterface::class, [
            'getLanguages' => function () use ($languages): array {
                $this->languagesRead = true;

                return $languages;
            },
        ]);

        return new StoreLanguageService($storeRepository, $storage);
    }

    private function foundStore(): StoreRepositoryInterface
    {
        return $this->makeEmpty(StoreRepositoryInterface::class, [
            'getById' => static fn (): StoreConfig => new StoreConfig(),
        ]);
    }

    private function missingStore(): StoreRepositoryInterface
    {
        return $this->makeEmpty(StoreRepositoryInterface::class, [
            'getById' => static function (): StoreConfig {
                throw new NotFoundException(self::STORE_TYPE, self::STORE_ID);
            },
        ]);
    }
}
