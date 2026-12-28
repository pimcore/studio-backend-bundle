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
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Document\MappedParameter\RenderletParameter;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\RenderletService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Controller\Config\ControllerDataProvider;
use Pimcore\Document\Editable\EditableHandler;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Pimcore\Templating\Renderer\ActionRenderer;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class RenderletServiceTest extends Unit
{
    private const string ALLOWED = 'App\Controller\RenderletController::galleryAction';

    private const string NEWS_TEASER = 'App\Controller\NewsController::newsTeaserAction';

    private array $renderedAttributes = [];

    private array $renderedQuery = [];

    /**
     * Regression test: the renderlet controller must receive its parameters as request attributes in edit mode,
     * the same way as on the frontend (pimcore/studio-ui-bundle#3460).
     *
     * @throws Exception
     */
    public function testRenderPassesRenderletParametersAsAttributes(): void
    {
        $requestParameters = [
            'id' => '42',
            'type' => 'object',
            'subtype' => 'News',
            'controller' => self::NEWS_TEASER,
            'template' => 'news/teaser.html.twig',
            'height' => '200',
            'teaserType' => 'small',
            '_controller' => 'App\Controller\OtherController::otherAction',
            'pimcore_request_source' => 'renderlet',
        ];

        $this->getRenderletService()->render(
            new RenderletParameter(
                42,
                'object',
                self::NEWS_TEASER,
                null,
                'news/teaser.html.twig'
            ),
            $requestParameters
        );

        $this->assertSame(42, $this->renderedAttributes['id']);
        $this->assertSame('object', $this->renderedAttributes['type']);
        $this->assertSame('News', $this->renderedAttributes['subtype']);
        $this->assertSame('news/teaser.html.twig', $this->renderedAttributes['template']);
        $this->assertSame('200', $this->renderedAttributes['height']);
        $this->assertSame('small', $this->renderedAttributes['teaserType']);
        $this->assertArrayNotHasKey('controller', $this->renderedAttributes);
        $this->assertArrayNotHasKey('_controller', $this->renderedAttributes);
        // core would mark the query parameters as deprecated attributes, also the template which core reads itself
        $this->assertArrayNotHasKey('pimcore_request_source', $this->renderedAttributes);

        $this->assertSame('42', $this->renderedQuery['id']);
        $this->assertSame('small', $this->renderedQuery['teaserType']);
        $this->assertSame('news/teaser.html.twig', $this->renderedQuery['template']);
        $this->assertArrayNotHasKey('controller', $this->renderedQuery);
    }

    /**
     * The attributes are also used as fragment rendering options, so a custom parameter
     * like "strategy" must not select the fragment renderer.
     *
     * @throws Exception
     */
    public function testRenderDoesNotPassFragmentOptionsAsAttributes(): void
    {
        $requestParameters = [
            'id' => '42',
            'type' => 'object',
            'controller' => self::NEWS_TEASER,
            'strategy' => 'compact',
            'alt' => 'App\Controller\OtherController::otherAction',
            'ignore_errors' => '1',
        ];

        $this->getRenderletService()->render(
            new RenderletParameter(42, 'object', self::NEWS_TEASER),
            $requestParameters
        );

        $this->assertArrayNotHasKey('strategy', $this->renderedAttributes);
        $this->assertArrayNotHasKey('alt', $this->renderedAttributes);
        $this->assertArrayNotHasKey('ignore_errors', $this->renderedAttributes);

        $this->assertSame('compact', $this->renderedQuery['strategy']);
        $this->assertSame('App\Controller\OtherController::otherAction', $this->renderedQuery['alt']);
        $this->assertSame('1', $this->renderedQuery['ignore_errors']);
    }

    public function testStudioApiControllerIsRejected(): void
    {
        $handler = $this->createMock(EditableHandler::class);
        $handler->expects($this->never())->method('renderAction');

        $service = $this->buildService($handler, [self::ALLOWED]);

        $this->assertRejected(
            $service,
            'Pimcore\Bundle\StudioBackendBundle\RecycleBin\Controller\FlushController::flushRecycleBin'
        );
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
        $studio = 'Pimcore\Bundle\StudioBackendBundle\Notification\Controller\DeleteAllController::' .
            'deleteAllNotifications';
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
            ->with(
                self::ALLOWED,
                $this->callback(static fn (array $attributes): bool => $attributes['foo'] === 'bar'),
                ['foo' => 'bar']
            )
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
            ->with(self::ALLOWED, $this->anything(), [])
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
        } catch (ForbiddenException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Controller was not rejected: ' . $controller);
    }

    private function buildService(
        EditableHandler $handler,
        array $references,
        bool $denyView = false
    ): RenderletService {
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

        return new RenderletService(
            $this->createMock(ActionRenderer::class),
            $handler,
            $elementService,
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(LocaleServiceInterface::class),
            $securityService,
            $provider,
        );
    }

    /**
     * @throws Exception
     */
    private function getRenderletService(): RenderletService
    {
        $editableHandler = $this->makeEmpty(EditableHandler::class, [
            'renderAction' => function (string $controller, array $attributes, array $query): string {
                $this->renderedAttributes = $attributes;
                $this->renderedQuery = $query;

                return '';
            },
        ]);

        return new RenderletService(
            $this->makeEmpty(ActionRenderer::class),
            $editableHandler,
            $this->makeEmpty(ElementServiceInterface::class, [
                'getAllowedElementById' => $this->makeEmpty(Concrete::class),
            ]),
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(LocaleServiceInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => new User()]),
            $this->makeEmpty(ControllerDataProvider::class, [
                'getControllerReferences' => [self::NEWS_TEASER],
            ]),
        );
    }
}
