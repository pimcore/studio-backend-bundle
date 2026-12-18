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
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Document\Editable\EditableHandler;
use Pimcore\Event\DocumentEvents;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\Document\Editable\Renderlet;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Templating\Renderer\ActionRenderer;
use Symfony\Cmf\Bundle\RoutingBundle\Routing\DynamicRouter;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\HttpFoundation\Response;
use function array_key_exists;
use function array_keys;
use function constant;
use function defined;
use function is_array;
use function sprintf;
use function str_starts_with;

/**
 * @internal
 */
final readonly class RenderletService implements RenderletServiceInterface
{
    use DatabaseErrorTrait;

    /**
     * Request parameters which are not passed to the renderlet controller as attributes.
     * The attributes are also used as fragment rendering options, so the options of the inline renderer are excluded.
     * "pimcore_request_source" is set by the service, a request must not be able to choose it.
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

    /**
     * The config keys of the renderlet editable, as in the public Renderlet::CONFIG_KEYS of core. Used for the
     * versions of core where the constant is not public yet.
     */
    private const array FALLBACK_EDITABLE_CONFIG_KEYS = [
        'controller', 'template', 'className', 'height', 'width', 'reload', 'title', 'type', 'class',
    ];

    public function __construct(
        private ActionRenderer $actionRenderer,
        private EditableHandler $editableHandler,
        private ElementServiceInterface $elementService,
        private EventDispatcherInterface $eventDispatcher,
        private LocaleServiceInterface $localeService,
        private SecurityServiceInterface $securityService,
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

        $this->dispatchEvent($requestParameters, $element);

        $attributes = $this->getAttributes($parameter, $requestParameters, $user);
        if (isset($attributes['_locale'])) {
            $this->localeService->setLocale($attributes['_locale']);
        }
        unset($requestParameters['controller']);

        try {
            $result = $this->editableHandler->renderAction(
                $parameter->getController(),
                $attributes,
                $this->getQuery($parameter, $requestParameters)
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

    private function dispatchEvent(array $requestParameters, ElementInterface $element): void
    {
        $event = new GenericEvent($this, ['requestParams' => $requestParameters, 'element' => $element]);

        $this->eventDispatcher->dispatch($event, DocumentEvents::EDITABLE_RENDERLET_PRE_RENDER);
    }

    /**
     * Passes the renderlet parameters the same way as the renderlet editable does on the frontend:
     * everything Pimcore provides (the element, the document, the editable config) is passed as attributes,
     * everything that is configured on the renderlet itself (custom keys) is passed as query parameters.
     *
     * The custom keys are still passed as attributes as well, reading them from there is deprecated
     * and removed in Pimcore 2027.1.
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
        // makes core warn about custom keys which are read from the attributes
        $attributes['pimcore_request_source'] = 'renderlet';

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

    /**
     * @return string[]
     */
    private function getEditableConfigKeys(): array
    {
        $constant = Renderlet::class . '::CONFIG_KEYS';
        $configKeys = defined($constant) ? constant($constant) : null;

        return is_array($configKeys) ? array_keys($configKeys) : self::FALLBACK_EDITABLE_CONFIG_KEYS;
    }

    /**
     * The query contains the custom keys. "id", "type" and "subtype" are only kept in it for backward compatibility
     * (deprecated, removed in Pimcore 2027.1), the other parameters Pimcore provides are attributes only.
     */
    private function getQuery(RenderletParameter $parameter, array $requestParameters): array
    {
        foreach (['controller', 'action', 'module', 'bundle', 'pimcore_request_source'] as $key) {
            unset($requestParameters[$key]);
        }

        // the editable config, "type" is the one of the element and "template" is passed by the parameter
        foreach ($this->getEditableConfigKeys() as $key) {
            unset($requestParameters[$key]);
        }

        $query = [
            'id' => (string)$parameter->getElementId(),
            'type' => $parameter->getElementType(),
        ];

        return $query + $requestParameters;
    }
}
