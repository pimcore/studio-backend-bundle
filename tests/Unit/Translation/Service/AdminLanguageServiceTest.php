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
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\AdminLanguageService;
use Pimcore\Localization\LocaleServiceInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
final class AdminLanguageServiceTest extends Unit
{
    private string $bundleDirectory;

    private string $projectDirectory;

    public function _before(): void
    {
        $this->bundleDirectory = $this->createDirectory(['studio.de.yaml', 'studio.en.yaml']);
        $this->projectDirectory = $this->createDirectory(['studio.en.yaml', 'studio.ru.yaml']);
    }

    public function _after(): void
    {
        (new Filesystem())->remove([$this->bundleDirectory, $this->projectDirectory]);
    }

    public function testLanguagesFoundInSeveralDirectoriesAreReturnedAsAList(): void
    {
        $service = new AdminLanguageService(
            '@PimcoreStudioBackendBundle/translations',
            $this->projectDirectory,
            $this->makeEmpty(KernelInterface::class, ['locateResource' => $this->bundleDirectory]),
            $this->makeEmpty(LocaleServiceInterface::class, ['isLocale' => true]),
        );

        $this->assertSame(['de', 'en', 'ru'], $service->getAvailableAdminLanguages());
    }

    /**
     * @param string[] $files
     */
    private function createDirectory(array $files): string
    {
        $directory = sys_get_temp_dir() . '/' . uniqid('studio_translations_', true);
        $filesystem = new Filesystem();
        foreach ($files as $file) {
            $filesystem->dumpFile($directory . '/' . $file, '');
        }

        return $directory;
    }
}
