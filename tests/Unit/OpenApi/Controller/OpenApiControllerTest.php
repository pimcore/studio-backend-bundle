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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\OpenApi\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Controller\OpenApiController;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Service\OpenApiServiceInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

/**
 * @internal
 */
final class OpenApiControllerTest extends Unit
{
    public function testSwaggerUiIsNotFoundWithoutDebugMode(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->createController(false)->index();
    }

    public function testSwaggerUiIsRenderedInDebugMode(): void
    {
        $this->assertSame('swagger-ui', $this->createController(true)->index()->getContent());
    }

    private function createController(bool $debug): OpenApiController
    {
        $parameters = new Container();
        $parameters->setParameter('kernel.debug', $debug);

        $container = new Container();
        $container->set('parameter_bag', new ContainerBag($parameters));
        $container->set('twig', $this->makeEmpty(Environment::class, ['render' => 'swagger-ui']));

        $controller = new OpenApiController($this->makeEmpty(OpenApiServiceInterface::class));
        $controller->setContainer($container);

        return $controller;
    }
}
