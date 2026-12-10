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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyRepository;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel\OptionLabelPruner;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel\OptionLabelPrunerInterface;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use function dirname;

/**
 * The prune runs on the key write or it runs nowhere: a definition update is the only moment an
 * option value changes, so a pruner that is declared and never taken leaves exactly the rows it
 * exists to remove. The write it has to be taken by is the repository's, which is the one boundary
 * the endpoint and an artifact apply both pass.
 */
final class OptionLabelPrunerWiringTest extends Unit
{
    public function testThePrunerIsRegisteredAsItsInterface(): void
    {
        $container = $this->loadContainer();

        $this->assertTrue($container->hasDefinition(OptionLabelPrunerInterface::class));
        $this->assertSame(
            OptionLabelPruner::class,
            $container->getDefinition(OptionLabelPrunerInterface::class)->getClass()
        );
    }

    public function testTheKeyWriteTakesThePruner(): void
    {
        $types = [];

        foreach ((new ReflectionClass(KeyRepository::class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $types[] = $type instanceof ReflectionNamedType ? $type->getName() : '';
        }

        $this->assertContains(OptionLabelPrunerInterface::class, $types);
    }

    private function loadContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(dirname(__DIR__, 3) . '/config'));
        $loader->load('classification_store.yaml');

        return $container;
    }
}
