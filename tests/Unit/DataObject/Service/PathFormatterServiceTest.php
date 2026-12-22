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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinition\Helper\PathFormatterResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Event\PreResponse\FormatedPathEvent;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Hydrator\FormatedPathHydrator;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Hydrator\FormatedPathHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\MappedParameter\PathFormatterParameter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\PathFormatterService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\FieldDefinition\FieldDefinitionWrapper;
use Pimcore\Bundle\StudioBackendBundle\FieldDefinition\Parser\DotNotationParserInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\PathFormatterInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use ReflectionClass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function in_array;

final class PathFormatterServiceTest extends Unit
{
    private Concrete $source;

    private UserInterface $user;

    private PathFormatterInterface $formatter;

    /** @var array<int, array> */
    private array $received = [];

    private int $resolverCalls = 0;

    private int $dispatched = 0;

    /** @var array<string, ElementInterface> */
    private array $elements = [];

    /** @var array<int, string> keys "type_id" the user may not view; source id as "object_1" */
    private array $denied = [];

    protected function _before(): void
    {
        $this->received = [];
        $this->resolverCalls = 0;
        $this->dispatched = 0;
        $this->elements = [];
        $this->denied = [];
        $this->source = $this->createMock(Concrete::class);
        $this->user = $this->createMock(UserInterface::class);

        $test = $this;
        $this->formatter = new class($test) implements PathFormatterInterface {
            public function __construct(private readonly PathFormatterServiceTest $test)
            {
            }

            public function formatPath(array $result, ElementInterface $source, array $targets, array $params): array
            {
                $this->test->record($targets);
                $out = [];
                foreach ($targets as $key => $target) {
                    $out[$key] = 'path of ' . $key;
                }

                return $out;
            }
        };
    }

    /** @internal used by the formatter stub */
    public function record(array $targets): void
    {
        $this->received[] = $targets;
    }

    public function testSourceNotFound(): void
    {
        $service = $this->createService(null);

        $this->expectException(NotFoundException::class);
        $service->formatPath(new PathFormatterParameter(1, [], 'field'));
    }

    public function testSourceWithoutViewPermissionIsForbidden(): void
    {
        $this->denied[] = 'source';
        $service = $this->createService($this->source);

        try {
            $service->formatPath(new PathFormatterParameter(
                1,
                ['object_2' => ['id' => 2, 'type' => 'object']],
                'field'
            ));
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException) {
            $this->assertSame(0, $this->resolverCalls);
            $this->assertSame([], $this->received);
        }
    }

    public function testUnviewableAndInvalidTargetsAreDropped(): void
    {
        $this->elements['object_10'] = $this->createMock(ElementInterface::class);
        $this->elements['object_11'] = $this->createMock(ElementInterface::class);
        $this->denied[] = 'object_11';
        // asset_12 does not exist
        $this->elements['document_13'] = $this->createMock(ElementInterface::class);

        $service = $this->createService($this->source);
        $allowed = ['id' => 10, 'type' => 'object'];

        $result = $service->formatPath(new PathFormatterParameter(1, [
            'object_10' => $allowed,
            'object_11' => ['id' => 11, 'type' => 'object'],
            'asset_12' => ['id' => 12, 'type' => 'asset'],
            'folder_13' => ['id' => 13, 'type' => 'folder'],
            'object_0' => ['id' => 0, 'type' => 'object'],
            'object_abc' => ['id' => 'abc', 'type' => 'object'],
            'object_none' => ['type' => 'object'],
            'junk' => 'junk',
        ], 'field'));

        $this->assertCount(1, $this->received);
        $this->assertSame(['object_10' => $allowed], $this->received[0]);
        $this->assertCount(1, $result);
        $this->assertSame('path of object_10', $result[0]->getFormatedPath());
    }

    public function testAllAllowedTargetsAreKept(): void
    {
        foreach (['object_1', 'asset_2', 'document_3'] as $key) {
            $this->elements[$key] = $this->createMock(ElementInterface::class);
        }
        $targets = [
            'object_1' => ['id' => 1, 'type' => 'object'],
            'asset_2' => ['id' => 2, 'type' => 'asset'],
            'document_3' => ['id' => 3, 'type' => 'document'],
        ];

        $service = $this->createService($this->source);
        $result = $service->formatPath(new PathFormatterParameter(1, $targets, 'field'));

        $this->assertSame([$targets], $this->received);
        $this->assertCount(3, $result);
        $this->assertSame(3, $this->dispatched);
    }

    private function createService(?Concrete $source): PathFormatterService
    {
        $objectResolver = $this->createMock(ConcreteObjectResolverInterface::class);
        $objectResolver->method('getById')->willReturn($source);

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($this->user);
        $security->method('hasElementPermission')->willReturnCallback(
            function (ElementInterface $element) {
                if ($element === $this->source) {
                    if (in_array('source', $this->denied, true)) {
                        throw new ForbiddenException();
                    }

                    return;
                }
                $key = array_search($element, $this->elements, true);
                if ($key !== false && in_array($key, $this->denied, true)) {
                    throw new ForbiddenException();
                }
            }
        );

        $elementService = $this->createMock(ElementServiceInterface::class);
        $elementService->method('getElementById')->willReturnCallback(
            function (string $type, int $id): ElementInterface {
                return $this->elements[$type . '_' . $id] ?? throw new NotFoundException($type, $id);
            }
        );

        $fd = new ManyToManyRelation();
        $fd->setPathFormatterClass('Dummy');
        $parser = $this->createMock(DotNotationParserInterface::class);
        $parser->method('parse')->willReturn(new FieldDefinitionWrapper($fd, 'object', 'field'));

        $pathResolver = $this->createMock(PathFormatterResolverInterface::class);
        $pathResolver->method('resolvePathFormatter')->willReturnCallback(function () {
            $this->resolverCalls++;

            return $this->formatter;
        });

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(FormatedPathEvent::EVENT_NAME, function () {
            $this->dispatched++;
        });

        $available = [
            ConcreteObjectResolverInterface::class => $objectResolver,
            FormatedPathHydratorInterface::class => new FormatedPathHydrator(),
            EventDispatcherInterface::class => $dispatcher,
            PathFormatterResolverInterface::class => $pathResolver,
            DotNotationParserInterface::class => $parser,
            SecurityServiceInterface::class => $security,
            ElementServiceInterface::class => $elementService,
        ];

        // Build by parameter type so the test also runs against the unfixed constructor
        $args = [];
        $constructor = (new ReflectionClass(PathFormatterService::class))->getConstructor();
        foreach ($constructor->getParameters() as $param) {
            $args[] = $available[$param->getType()->getName()];
        }

        return new PathFormatterService(...$args);
    }
}
