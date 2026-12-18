<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Service;

use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Bundle\StudioBackendBundle\Controller\AbstractApiController;
use Pimcore\Bundle\StudioBackendBundle\Document\MappedParameter\RenderletParameter;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\RenderletService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Document\Editable\EditableHandler;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Templating\Renderer\ActionRenderer;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
final class RenderletServiceTest extends Unit
{
    private const STUDIO_FLUSH =
        'Pimcore\\Bundle\\StudioBackendBundle\\RecycleBin\\Controller\\FlushController::flushRecycleBin';

    private MockObject&EditableHandler $handler;

    private RenderletService $service;

    protected function setUp(): void
    {
        $element = $this->createMock(ElementInterface::class);
        $elementService = $this->createMock(ElementServiceInterface::class);
        $elementService->method('getAllowedElementById')->willReturn($element);
        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));

        $this->handler = $this->createMock(EditableHandler::class);
        $this->service = new RenderletService(
            $this->createMock(ActionRenderer::class),
            $this->handler,
            $elementService,
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(LocaleServiceInterface::class),
            $security
        );
    }

    /**
     * @dataProvider refusedProvider
     */
    public function testControllerIsRefused(string $controller): void
    {
        $this->handler->expects($this->never())->method('renderAction');

        $this->expectException(ForbiddenException::class);

        $this->service->render(new RenderletParameter(1, 'document', $controller), []);
    }

    public static function refusedProvider(): array
    {
        return [
            'studio controller' => [self::STUDIO_FLUSH],
            'api controller subclass outside studio namespace' => [ApiFixtureController::class . '::someAction'],
            'delete only route' => [DeleteRouteFixtureController::class . '::deleteAction'],
            'only unsafe repeated routes' => [MultiRouteFixtureController::class . '::unsafeAction'],
            'only first class route counts' => [FirstClassRouteFixtureController::class . '::someAction'],
            'bare function' => ['phpinfo'],
            'missing class' => ['NonExisting\\Class::action'],
            'missing method' => [LegitFixtureController::class . '::missingAction'],
            'internal class without source file' => ['finfo::file'],
            'private method' => [LegitFixtureController::class . '::hiddenAction'],
        ];
    }

    /**
     * @dataProvider allowedProvider
     */
    public function testLegitimateControllerIsRendered(string $controller): void
    {
        $this->handler->expects($this->once())
            ->method('renderAction')
            ->with(
                $this->callback(
                    static fn (string $c): bool => ltrim($c, '\\') === LegitFixtureController::class . '::galleryAction'
                    || ltrim($c, '\\') === GetRouteFixtureController::class . '::getAction'
                    || ltrim($c, '\\') === MultiRouteFixtureController::class . '::mixedAction'
                ),
                $this->anything(),
                $this->equalTo(['foo' => 'bar'])
            )
            ->willReturn('<div></div>');

        $result = $this->service->render(
            new RenderletParameter(1, 'document', $controller),
            ['controller' => $controller, 'foo' => 'bar']
        );

        $this->assertSame('<div></div>', $result);
    }

    public static function allowedProvider(): array
    {
        return [
            'plain' => [LegitFixtureController::class . '::galleryAction'],
            'leading backslash' => ['\\' . LegitFixtureController::class . '::galleryAction'],
            'get route' => [GetRouteFixtureController::class . '::getAction'],
            'separate get and post routes' => [MultiRouteFixtureController::class . '::mixedAction'],
        ];
    }
}

class LegitFixtureController
{
    public function galleryAction(): string
    {
        return '';
    }

    private function hiddenAction(): string
    {
        return '';
    }
}

class GetRouteFixtureController
{
    #[Route('/x', methods: ['GET'])]
    public function getAction(): string
    {
        return '';
    }
}

class DeleteRouteFixtureController
{
    #[Route('/x', methods: ['DELETE'])]
    public function deleteAction(): string
    {
        return '';
    }
}

class MultiRouteFixtureController
{
    #[Route('/a', methods: ['POST'])]
    #[Route('/b', methods: ['GET'])]
    public function mixedAction(): string
    {
        return '';
    }

    #[Route('/a', methods: ['POST'])]
    #[Route('/b', methods: ['DELETE'])]
    public function unsafeAction(): string
    {
        return '';
    }
}

class ApiFixtureController extends AbstractApiController
{
    public function someAction(): string
    {
        return '';
    }
}

#[Route(methods: ['POST'])]
#[Route(methods: ['GET'])]
class FirstClassRouteFixtureController
{
    #[Route('/x')]
    public function someAction(): string
    {
        return '';
    }
}
