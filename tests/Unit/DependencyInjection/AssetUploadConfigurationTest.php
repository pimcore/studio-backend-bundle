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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DependencyInjection;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\DependencyInjection\Configuration;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

/**
 * @internal
 */
final class AssetUploadConfigurationTest extends Unit
{
    public function testDefaults(): void
    {
        $settings = $this->process([]);

        $this->assertSame(10000, $settings['zip_entry_limit']);
        $this->assertSame(10 * 1024 * 1024 * 1024, $settings['zip_size_limit']);
        $this->assertSame(200, $settings['zip_ratio_limit']);
    }

    public function testAcceptsCustomLimits(): void
    {
        $settings = $this->process(['zip_entry_limit' => 5, 'zip_size_limit' => 1000, 'zip_ratio_limit' => 10]);

        $this->assertSame(['zip_entry_limit' => 5, 'zip_size_limit' => 1000, 'zip_ratio_limit' => 10], $settings);
    }

    public function testRejectsZero(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['zip_size_limit' => 0]);
    }

    private function process(array $settings): array
    {
        $config = [['asset_upload_settings' => $settings]];

        return (new Processor())->processConfiguration(new Configuration(), $config)['asset_upload_settings'];
    }
}
