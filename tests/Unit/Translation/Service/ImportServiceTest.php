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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Translation\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Hydrator\DeltaItemHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\MappedParameter\CsvSettingsParameter;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\ImportService;
use Pimcore\Config;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * @internal
 */
final class ImportServiceTest extends Unit
{
    protected function _after(): void
    {
        Config::setSystemConfiguration(null);
    }

    /**
     * @dataProvider invalidDomains
     */
    public function testUnregisteredDomainIsRejected(string $domain): void
    {
        Config::setSystemConfiguration(['translations' => ['domains' => ['messages', 'admin']]]);
        $languageService = $this->createMock(LanguageServiceInterface::class);
        $languageService->expects($this->never())->method('validateAdminPermission');

        $this->expectException(NotFoundException::class);
        $this->createService($languageService)->import($this->file(), $domain, $this->parameter());
    }

    public static function invalidDomains(): array
    {
        return [
            'injection' => ['messages AS t WHERE 1=0 UNION SELECT * FROM users'],
            'unknown' => ['unknown_domain'],
            'case' => ['Messages'],
        ];
    }

    public function testMissingDomainConfigFailsClosed(): void
    {
        Config::setSystemConfiguration(['translations' => []]);
        $languageService = $this->createMock(LanguageServiceInterface::class);
        $languageService->expects($this->never())->method('validateAdminPermission');

        $this->expectException(NotFoundException::class);
        $this->createService($languageService)->import($this->file(), 'messages', $this->parameter());
    }

    public function testRegisteredDomainPassesCheck(): void
    {
        Config::setSystemConfiguration(['translations' => ['domains' => ['messages', 'admin']]]);
        $languageService = $this->createMock(LanguageServiceInterface::class);
        $languageService->expects($this->once())
            ->method('validateAdminPermission')
            ->with($this->anything(), 'messages')
            ->willThrowException(new ForbiddenException('stop'));

        $this->expectException(ForbiddenException::class);
        $this->createService($languageService)->import($this->file(), 'messages', $this->parameter());
    }

    private function createService(LanguageServiceInterface $languageService): ImportService
    {
        $securityService = $this->createMock(SecurityServiceInterface::class);

        return new ImportService(
            $this->createMock(DeltaItemHydratorInterface::class),
            $languageService,
            $securityService,
            new Config()
        );
    }

    private function file(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($path, "key,en\nfoo,bar\n");

        return new UploadedFile($path, 'import.csv', null, null, true);
    }

    private function parameter(): CsvSettingsParameter
    {
        return new CsvSettingsParameter(',', '"', '\\', '');
    }
}
