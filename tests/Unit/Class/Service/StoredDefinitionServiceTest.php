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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Class\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Lib\PimcoreResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\StoredDefinitionService;
use RuntimeException;

/**
 * @internal
 *
 * @see https://github.com/pimcore/platform-version/issues/903
 */
final class StoredDefinitionServiceTest extends Unit
{
    public function testLoadsWithoutAdminModeAndRestoresIt(): void
    {
        $resolver = new FakePimcoreResolver(adminMode: true);
        $service = new StoredDefinitionService($resolver);

        $adminModeInsideLoader = null;
        $result = $service->loadStored(function () use ($resolver, &$adminModeInsideLoader): string {
            $adminModeInsideLoader = $resolver->inAdmin();

            return 'definition';
        });

        $this->assertSame('definition', $result);
        $this->assertFalse($adminModeInsideLoader);
        $this->assertTrue($resolver->inAdmin());
    }

    public function testRestoresAdminModeWhenTheLoaderThrows(): void
    {
        $resolver = new FakePimcoreResolver(adminMode: true);
        $service = new StoredDefinitionService($resolver);

        try {
            $service->loadStored(static function (): void {
                throw new RuntimeException('loading failed');
            });
            $this->fail('expected the loader exception to bubble up');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertTrue($resolver->inAdmin());
    }

    public function testLoadsDirectlyOutsideAdminMode(): void
    {
        $resolver = new FakePimcoreResolver(adminMode: false);
        $service = new StoredDefinitionService($resolver);

        $result = $service->loadStored(static fn (): string => 'definition');

        $this->assertSame('definition', $result);
        $this->assertFalse($resolver->inAdmin());
    }
}

/**
 * @internal
 */
final class FakePimcoreResolver implements PimcoreResolverInterface
{
    public function __construct(private bool $adminMode)
    {
    }

    public function setAdminMode(): void
    {
        $this->adminMode = true;
    }

    public function unsetAdminMode(): void
    {
        $this->adminMode = false;
    }

    public function inAdmin(): bool
    {
        return $this->adminMode;
    }

    public function inDebugMode(): bool
    {
        return false;
    }

    public function inDevMode(): bool
    {
        return false;
    }

    public function isInstalled(): bool
    {
        return true;
    }

    public function collectGarbage(): void
    {
    }

    public function deleteTemporaryFiles(): void
    {
    }
}
