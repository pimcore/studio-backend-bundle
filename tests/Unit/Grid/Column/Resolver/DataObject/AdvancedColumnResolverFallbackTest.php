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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Grid\Column\Resolver\DataObject;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\LocalizedFieldResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\CoreElementColumnResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\DataObject\AdvancedColumnResolver;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\ResolverTypeGuesserInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\Column;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\ColumnData;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\GridServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\TransformerLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\AdvancedColumnSourceFieldContext;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class AdvancedColumnResolverFallbackTest extends Unit
{
    public function testSubFieldIsReadWithoutFallbackWhenChainIsNotViewable(): void
    {
        $state = ['flag' => true, 'seen' => []];
        $subResolver = $this->subResolver($state);

        $resolver = $this->buildResolver($state, $subResolver, false);
        $resolver->resolveForCoreElement($this->column(['field' => 'title']), $this->element());

        self::assertSame([false], $state['seen']);
        self::assertTrue($state['flag']);
    }

    public function testSubFieldKeepsFallbackWhenChainIsViewable(): void
    {
        $state = ['flag' => true, 'seen' => []];
        $subResolver = $this->subResolver($state);

        $resolver = $this->buildResolver($state, $subResolver, true);
        $resolver->resolveForCoreElement($this->column(['field' => 'title']), $this->element());

        self::assertSame([true], $state['seen']);
        self::assertTrue($state['flag']);
    }

    public function testSubFieldRestoresFallbackWhenReadThrows(): void
    {
        $state = ['flag' => true, 'seen' => []];
        $subResolver = $this->subResolver($state, true);

        $resolver = $this->buildResolver($state, $subResolver, false);

        $thrown = false;

        try {
            $resolver->resolveForCoreElement($this->column(['field' => 'title']), $this->element());
        } catch (Exception) {
            $thrown = true;
        }

        self::assertTrue($thrown);
        self::assertSame([false], $state['seen']);
        self::assertTrue($state['flag']);
    }

    public function testLocalizedRelationIsReadWithoutFallbackWhenChainIsNotViewable(): void
    {
        $state = ['flag' => true, 'seen' => []];
        $resolver = $this->buildResolver($state, $this->subResolver($state), false);

        $resolver->resolveForCoreElement(
            $this->column(['relation' => 'supplier', 'field' => 'name']),
            $this->element($state)
        );

        // first read is the relation getter itself, executed with fallback off
        self::assertSame(false, $state['relationSeen'][0]);
        self::assertTrue($state['flag']);
    }

    public function testLocalizedRelationKeepsFallbackWhenChainIsViewable(): void
    {
        $state = ['flag' => true, 'seen' => []];
        $resolver = $this->buildResolver($state, $this->subResolver($state), true);

        $resolver->resolveForCoreElement(
            $this->column(['relation' => 'supplier', 'field' => 'name']),
            $this->element($state)
        );

        self::assertSame(true, $state['relationSeen'][0]);
        self::assertTrue($state['flag']);
    }

    public function testLocalizedRelationRestoresFallbackWhenReadThrows(): void
    {
        $state = ['flag' => true, 'seen' => [], 'relationThrows' => true];
        $resolver = $this->buildResolver($state, $this->subResolver($state), false);

        $thrown = false;

        try {
            $resolver->resolveForCoreElement(
                $this->column(['relation' => 'supplier', 'field' => 'name']),
                $this->element($state)
            );
        } catch (Exception) {
            $thrown = true;
        }

        self::assertTrue($thrown);
        self::assertSame(false, $state['relationSeen'][0]);
        self::assertTrue($state['flag']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function column(array $config): Column
    {
        return new Column(
            key: 'advanced',
            locale: 'de',
            type: 'dataobject.advanced',
            group: ['advanced'],
            config: [
                'advancedColumns' => [[
                    'key' => isset($config['relation']) ? 'relationField' : 'simpleField',
                    'config' => $config,
                ]],
                'transformers' => [],
            ],
        );
    }

    private function element(array &$state = []): Concrete
    {
        $element = new class() extends Concrete {
            public array $state = [];

            public function __construct()
            {
            }

            public function getClassId(): string
            {
                return 'LP';
            }

            public function getSupplier(?string $locale = null): mixed
            {
                $this->state['relationSeen'][] = $this->state['flag'];
                if (!empty($this->state['relationThrows'])) {
                    throw new Exception('boom');
                }

                return null;
            }
        };
        $element->state = &$state;

        return $element;
    }

    private function subResolver(array &$state, bool $throws = false): CoreElementColumnResolverInterface
    {
        return $this->makeEmpty(CoreElementColumnResolverInterface::class, [
            'resolveForCoreElement' => static function () use (&$state, $throws): ColumnData {
                $state['seen'][] = $state['flag'];
                if ($throws) {
                    throw new Exception('boom');
                }

                return new ColumnData(key: 'title', locale: 'de', value: 'x', fieldType: 'input');
            },
        ]);
    }

    private function buildResolver(
        array &$state,
        CoreElementColumnResolverInterface $subResolver,
        bool $chainViewable,
    ): AdvancedColumnResolver {
        return new AdvancedColumnResolver(
            $this->makeEmpty(TransformerLoaderInterface::class, ['loadTransformers' => []]),
            $this->makeEmpty(GridServiceInterface::class, [
                'getColumnResolvers' => ['dataobject.input' => $subResolver],
                'isLocaleViewableForElement' => true,
                'areFallbackLanguagesViewableForElement' => $chainViewable,
            ]),
            $this->makeEmpty(ResolverTypeGuesserInterface::class, [
                'guessType' => 'dataobject.input',
                'isLocalizable' => true,
            ]),
            $this->makeEmpty(ToolResolverInterface::class),
            $this->makeEmpty(LocalizedFieldResolverInterface::class, [
                'getGetFallbackValues' => static function () use (&$state): bool {
                    return $state['flag'];
                },
                'setGetFallbackValues' => static function (bool $value) use (&$state): void {
                    $state['flag'] = $value;
                },
            ]),
            new AdvancedColumnSourceFieldContext(),
            // every relation target is viewable: these tests are about the fallback flag only
            $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->makeEmpty(UserInterface::class),
            ]),
        );
    }
}
