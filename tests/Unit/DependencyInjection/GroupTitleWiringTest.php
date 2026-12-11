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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\GroupService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyGroupLayoutService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\GroupTitleResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\GroupTitleResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\GridService;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\GridServiceInterface;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use function dirname;
use function sprintf;

/**
 * The group title resolver is autowired into the layout services and the grid service, so it is only
 * reachable if its interface is registered. An unregistered interface fails at container compile time,
 * far away from the export it silently leaves without a group.
 *
 * @internal
 */
final class GroupTitleWiringTest extends Unit
{
    public function testTheResolverIsRegisteredAsItsInterfaceAndTheGridServiceBesideIt(): void
    {
        $container = $this->loadContainer();

        $this->assertTrue($container->hasDefinition(GroupTitleResolverInterface::class));
        $this->assertSame(
            GroupTitleResolver::class,
            $container->getDefinition(GroupTitleResolverInterface::class)->getClass()
        );
        $this->assertTrue($container->hasDefinition(GridServiceInterface::class));
        $this->assertSame(GridService::class, $container->getDefinition(GridServiceInterface::class)->getClass());
    }

    /**
     * @dataProvider consumerProvider
     *
     * @param class-string $consumer
     */
    public function testEveryConsumerAsksForTheRegisteredInterface(string $consumer): void
    {
        $container = $this->loadContainer();
        $constructor = (new ReflectionClass($consumer))->getConstructor();
        $types = [];

        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType) {
                $types[] = $type->getName();
            }
        }

        $this->assertContains(GroupTitleResolverInterface::class, $types, sprintf('%s does not ask for it', $consumer));
        $this->assertTrue($container->hasDefinition(GroupTitleResolverInterface::class));
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function consumerProvider(): array
    {
        return [
            'the key layout service' => [KeyGroupLayoutService::class],
            'the group service' => [GroupService::class],
            'the grid service' => [GridService::class],
        ];
    }

    private function loadContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(dirname(__DIR__, 3) . '/config'));
        $loader->load('classification_store.yaml');
        $loader->load('grid.yaml');

        return $container;
    }
}
