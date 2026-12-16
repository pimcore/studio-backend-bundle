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
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Document\Editable\EditableHandler;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\User;
use Pimcore\Templating\Renderer\ActionRenderer;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final class RenderletServiceTest extends Unit
{
    private array $renderedAttributes = [];

    private array $renderedQuery = [];

    /**
     * The renderlet controller must receive its parameters like on the frontend, see Renderlet::frontend():
     * everything Pimcore provides is passed as request attribute, everything that is configured
     * on the renderlet itself is passed as query parameter (pimcore/studio-ui-bundle#3460, pimcore/pimcore#19213).
     *
     * @throws Exception
     */
    public function testRenderPassesRenderletParametersAsAttributes(): void
    {
        $requestParameters = [
            'id' => '42',
            'type' => 'object',
            'subtype' => 'News',
            'controller' => 'App\Controller\NewsController::newsTeaserAction',
            'template' => 'news/teaser.html.twig',
            'height' => '200',
            'width' => '300',
            'title' => 'Teaser',
            'reload' => 'true',
            'className' => 'News',
            'class' => 'my-css-class',
            'teaserType' => 'small',
            '_controller' => 'App\Controller\OtherController::otherAction',
            'pimcore_request_source' => 'something-else',
        ];

        $this->getRenderletService()->render(
            new RenderletParameter(
                42,
                'object',
                'App\Controller\NewsController::newsTeaserAction',
                null,
                'news/teaser.html.twig'
            ),
            $requestParameters
        );

        // what Pimcore provides
        $this->assertSame(42, $this->renderedAttributes['id']);
        $this->assertSame('object', $this->renderedAttributes['type']);
        $this->assertSame('News', $this->renderedAttributes['subtype']);
        $this->assertSame('news/teaser.html.twig', $this->renderedAttributes['template']);
        $this->assertSame('renderlet', $this->renderedAttributes['pimcore_request_source']);
        $this->assertArrayNotHasKey('controller', $this->renderedAttributes);
        $this->assertArrayNotHasKey('_controller', $this->renderedAttributes);

        // the editable config, in the same attributes as on the frontend
        $this->assertSame('200', $this->renderedAttributes['height']);
        $this->assertSame('300', $this->renderedAttributes['width']);
        $this->assertSame('Teaser', $this->renderedAttributes['title']);
        $this->assertSame('true', $this->renderedAttributes['reload']);
        $this->assertSame('News', $this->renderedAttributes['className']);
        $this->assertSame('my-css-class', $this->renderedAttributes['class']);

        // custom keys: attributes only for backward compatibility
        $this->assertSame('small', $this->renderedAttributes['teaserType']);

        // the query: custom keys, "id", "type" and "subtype" for backward compatibility
        $this->assertSame('small', $this->renderedQuery['teaserType']);
        $this->assertSame('42', $this->renderedQuery['id']);
        $this->assertSame('object', $this->renderedQuery['type']);
        $this->assertSame('News', $this->renderedQuery['subtype']);
        foreach (['controller', 'template', 'height', 'width', 'title', 'reload', 'className', 'class', 'pimcore_request_source'] as $key) {
            $this->assertArrayNotHasKey($key, $this->renderedQuery, $key . ' must not be passed as query');
        }
    }

    /**
     * Same as on the frontend: the "type" in the request is the type of the element, whatever the config says.
     *
     * @throws Exception
     */
    public function testRenderUsesTheTypeOfTheElement(): void
    {
        $this->getRenderletService()->render(
            new RenderletParameter(42, 'asset', 'App\Controller\NewsController::newsTeaserAction'),
            ['id' => '42', 'type' => 'object']
        );

        $this->assertSame('asset', $this->renderedAttributes['type']);
        $this->assertSame('asset', $this->renderedQuery['type']);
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
            'controller' => 'App\Controller\NewsController::newsTeaserAction',
            'strategy' => 'compact',
            'alt' => 'App\Controller\OtherController::otherAction',
            'ignore_errors' => '1',
        ];

        $this->getRenderletService()->render(
            new RenderletParameter(42, 'object', 'App\Controller\NewsController::newsTeaserAction'),
            $requestParameters
        );

        $this->assertArrayNotHasKey('strategy', $this->renderedAttributes);
        $this->assertArrayNotHasKey('alt', $this->renderedAttributes);
        $this->assertArrayNotHasKey('ignore_errors', $this->renderedAttributes);

        $this->assertSame('compact', $this->renderedQuery['strategy']);
        $this->assertSame('App\Controller\OtherController::otherAction', $this->renderedQuery['alt']);
        $this->assertSame('1', $this->renderedQuery['ignore_errors']);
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
        );
    }
}
