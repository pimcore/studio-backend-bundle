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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Controller\Label\CollectionController;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Controller\Label\DeleteController;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Controller\Label\StoreLanguagesController;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Controller\Label\UpdateController;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\KeyTitleResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\KeyTitleResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelEntityResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelEntityResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelStorage;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelStorageInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreLanguageService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreLanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreLanguageStorage;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreLanguageStorageInterface;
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
 * The label endpoints are only reachable if the services behind them are registered as their
 * interfaces and the controllers carry their routes, and only documented if every operation has
 * its three translation keys. None of that fails in a way the service tests would notice.
 *
 * @internal
 */
final class LabelWiringTest extends Unit
{
    private const string OPERATION_PREFIX = 'classification_store_label_';

    private const string ENTITY_ROUTE = '/classification-store/labels/{entityType}/{entityId}';

    private const string STORE_LANGUAGES_ROUTE = '/classification-store/labels/stores/{storeId}/languages';

    public function testTheLabelInterfacesAreRegistered(): void
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(dirname(__DIR__, 3) . '/config'));
        $loader->load('classification_store.yaml');

        $bindings = [
            LabelServiceInterface::class => LabelService::class,
            LabelStorageInterface::class => LabelStorage::class,
            LabelEntityResolverInterface::class => LabelEntityResolver::class,
            KeyTitleResolverInterface::class => KeyTitleResolver::class,
            StoreLanguageServiceInterface::class => StoreLanguageService::class,
            StoreLanguageStorageInterface::class => StoreLanguageStorage::class,
        ];

        foreach ($bindings as $interface => $implementation) {
            $this->assertTrue(
                $container->hasDefinition($interface),
                sprintf('%s is not registered', $interface)
            );
            $this->assertSame($implementation, $container->getDefinition($interface)->getClass());
        }
    }

    public function testTheLabelRoutesAreDeclared(): void
    {
        $expected = [
            CollectionController::class => [
                'pimcore_studio_api_cs_label_collection',
                self::ENTITY_ROUTE,
                'GET',
            ],
            UpdateController::class => [
                'pimcore_studio_api_cs_label_update',
                self::ENTITY_ROUTE,
                'PUT',
            ],
            DeleteController::class => [
                'pimcore_studio_api_cs_label_delete',
                self::ENTITY_ROUTE . '/{language}',
                'DELETE',
            ],
            StoreLanguagesController::class => [
                'pimcore_studio_api_cs_label_store_languages',
                self::STORE_LANGUAGES_ROUTE,
                'GET',
            ],
        ];

        foreach ($expected as $controller => [$name, $path, $method]) {
            $arguments = $this->getRouteArguments($controller);

            $this->assertSame($name, $arguments['name']);
            $this->assertSame($path, $arguments[0]);
            $this->assertSame([$method], $arguments['methods']);
        }
    }

    public function testEveryOperationHasItsApiDocTranslations(): void
    {
        $catalogue = Yaml::parseFile(dirname(__DIR__, 3) . '/translations/studio_api_docs.en.yaml');

        foreach (['collection', 'update', 'delete', 'store_languages'] as $operation) {
            foreach (['_description', '_summary', '_success_response'] as $suffix) {
                $key = self::OPERATION_PREFIX . $operation . $suffix;

                $this->assertTrue(
                    array_key_exists($key, $catalogue),
                    sprintf('%s is missing from the studio_api_docs catalogue', $key)
                );
                $this->assertNotSame('', trim((string) $catalogue[$key]));
            }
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
