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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Contract;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use ReflectionClass;
use Symfony\Component\Yaml\Yaml;
use function dirname;

/**
 * @internal
 */
final class SupportedDataServicesTest extends Unit
{
    private const string DOC = 'doc/03_Extending/06_Data_Objects/03_Using_Data_Services_in_Bundles.md';

    /**
     * @return array<string, array{class-string, class-string, string}>
     */
    public static function supportedServices(): array
    {
        return [
            'data service' => [DataServiceInterface::class, DataService::class, 'config/data_objects.yaml'],
            'inheritance service' => [
                InheritanceServiceInterface::class,
                InheritanceService::class,
                'config/data_objects.yaml',
            ],
            'element save service' => [
                ElementSaveServiceInterface::class,
                ElementSaveService::class,
                'config/elements.yaml',
            ],
        ];
    }

    /**
     * @dataProvider supportedServices
     */
    public function testAC1TheInterfaceIsAnAutowirableNonInternalService(
        string $interface,
        string $implementation,
        string $config
    ): void {
        $docComment = (string) (new ReflectionClass($interface))->getDocComment();
        $this->assertStringNotContainsString('@internal', $docComment);

        $services = Yaml::parseFile($this->path($config))['services'];
        $this->assertArrayHasKey($interface, $services);
        $this->assertSame($implementation, $services[$interface]['class']);
        $this->assertContains($interface, class_implements($implementation));
    }

    /**
     * @dataProvider supportedServices
     */
    public function testAC1TheInterfaceIsDocumented(string $interface): void
    {
        $this->assertFileExists($this->path(self::DOC));
        $this->assertStringContainsString($interface, (string) file_get_contents($this->path(self::DOC)));
    }

    public function testAC1TheContextDataOfTheSignaturesIsNotInternal(): void
    {
        $docComment = (string) (new ReflectionClass(FieldContextData::class))->getDocComment();
        $this->assertStringNotContainsString('@internal', $docComment);
    }

    private function path(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }
}
