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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Translation\Repository;

use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Setting\Provider\SettingsProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Repository\TranslationRepository;
use Pimcore\Bundle\StudioBackendBundle\Translation\Schema\CreateTranslationData;
use Pimcore\Config;
use Pimcore\Model\Translation\Listing;
use Pimcore\Model\Translation\Listing\Dao as ListingDao;
use Pimcore\Model\UserInterface;
use ReflectionMethod;

/**
 * @internal
 */
final class TranslationRepositoryTest extends Unit
{
    /**
     * Every joined language column is a self-join of the translations table with its own `key` and `type`
     * columns, so sorting by them must reference the main table (pimcore/platform-version#599).
     *
     * @throws Exception
     */
    public function testQualifyMainTableOrderKeysQualifiesKeyAndTypeOnly(): void
    {
        $listingDao = $this->createMock(ListingDao::class);
        $listingDao->method('getDatabaseTableName')->willReturn('translations_messages');
        $listing = $this->createMock(Listing::class);
        $listing->method('getDao')->willReturn($listingDao);
        // order keys as quoted by the core listing after the sort filter was applied
        $listing->method('getOrderKey')->willReturn(['`type`', '`key`', '`de`']);
        $listing->expects($this->once())
            ->method('setOrderKey')
            ->with(['translations_messages.`type`', 'translations_messages.`key`', '`de`'], false);

        $this->assertSame($listing, $this->getRepository()->qualifyMainTableOrderKeys($listing));
    }

    /**
     * SystemSettingsProvider::getSettings() throws while the configured error document is gone
     * (see SystemSettingsProviderTest), which made every consumer unbuildable
     * (pimcore/platform-version#864).
     *
     * @throws Exception
     */
    public function testRepositoryIsBuiltWhileTheSystemSettingsCannotBeResolved(): void
    {
        $settingsProvider = $this->makeEmpty(SettingsProviderInterface::class, [
            'getSettings' => static function (): array {
                throw new NotFoundException('document', '/en/missing-error-page', 'path');
            },
        ]);

        $this->assertInstanceOf(TranslationRepository::class, $this->getRepository($settingsProvider));
    }

    /**
     * @throws Exception
     */
    public function testValidLanguagesAreResolvedOnceOnFirstUse(): void
    {
        $settingsProvider = $this->createMock(SettingsProviderInterface::class);
        $settingsProvider->expects($this->once())
            ->method('getSettings')
            ->willReturn(['validLanguages' => ['en', 'de']]);

        $repository = $this->getRepository($settingsProvider);
        $resolve = new ReflectionMethod($repository, 'getValidLanguages');

        $this->assertSame(['en', 'de'], $resolve->invoke($repository));
        $this->assertSame(['en', 'de'], $resolve->invoke($repository));
    }

    /**
     * The studio domain is open to every user while auto_create_missing_keys is on, the translations
     * permission opens every domain, and nothing else passes.
     *
     * @dataProvider createPermissionProvider
     *
     * @throws Exception
     */
    public function testCreatePermissions(
        bool $autoCreate,
        bool $hasPermission,
        string $domain,
        bool $allowed
    ): void {
        $repository = $this->getRepository(
            user: $this->makeEmpty(UserInterface::class, ['isAllowed' => $hasPermission]),
            autoCreateMissingKeys: $autoCreate
        );
        $check = new ReflectionMethod($repository, 'assertCreatePermissions');
        $data = [new CreateTranslationData('pme_key', 'simple', $domain)];

        if (!$allowed) {
            $this->expectException(ForbiddenException::class);
        }

        $check->invoke($repository, $data);
        $this->assertTrue($allowed);
    }

    public static function createPermissionProvider(): array
    {
        return [
            'flag on, no permission, studio' => [true, false, 'studio', true],
            'flag on, no permission, messages' => [true, false, 'messages', false],
            'flag on, no permission, admin' => [true, false, 'admin', false],
            'flag off, no permission, studio' => [false, false, 'studio', false],
            'flag off, permission, studio' => [false, true, 'studio', true],
            'flag off, permission, messages' => [false, true, 'messages', true],
            'flag on, permission, messages' => [true, true, 'messages', true],
        ];
    }

    /**
     * A refused entry later in the payload must stop the whole request before any row is written
     *
     * @throws Exception
     */
    public function testCreateRefusesTheWholePayloadBeforeWritingAnything(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method($this->anything());
        $repository = $this->getRepository(
            user: $this->makeEmpty(UserInterface::class, ['isAllowed' => false]),
            connection: $connection
        );

        $this->expectException(ForbiddenException::class);
        $repository->createTranslations(false, [
            new CreateTranslationData('pme_key', 'simple', 'studio'),
            new CreateTranslationData('pme_key_2', 'simple', 'messages'),
        ]);
    }

    /**
     * @throws Exception
     */
    private function getRepository(
        ?SettingsProviderInterface $settingsProvider = null,
        ?UserInterface $user = null,
        bool $autoCreateMissingKeys = true,
        ?Connection $connection = null,
    ): TranslationRepository {
        return new TranslationRepository(
            $settingsProvider ?? $this->makeEmpty(SettingsProviderInterface::class, ['getSettings' => []]),
            $connection ?? $this->makeEmpty(Connection::class),
            $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $user ?? $this->makeEmpty(UserInterface::class),
            ]),
            new Config(),
            $autoCreateMissingKeys,
        );
    }
}
