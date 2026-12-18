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
use Pimcore\Bundle\StudioBackendBundle\Controller\AbstractApiController;
use Pimcore\Bundle\StudioBackendBundle\Document\MappedParameter\RenderletParameter;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Document\Editable\EditableHandler;
use Pimcore\Event\DocumentEvents;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Templating\Renderer\ActionRenderer;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use Symfony\Cmf\Bundle\RoutingBundle\Routing\DynamicRouter;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use function array_merge;
use function class_exists;
use function count;
use function dirname;
use function explode;
use function in_array;
use function is_a;
use function ltrim;
use function preg_match;
use function realpath;
use function sprintf;
use function str_starts_with;
use function strtoupper;
use const DIRECTORY_SEPARATOR;

/**
 * @internal
 */
final readonly class RenderletService implements RenderletServiceInterface
{
    private const REFUSED_PARENT_CLASSES = [
        AbstractApiController::class,
        'Pimcore\Bundle\AdminBundle\Controller\AdminAbstractController',
    ];

    private const REMOVED_REQUEST_PARAMETERS = [
        'controller',
        'action',
        'module',
        'bundle',
        'id',
        'type',
        'parentDocumentId',
        'template',
    ];

    private const SAFE_HTTP_METHODS = ['GET', 'HEAD'];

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
        $this->assertAllowedController($parameter->getController());

        $user = $this->securityService->getCurrentUser();
        $element = $this->elementService->getAllowedElementById(
            $parameter->getElementType(),
            $parameter->getElementId(),
            $user
        );

        $this->dispatchEvent($requestParameters, $element);

        $attributes = $this->getAttributes($parameter, $user);
        if (isset($attributes['_locale'])) {
            $this->localeService->setLocale($attributes['_locale']);
        }
        unset($requestParameters['controller']);

        try {
            $result = $this->editableHandler->renderAction(
                $parameter->getController(),
                $attributes,
                $this->cleanupRequestParameters($requestParameters)
            );
        } catch (Exception $e) {
            throw new EnvironmentException(
                sprintf(
                    'An error occurred while rendering the renderlet: %s',
                    $e->getMessage()
                )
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

    private function getAttributes(RenderletParameter $parameter, UserInterface $user): array
    {
        $attributes = [];

        if ($parameter->getParentDocumentId() !== null) {
            $attributes = $this->getAttributesFromDocument($parameter->getParentDocumentId(), $user);
        }

        if ($parameter->getTemplate()) {
            $attributes[DynamicRouter::CONTENT_TEMPLATE] = $parameter->getTemplate();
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
        foreach (self::REMOVED_REQUEST_PARAMETERS as $key) {
            if (isset($requestParameters[$key])) {
                unset($requestParameters[$key]);
            }
        }

        return $requestParameters;
    }

    /**
     * @throws ForbiddenException
     */
    private function assertAllowedController(string $controller): void
    {
        $parts = explode('::', ltrim($controller, '\\'));
        if (count($parts) !== 2 ||
            preg_match('/^[a-zA-Z_]\w*(\\\\[a-zA-Z_]\w*)*$/', $parts[0]) !== 1 ||
            preg_match('/^[a-zA-Z_]\w*$/', $parts[1]) !== 1
        ) {
            throw new ForbiddenException('Invalid renderlet controller reference');
        }

        [$className, $methodName] = $parts;
        if (!class_exists($className)) {
            throw new ForbiddenException('Invalid renderlet controller reference');
        }

        try {
            $class = new ReflectionClass($className);
            $method = $class->getMethod($methodName);
        } catch (ReflectionException) {
            throw new ForbiddenException('Invalid renderlet controller reference');
        }

        if ($class->isAbstract() || !$method->isPublic() || $method->isStatic()) {
            throw new ForbiddenException('Invalid renderlet controller reference');
        }

        if ($this->isRefusedControllerClass($class) || $this->isRestrictedToUnsafeMethods($class, $method)) {
            throw new ForbiddenException('Controller is not allowed as renderlet controller');
        }
    }

    private function isRefusedControllerClass(ReflectionClass $class): bool
    {
        foreach (self::REFUSED_PARENT_CLASSES as $refusedParentClass) {
            if (is_a($class->getName(), $refusedParentClass, true)) {
                return true;
            }
        }

        $fileName = $class->getFileName();
        $bundleSourceDirectory = realpath(dirname(__DIR__, 2));
        if ($fileName === false || $bundleSourceDirectory === false) {
            return true;
        }

        $realFileName = realpath($fileName);

        return $realFileName !== false &&
            str_starts_with($realFileName, $bundleSourceDirectory . DIRECTORY_SEPARATOR);
    }

    private function isRestrictedToUnsafeMethods(ReflectionClass $class, ReflectionMethod $method): bool
    {
        // The router only uses the first class-level Route attribute as global route options
        // and merges its methods into every method-level route
        $classAttributes = $class->getAttributes(Route::class, ReflectionAttribute::IS_INSTANCEOF);
        $globalMethods = $classAttributes === [] ? [] : $classAttributes[0]->newInstance()->getMethods();

        $methodSets = [];
        foreach ($method->getAttributes(Route::class, ReflectionAttribute::IS_INSTANCEOF) as $routeAttribute) {
            $methodSets[] = array_merge($globalMethods, $routeAttribute->newInstance()->getMethods());
        }

        if ($methodSets === []) {
            if ($classAttributes === []) {
                return false;
            }
            $methodSets[] = $globalMethods;
        }

        foreach ($methodSets as $httpMethods) {
            if ($httpMethods === []) {
                return false;
            }

            foreach ($httpMethods as $httpMethod) {
                if (in_array(strtoupper($httpMethod), self::SAFE_HTTP_METHODS, true)) {
                    return false;
                }
            }
        }

        return true;
    }
}
