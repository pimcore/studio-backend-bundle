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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Hydrator\FormatedPathHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\MappedParameter\PathFormatterParameter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\FormatedPath;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\PathFormatterService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\FieldDefinition\FieldDefinitionWrapper;
use Pimcore\Bundle\StudioBackendBundle\FieldDefinition\Parser\DotNotationParserInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\PathFormatterInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use ReflectionClass;
use ReflectionParameter;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function in_array;

/**
 * @internal
 */
final class PathFormatterServiceTest extends Unit
{
    private const int SOURCE_ID = 1;

    /** @var array<int, array{target: array, path: string}> */
    private array $received = [];

    private int $formatterCalls = 0;

    public function testHiddenSourceIsForbidden(): void
    {
        $source = $this->makeEmpty(Concrete::class);
        $service = $this->createService($source, [], [$source]);

        $this->expectException(ForbiddenException::class);

        try {
            $service->formatPath($this->parameter(['a' => ['id' => 2, 'type' => 'object']]));
        } finally {
            $this->assertSame(0, $this->formatterCalls);
        }
    }

    public function testMissingSourceIsNotFound(): void
    {
        $service = $this->createService(null, [], []);

        $this->expectException(NotFoundException::class);
        $service->formatPath($this->parameter([]));
    }

    public function testOnlyViewableTargetsReachTheFormatter(): void
    {
        $source = $this->makeEmpty(Concrete::class);
        $visible = $this->makeEmpty(Concrete::class);
        $hidden = $this->makeEmpty(Concrete::class);
        $service = $this->createService(
            $source,
            ['object' => [10 => $visible, 11 => $hidden]],
            [$hidden]
        );

        $result = $service->formatPath($this->parameter([
            'ok' => ['id' => 10, 'type' => 'object'],
            'hidden' => ['id' => 11, 'type' => 'object'],
            'missing' => ['id' => 12, 'type' => 'object'],
            'unknown' => ['id' => 10, 'type' => 'banana'],
            'noid' => ['type' => 'object'],
        ]));

        $this->assertSame(['ok'], array_keys($this->received));
        $this->assertCount(1, $result);
        $this->assertSame('ok', $result[0]->getObjectReference());
    }

    public function testNoViewableTargetReturnsEmptyWithoutFormatter(): void
    {
        $source = $this->makeEmpty(Concrete::class);
        $hidden = $this->makeEmpty(Concrete::class);
        $service = $this->createService($source, ['object' => [11 => $hidden]], [$hidden]);

        $result = $service->formatPath($this->parameter([
            'hidden' => ['id' => 11, 'type' => 'object'],
            'missing' => ['id' => 12, 'type' => 'object'],
        ]));

        $this->assertSame([], $result);
        $this->assertSame(0, $this->formatterCalls);
    }

    public function testAllViewableTargetsArePassedWithOriginalKeys(): void
    {
        $source = $this->makeEmpty(Concrete::class);
        $one = $this->makeEmpty(Concrete::class);
        $two = $this->makeEmpty(Concrete::class);
        $service = $this->createService($source, ['object' => [10 => $one, 11 => $two]], []);

        $result = $service->formatPath($this->parameter([
            'a' => ['id' => 10, 'type' => 'object'],
            'b' => ['id' => 11, 'type' => 'object'],
        ]));

        $this->assertSame(['a', 'b'], array_keys($this->received));
        $this->assertCount(2, $result);
    }

    public function testTargetsWithoutModulePermissionAreExcluded(): void
    {
        $source = $this->makeEmpty(Concrete::class);
        $object = $this->makeEmpty(Concrete::class);
        $asset = $this->makeEmpty(ElementInterface::class);
        $service = $this->createService(
            $source,
            ['object' => [10 => $object], 'asset' => [20 => $asset]],
            [],
            [$asset]
        );

        $result = $service->formatPath($this->parameter([
            'obj' => ['id' => 10, 'type' => 'object'],
            'ast' => ['id' => 20, 'type' => 'asset'],
        ]));

        $this->assertSame(['obj'], array_keys($this->received));
        $this->assertCount(1, $result);
    }

    private function parameter(array $targets): PathFormatterParameter
    {
        return new PathFormatterParameter(self::SOURCE_ID, $targets, 'relation');
    }

    /**
     * @param array<string, array<int, ElementInterface>> $elements
     * @param array<ElementInterface> $denied
     */
    private function createService(
        ?Concrete $source,
        array $elements,
        array $denied,
        array $moduleDenied = []
    ): PathFormatterService {
        $this->received = [];
        $this->formatterCalls = 0;

        $resolver = $this->makeEmpty(ConcreteObjectResolverInterface::class, [
            'getById' => $source,
        ]);

        $user = $this->makeEmpty(UserInterface::class);
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $user,
            'hasElementModulePermission' => static function (ElementInterface $element) use ($moduleDenied): void {
                if (in_array($element, $moduleDenied, true)) {
                    throw new ForbiddenException();
                }
            },
            'hasElementPermission' => static function (ElementInterface $element) use ($denied): void {
                if (in_array($element, $denied, true)) {
                    throw new ForbiddenException();
                }
            },
        ]);

        $elementService = $this->makeEmpty(ElementServiceInterface::class, [
            'getElementById' => static function (string $type, int $id) use ($elements): ElementInterface {
                return $elements[$type][$id] ?? throw new NotFoundException($type, $id);
            },
        ]);

        $formatter = $this->makeEmpty(PathFormatterInterface::class, [
            'formatPath' => function (array $result, $source, array $targets): array {
                $this->formatterCalls++;
                $out = [];
                foreach ($targets as $key => $target) {
                    $this->received[$key] = ['target' => $target, 'path' => 'path ' . $key];
                    $out[$key] = 'path ' . $key;
                }

                return $out;
            },
        ]);

        $fd = $this->makeEmpty(ManyToManyObjectRelation::class, [
            'getPathFormatterClass' => 'Some\\Formatter',
        ]);

        $parser = $this->makeEmpty(DotNotationParserInterface::class, [
            'parse' => new FieldDefinitionWrapper($fd, 'object', 'relation'),
        ]);

        $hydrator = $this->makeEmpty(FormatedPathHydratorInterface::class, [
            'hydrate' => static fn (string|int $ref, int|string $path): FormatedPath => new FormatedPath(
                $ref,
                (string)$path
            ),
        ]);

        $arguments = [
            'concreteObjectResolver' => $resolver,
            'formatedPathHydrator' => $hydrator,
            'eventDispatcher' => $this->makeEmpty(EventDispatcherInterface::class),
            'pathFormatterResolver' => $this->makeEmpty(PathFormatterResolverInterface::class, [
                'resolvePathFormatter' => $formatter,
            ]),
            'dotNotationParser' => $parser,
            'securityService' => $security,
            'elementService' => $elementService,
        ];

        // Only pass what the constructor accepts, so the test reaches its assertions
        $accepted = array_map(
            static fn (ReflectionParameter $parameter): string => $parameter->getName(),
            (new ReflectionClass(PathFormatterService::class))->getConstructor()->getParameters()
        );

        return new PathFormatterService(...array_intersect_key($arguments, array_flip($accepted)));
    }
}
