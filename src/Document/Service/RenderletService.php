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

namespace Pimcore\Bundle\StudioBackendBundle\Document\Service;

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Document\MappedParameter\RenderletParameter;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ReflectionException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Controller\Config\ControllerDataProvider;
use Pimcore\Document\Editable\EditableHandler;
use Pimcore\Event\DocumentEvents;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Templating\Renderer\ActionRenderer;
use Symfony\Cmf\Bundle\RoutingBundle\Routing\DynamicRouter;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\HttpFoundation\Response;
use function array_key_exists;
use function in_array;
use function ltrim;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function trim;

/**
 * @internal
 */
final readonly class RenderletService implements RenderletServiceInterface
{
    use DatabaseErrorTrait;

    /**
     * Request parameters which are not passed to the renderlet controller as attributes.
     * The attributes are also used as fragment rendering options, so the options of the inline renderer are excluded.
     * "pimcore_request_source" is not set in edit mode: core would then mark every query parameter as deprecated
     * when it is read from the attributes, also the "template" which core reads itself.
     */
    private const array IGNORED_ATTRIBUTE_KEYS = [
        'controller' => true,
        'action' => true,
        'module' => true,
        'bundle' => true,
        'parentDocumentId' => true,
        'strategy' => true,
        'alt' => true,
        'ignore_errors' => true,
        'pimcore_request_source' => true,
    ];

    private const string STUDIO_NAMESPACE = 'Pimcore\\Bundle\\StudioBackendBundle\\';

    private const string CONTROLLER_NOT_ALLOWED = 'Renderlet controller is not allowed.';

    public function __construct(
        private ActionRenderer $actionRenderer,
        private EditableHandler $editableHandler,
        private ElementServiceInterface $elementService,
        private EventDispatcherInterface $eventDispatcher,
        private LocaleServiceInterface $localeService,
        private SecurityServiceInterface $securityService,
        private ControllerDataProvider $controllerDataProvider,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function render(RenderletParameter $parameter, array $requestParameters): string
    {
        $user = $this->securityService->getCurrentUser();
        $element = $this->elementService->getAllowedElementById(
            $parameter->getElementType(),
            $parameter->getElementId(),
            $user
        );

        $controller = $this->getAllowedController($parameter->getController());

        $this->dispatchEvent($requestParameters, $element);

        $attributes = $this->getAttributes($parameter, $requestParameters, $user);
        if (isset($attributes['_locale'])) {
            $this->localeService->setLocale($attributes['_locale']);
        }
        unset($requestParameters['controller']);

        try {
            $result = $this->editableHandler->renderAction(
                $controller,
                $attributes,
                $this->cleanupRequestParameters($requestParameters)
            );
        } catch (Exception $e) {
            throw new EnvironmentException(
                sprintf(
                    'An error occurred while rendering the renderlet: %s',
                    $e->getMessage()
                ),
                previous: $this->databaseCause($e)
            );
        }

        if ($result instanceof Response) {
            throw new EnvironmentException(
                'Render action returned a Response object instead of a string.' .
                'This is not allowed in the Studio Backend via Request.'
            );
        }

        return $result;
    }

    /**
     * Only controllers that can be selected for documents (app/bundle controllers with *Action methods)
     * may be rendered as renderlet. Studio API controllers are never allowed.
     *
     * @throws ForbiddenException
     * @throws ReflectionException
     */
    private function getAllowedController(string $controller): string
    {
        $controller = ltrim(trim($controller), '\\');

        if (preg_match('/^[^:\s]+::[A-Za-z_]\w*$/', $controller) !== 1) {
            throw new ForbiddenException(self::CONTROLLER_NOT_ALLOWED);
        }

        if (str_starts_with($controller, self::STUDIO_NAMESPACE)) {
            throw new ForbiddenException(self::CONTROLLER_NOT_ALLOWED);
        }

        try {
            $allowedControllers = $this->controllerDataProvider->getControllerReferences();
        } catch (Exception $exception) {
            throw new ReflectionException($exception->getMessage(), $exception);
        }

        if (!in_array($controller, $allowedControllers, true)) {
            throw new ForbiddenException(self::CONTROLLER_NOT_ALLOWED);
        }

        return $controller;
    }

    private function dispatchEvent(array $requestParameters, ElementInterface $element): void
    {
        $event = new GenericEvent($this, ['requestParams' => $requestParameters, 'element' => $element]);

        $this->eventDispatcher->dispatch($event, DocumentEvents::EDITABLE_RENDERLET_PRE_RENDER);
    }

    /**
     * Passes the renderlet parameters as attributes, the same way as the renderlet editable does on the frontend
     */
    private function getAttributes(
        RenderletParameter $parameter,
        array $requestParameters,
        UserInterface $user
    ): array {
        $attributes = [];

        if ($parameter->getParentDocumentId() !== null) {
            $attributes = $this->getAttributesFromDocument($parameter->getParentDocumentId(), $user);
        }

        if ($parameter->getTemplate()) {
            $attributes[DynamicRouter::CONTENT_TEMPLATE] = $parameter->getTemplate();
        }

        $attributes['template'] = $parameter->getTemplate();
        $attributes['id'] = $parameter->getElementId();
        $attributes['type'] = $parameter->getElementType();
        $attributes['subtype'] = $requestParameters['subtype'] ?? null;

        foreach ($requestParameters as $key => $value) {
            if (
                isset(self::IGNORED_ATTRIBUTE_KEYS[$key]) ||
                str_starts_with((string)$key, '_') ||
                array_key_exists($key, $attributes)
            ) {
                continue;
            }

            $attributes[$key] = $value;
        }

        return $attributes;
    }

    private function getAttributesFromDocument(int $documentId, UserInterface $user): array
    {
        $attributes = [];
        $document = $this->elementService->getAllowedElementById(
            ElementTypes::TYPE_DOCUMENT,
            $documentId,
            $user
        );

        if ($document instanceof PageSnippet) {
            $attributes = $this->actionRenderer->addDocumentAttributes($document);
            unset($attributes[DynamicRouter::CONTENT_TEMPLATE]);
        }

        return $attributes;
    }

    private function cleanupRequestParameters(array $requestParameters): array
    {
        foreach (['controller', 'action', 'module', 'bundle'] as $key) {
            if (isset($requestParameters[$key])) {
                unset($requestParameters[$key]);
            }
        }

        return $requestParameters;
    }
}
