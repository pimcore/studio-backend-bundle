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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Controller\Label\StoreEntityCollectionController;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\EntityLabelReader;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\EntityLabelReaderInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreEntityLabelService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreEntityLabelServiceInterface;
use ReflectionClass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Yaml\Yaml;
use function array_key_exists;
use function dirname;
use function sprintf;
use function trim;

/**
 * The grid's batch read is only reachable if its services are registered as their interfaces and
 * its controller carries its route, and only documented if the operation has its three translation
 * keys. None of that fails in a way the service tests would notice.
 *
 * @internal
 */
final class LabelGridWiringTest extends Unit
{
    private const string OPERATION = 'classification_store_label_store_entities';

    private const string ROUTE = '/classification-store/labels/stores/{storeId}/entities/{entityType}';

    public function testTheBatchReadInterfacesAreRegistered(): void
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(dirname(__DIR__, 3) . '/config'));
        $loader->load('classification_store.yaml');

        $bindings = [
            EntityLabelReaderInterface::class => EntityLabelReader::class,
            StoreEntityLabelServiceInterface::class => StoreEntityLabelService::class,
        ];

        foreach ($bindings as $interface => $implementation) {
            $this->assertTrue(
                $container->hasDefinition($interface),
                sprintf('%s is not registered', $interface)
            );
            $this->assertSame($implementation, $container->getDefinition($interface)->getClass());
        }
    }

    /**
     * The path is four segments deep under `labels`, so it cannot be swallowed by the two-segment
     * entity route; the priority says so rather than leaving it to the order of discovery.
     */
    public function testTheBatchReadRouteIsDeclared(): void
    {
        $arguments = $this->getRouteArguments(StoreEntityCollectionController::class);

        $this->assertSame('pimcore_studio_api_cs_label_store_entities', $arguments['name']);
        $this->assertSame(self::ROUTE, $arguments[0]);
        $this->assertSame(['GET'], $arguments['methods']);
        $this->assertSame(10, $arguments['priority']);
    }

    public function testTheOperationHasItsApiDocTranslations(): void
    {
        $catalogue = Yaml::parseFile(dirname(__DIR__, 3) . '/translations/studio_api_docs.en.yaml');

        foreach (['_description', '_summary', '_success_response'] as $suffix) {
            $key = self::OPERATION . $suffix;

            $this->assertTrue(
                array_key_exists($key, $catalogue),
                sprintf('%s is missing from the studio_api_docs catalogue', $key)
            );
            $this->assertNotSame('', trim((string) $catalogue[$key]));
        }
    }

    /**
     * @param class-string $controller
     *
     * @return array<array-key, mixed>
     */
    private function getRouteArguments(string $controller): array
    {
        foreach ((new ReflectionClass($controller))->getMethods() as $method) {
            $attributes = $method->getAttributes(Route::class);

            if ($attributes !== []) {
                return $attributes[0]->getArguments();
            }
        }

        $this->fail(sprintf('%s declares no route', $controller));
    }
}
