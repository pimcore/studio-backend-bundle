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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Service;

use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinition\Helper\PathFormatterResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Event\PreResponse\FormatedPathEvent;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Hydrator\FormatedPathHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\MappedParameter\PathFormatterParameter;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\FieldDefinition\Parser\DotNotationParserInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\DataObject\ClassDefinition\PathFormatterAwareInterface;
use Pimcore\Model\DataObject\ClassDefinition\PathFormatterInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function ctype_digit;
use function in_array;
use function is_array;
use function is_int;
use function is_string;

/**
 * @internal
 */
final readonly class PathFormatterService implements PathFormatterServiceInterface
{
    private const array ALLOWED_TARGET_TYPES = [
        ElementTypes::TYPE_OBJECT,
        ElementTypes::TYPE_ASSET,
        ElementTypes::TYPE_DOCUMENT,
    ];

    public function __construct(
        private ConcreteObjectResolverInterface $concreteObjectResolver,
        private FormatedPathHydratorInterface $formatedPathHydrator,
        private EventDispatcherInterface $eventDispatcher,
        private PathFormatterResolverInterface $pathFormatterResolver,
        private DotNotationParserInterface $dotNotationParser,
        private SecurityServiceInterface $securityService,
        private ElementServiceInterface $elementService,
    ) {
    }

    /**
     * @throws ForbiddenException
     * @throws NotFoundException
     * @throws UserNotFoundException
     */
    public function formatPath(PathFormatterParameter $parameter): array
    {
        $concreteObject = $this->concreteObjectResolver->getById($parameter->getObjectId());

        if (!$concreteObject) {
            throw new NotFoundException('object', $parameter->getObjectId());
        }

        $user = $this->securityService->getCurrentUser();
        $this->securityService->hasElementPermission(
            $concreteObject,
            $user,
            ElementPermissions::VIEW_PERMISSION
        );

        $targets = $this->filterViewableTargets($parameter->getTargets(), $user);
        if ($targets === []) {
            return [];
        }

        try {
            $result = [];
            $formatedPaths = $this->convert($concreteObject, $parameter->getFieldName(), $targets);

            foreach ($formatedPaths as $key => $formatedPath) {
                $formatedPath = $this->formatedPathHydrator->hydrate($key, $formatedPath);

                $this->eventDispatcher->dispatch(
                    new FormatedPathEvent($formatedPath),
                    FormatedPathEvent::EVENT_NAME
                );

                $result[] = $formatedPath;
            }

            return $result;

        } catch (InvalidArgumentException) {
            return [];
        }
    }

    /**
     * Keeps only targets with a valid id and type which exist and which the user may view.
     * The original keys are preserved, as they are used as references in the result.
     */
    private function filterViewableTargets(array $targets, UserInterface $user): array
    {
        $viewable = [];

        foreach ($targets as $key => $target) {
            if (!is_array($target)) {
                continue;
            }

            $type = $target['type'] ?? null;
            if (!is_string($type) || !in_array($type, self::ALLOWED_TARGET_TYPES, true)) {
                continue;
            }

            $id = $target['id'] ?? null;
            if (is_string($id) && ctype_digit($id)) {
                $id = (int)$id;
            }

            if (!is_int($id) || $id <= 0) {
                continue;
            }

            try {
                $element = $this->elementService->getElementById($type, $id);
                $this->securityService->hasElementModulePermission($element, $user);
                $this->securityService->hasElementPermission(
                    $element,
                    $user,
                    ElementPermissions::VIEW_PERMISSION
                );
            } catch (NotFoundException|ForbiddenException) {
                continue;
            }

            $viewable[$key] = $target;
        }

        return $viewable;
    }

    private function convert(Concrete $source, string $dotNotation, array $targets): array
    {
        $context = $this->dotNotationParser->parse($source, $dotNotation);
        $fd = $context->getFieldDefinition();

        if (!$fd instanceof PathFormatterAwareInterface) {
            throw new InvalidArgumentException('FieldDefinition is not PathFormatterAware');
        }

        $formatterClass = $fd->getPathFormatterClass();

        if (!$formatterClass) {
            throw new InvalidArgumentException('PathFormatterClass is not defined');
        }

        $pathFormatter = $this->pathFormatterResolver->resolvePathFormatter($formatterClass);

        if (!$pathFormatter instanceof PathFormatterInterface) {
            throw new InvalidArgumentException('PathFormatter is not an instance of PathFormatterInterface');
        }

        return $pathFormatter->formatPath([], $source, $targets, [
            'fd' => $fd,
            'context' => [
                'containerType' => $context->getContainerType(),
                'fieldname' => $context->getFieldName(),
                'subContainerType' => $context->getSubContainerType(),
                'subContainerKey' => $context->getSubContainerKey(),
            ],
        ]);
    }
}
