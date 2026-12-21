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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Document\MappedParameter\RenderletParameter;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\RenderletService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Controller\Config\ControllerDataProvider;
use Pimcore\Document\Editable\EditableHandler;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Templating\Renderer\ActionRenderer;
use PHPUnit\Framework\ExpectationFailedException;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * @internal
 */
final class RenderletServiceTest extends Unit
{
    private const ALLOWED = 'App\Controller\RenderletController::galleryAction';

    public function testStudioApiControllerIsRejected(): void
    {
        $handler = $this->createMock(EditableHandler::class);
        $handler->expects($this->never())->method('renderAction');

        $service = $this->buildService($handler, [self::ALLOWED]);

        $this->assertRejected($service, 'Pimcore\Bundle\StudioBackendBundle\RecycleBin\Controller\FlushController::flushRecycleBin');
    }

    public function testControllersOutsideAllowlistAreRejected(): void
    {
        foreach ([
            'App\Controller\UnknownController::fooAction',
            'Symfony\Bundle\FrameworkBundle\Controller\RedirectController::redirectAction',
            'Pimcore\Bundle\CoreBundle\Controller\SomeController::barAction',
            'phpinfo',
        ] as $controller) {
            $handler = $this->createMock(EditableHandler::class);
            $handler->expects($this->never())->method('renderAction');
            $service = $this->buildService($handler, [self::ALLOWED]);

            $this->assertRejected($service, $controller);
        }
    }

    public function testStudioControllerRejectedEvenIfListedByProvider(): void
    {
        $studio = 'Pimcore\Bundle\StudioBackendBundle\Notification\Controller\DeleteAllController::deleteAllNotifications';
        $handler = $this->createMock(EditableHandler::class);
        $handler->expects($this->never())->method('renderAction');
        $service = $this->buildService($handler, [self::ALLOWED, $studio]);

        $this->assertRejected($service, $studio);
    }

    public function testAllowlistedControllerStillRenders(): void
    {
        $handler = $this->createMock(EditableHandler::class);
        $handler->expects($this->once())
            ->method('renderAction')
            ->with(self::ALLOWED, [], ['foo' => 'bar'])
            ->willReturn('<div>ok</div>');

        $service = $this->buildService($handler, [self::ALLOWED]);

        $result = $service->render(
            new RenderletParameter(1, 'document', self::ALLOWED),
            ['controller' => self::ALLOWED, 'foo' => 'bar']
        );
        $this->assertSame('<div>ok</div>', $result);
    }

    public function testLeadingBackslashIsNormalised(): void
    {
        $handler = $this->createMock(EditableHandler::class);
        $handler->expects($this->once())
            ->method('renderAction')
            ->with(self::ALLOWED, [], [])
            ->willReturn('<div>ok</div>');

        $service = $this->buildService($handler, [self::ALLOWED]);

        $result = $service->render(
            new RenderletParameter(1, 'document', '\\' . self::ALLOWED),
            []
        );
        $this->assertSame('<div>ok</div>', $result);
    }

    public function testNotViewableElementStillForbidden(): void
    {
        $handler = $this->createMock(EditableHandler::class);
        $handler->expects($this->never())->method('renderAction');
        $service = $this->buildService($handler, [self::ALLOWED], true);

        $this->expectException(ForbiddenException::class);
        $service->render(new RenderletParameter(1, 'document', self::ALLOWED), []);
    }

    private function assertRejected(RenderletService $service, string $controller): void
    {
        try {
            $service->render(
                new RenderletParameter(1, 'document', $controller),
                ['controller' => $controller]
            );
        } catch (Throwable $e) {
            $this->assertNotInstanceOf(EnvironmentException::class, $e);
            $this->assertNotInstanceOf(ExpectationFailedException::class, $e);

            return;
        }

        $this->fail('Controller was not rejected: ' . $controller);
    }

    private function buildService(EditableHandler $handler, array $references, bool $denyView = false): RenderletService
    {
        $provider = $this->createMock(ControllerDataProvider::class);
        $provider->method('getControllerReferences')->willReturn($references);

        $elementService = $this->createMock(ElementServiceInterface::class);
        if ($denyView) {
            $elementService->method('getAllowedElementById')
                ->willThrowException(new ForbiddenException('not viewable'));
        } else {
            $elementService->method('getAllowedElementById')
                ->willReturn($this->createMock(ElementInterface::class));
        }

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn(new User());

        $available = [
            ActionRenderer::class => $this->createMock(ActionRenderer::class),
            EditableHandler::class => $handler,
            ElementServiceInterface::class => $elementService,
            EventDispatcherInterface::class => $this->createMock(EventDispatcherInterface::class),
            LocaleServiceInterface::class => $this->createMock(LocaleServiceInterface::class),
            SecurityServiceInterface::class => $securityService,
            ControllerDataProvider::class => $provider,
        ];

        // resolve constructor arguments by type, independent of parameter order
        $args = [];
        $constructor = (new ReflectionClass(RenderletService::class))->getConstructor();
        foreach ($constructor->getParameters() as $param) {
            $type = $param->getType();
            $args[] = $type instanceof ReflectionNamedType ? ($available[$type->getName()] ?? null) : null;
        }

        return new RenderletService(...$args);
    }
}
