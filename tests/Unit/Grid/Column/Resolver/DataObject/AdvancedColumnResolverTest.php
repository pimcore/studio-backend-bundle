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

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\LocalizedFieldResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\CoreElementColumnResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ExportResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\DataObject\AdvancedColumnResolver;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\ResolverTypeGuesserInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\Column;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\ColumnData;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\GridServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\TransformerLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\AdvancedValue;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\UserInterface;
use function in_array;

/**
 * @internal
 */
final class AdvancedColumnResolverTest extends Unit
{
    public function testResolveForCoreElementResolvesClassificationStoreField(): void
    {
        $classificationStoreResolver = $this->makeEmpty(CoreElementColumnResolverInterface::class, [
            'resolveForCoreElement' => static function (Column $column): ColumnData {
                // The advanced resolver must forward the picked group/key as the sub column config
                self::assertSame('dataobject.classificationstore', $column->getType());
                self::assertSame('csstore', $column->getKey());
                self::assertSame(['groupId' => 5, 'keyId' => 7], $column->getConfig());

                return new ColumnData(
                    key: 'csstore.size',
                    locale: null,
                    value: 'XL',
                    fieldType: 'input',
                );
            },
        ]);

        $resolver = new AdvancedColumnResolver(
            $this->makeEmpty(TransformerLoaderInterface::class, ['loadTransformers' => []]),
            $this->makeEmpty(GridServiceInterface::class, [
                'getColumnResolvers' => ['dataobject.classificationstore' => $classificationStoreResolver],
                'isLocaleViewableForElement' => true,
            ]),
            $this->makeEmpty(ResolverTypeGuesserInterface::class, [
                'guessType' => 'dataobject.classificationstore',
                'isLocalizable' => false,
            ]),
            $this->makeEmpty(ToolResolverInterface::class),
            $this->makeEmpty(LocalizedFieldResolverInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
        );

        $column = new Column(
            key: 'advanced',
            locale: null,
            type: 'dataobject.advanced',
            group: ['advanced'],
            config: [
                'advancedColumns' => [
                    [
                        'key' => 'simpleField',
                        'config' => ['field' => 'csstore', 'groupId' => 5, 'keyId' => 7],
                    ],
                ],
                'transformers' => [],
            ],
        );

        $element = $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR']);

        $result = $resolver->resolveForCoreElement($column, $element);

        $values = $result->getValue();
        $this->assertIsArray($values);
        $this->assertCount(1, $values);
        $this->assertInstanceOf(AdvancedValue::class, $values[0]);
        $this->assertSame('XL', $values[0]->getValue());
        $this->assertSame('input', $values[0]->getType());
        $this->assertSame('csstore', $values[0]->getFieldName());
        $this->assertNull($values[0]->getRelation());
    }

    /**
     * A denied locale for a simple field must skip that field entirely and never reach its
     * sub-resolver - otherwise the "advanced" column would leak values for languages a role's
     * "Viewable Languages" workspace permission restricts.
     *
     * @see https://pimcore.atlassian.net/browse/PEES-1063
     */
    public function testResolveForCoreElementSkipsFieldWhenLocaleNotViewable(): void
    {
        $subResolver = $this->makeEmpty(CoreElementColumnResolverInterface::class, [
            'resolveForCoreElement' => Expected::never(),
        ]);

        $resolver = new AdvancedColumnResolver(
            $this->makeEmpty(TransformerLoaderInterface::class, ['loadTransformers' => []]),
            $this->makeEmpty(GridServiceInterface::class, [
                'getColumnResolvers' => ['dataobject.input' => $subResolver],
                'isLocaleViewableForElement' => false,
            ]),
            $this->makeEmpty(ResolverTypeGuesserInterface::class, [
                'guessType' => 'dataobject.input',
                'isLocalizable' => true,
            ]),
            $this->makeEmpty(ToolResolverInterface::class),
            $this->makeEmpty(LocalizedFieldResolverInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
        );

        $column = new Column(
            key: 'advanced',
            locale: 'de',
            type: 'dataobject.advanced',
            group: ['advanced'],
            config: [
                'advancedColumns' => [
                    [
                        'key' => 'simpleField',
                        'config' => ['field' => 'name'],
                    ],
                ],
                'transformers' => [],
            ],
        );

        $element = $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR']);

        $result = $resolver->resolveForCoreElement($column, $element);

        self::assertSame([], $result->getValue());
    }

    /**
     * A localizable sub-field that inherits a null locale from its parent column is implicitly
     * read in the request/default locale by core. The resolver must tell the grid service that
     * the field is localized so the implicit locale gets authorized - passing a null locale
     * without that flag would silently skip the language permission check.
     *
     * @see https://pimcore.atlassian.net/browse/PEES-1063
     */
    public function testResolveForCoreElementFlagsLocalizableFieldWithoutExplicitLocale(): void
    {
        $capturedArgs = null;

        $subResolver = $this->makeEmpty(CoreElementColumnResolverInterface::class, [
            'resolveForCoreElement' => Expected::never(),
        ]);

        $resolver = new AdvancedColumnResolver(
            $this->makeEmpty(TransformerLoaderInterface::class, ['loadTransformers' => []]),
            $this->makeEmpty(GridServiceInterface::class, [
                'getColumnResolvers' => ['dataobject.input' => $subResolver],
                'isLocaleViewableForElement' => static function (
                    $element,
                    ?string $locale,
                    $user = null,
                    bool $isLocalizedField = false
                ) use (&$capturedArgs): bool {
                    $capturedArgs = ['locale' => $locale, 'isLocalizedField' => $isLocalizedField];

                    return false;
                },
            ]),
            $this->makeEmpty(ResolverTypeGuesserInterface::class, [
                'guessType' => 'dataobject.input',
                'isLocalizable' => true,
            ]),
            $this->makeEmpty(ToolResolverInterface::class),
            $this->makeEmpty(LocalizedFieldResolverInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
        );

        $column = new Column(
            key: 'advanced',
            locale: null,
            type: 'dataobject.advanced',
            group: ['advanced'],
            config: [
                'advancedColumns' => [
                    [
                        'key' => 'simpleField',
                        'config' => ['field' => 'name'],
                    ],
                ],
                'transformers' => [],
            ],
        );

        $element = $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR']);

        $result = $resolver->resolveForCoreElement($column, $element);

        self::assertSame([], $result->getValue());
        self::assertSame(['locale' => null, 'isLocalizedField' => true], $capturedArgs);
    }

    private function relationColumn(): Column
    {
        return new Column(
            key: 'advanced',
            locale: null,
            type: 'dataobject.advanced',
            group: ['advanced'],
            config: [
                'advancedColumns' => [
                    [
                        'key' => 'relationField',
                        'config' => ['relation' => 'supplier', 'field' => 'name'],
                    ],
                ],
                'transformers' => [],
            ],
        );
    }

    private function relatedObject(string $label): Concrete
    {
        return new class($label) extends Concrete {
            public function __construct(public string $label)
            {
            }

            public function getClassId(): string
            {
                return 'LP';
            }
        };
    }

    /**
     * getObject() resolves the object by its id, so the wrapper is stubbed instead of backed by a stored object.
     */
    private function objectMetadata(string $label): ObjectMetadata
    {
        return $this->makeEmpty(ObjectMetadata::class, ['getObject' => $this->relatedObject($label)]);
    }

    private function elementMetadata(string $label): ElementMetadata
    {
        return $this->makeEmpty(ElementMetadata::class, ['getElement' => $this->relatedObject($label)]);
    }

    private function rowObject(mixed $supplier): Concrete
    {
        $row = new class() extends Concrete {
            public mixed $supplier = null;

            public function __construct()
            {
            }

            public function getClassId(): string
            {
                return 'LP';
            }

            public function getSupplier(): mixed
            {
                return $this->supplier;
            }
        };
        $row->supplier = $supplier;

        return $row;
    }

    /**
     * @param string[] $resolvedLabels
     */
    private function buildResolver(
        SecurityServiceInterface $securityService,
        array &$resolvedLabels,
    ): AdvancedColumnResolver {
        $subResolver = new class($resolvedLabels) implements
            CoreElementColumnResolverInterface,
            ExportResolverInterface {
            public function __construct(private array &$labels)
            {
            }

            public function resolveForCoreElement(Column $column, $element): ColumnData
            {
                $this->labels[] = $element->label;

                return new ColumnData(key: 'name', locale: null, value: $element->label, fieldType: 'input');
            }

            public function resolveForExport(Column $column, $element, UserInterface $user): ColumnData
            {
                $this->labels[] = $element->label;

                return new ColumnData(key: 'name', locale: null, value: $element->label, fieldType: 'input');
            }
        };

        return new AdvancedColumnResolver(
            $this->makeEmpty(TransformerLoaderInterface::class, ['loadTransformers' => []]),
            $this->makeEmpty(GridServiceInterface::class, [
                'getColumnResolvers' => ['dataobject.input' => $subResolver],
                'isLocaleViewableForElement' => true,
            ]),
            $this->makeEmpty(ResolverTypeGuesserInterface::class, [
                'guessType' => 'dataobject.input',
                'isLocalizable' => false,
            ]),
            $this->makeEmpty(ToolResolverInterface::class),
            $this->makeEmpty(LocalizedFieldResolverInterface::class),
            $securityService,
        );
    }

    /**
     * @param string[] $deniedLabels
     */
    private function securityDenying(UserInterface $user, array $deniedLabels): SecurityServiceInterface
    {
        return $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $user,
            'hasElementPermission' => static function ($element) use ($deniedLabels): void {
                if (in_array($element->label, $deniedLabels, true)) {
                    throw new ForbiddenException();
                }
            },
        ]);
    }

    /**
     * The getter of an advanced many-to-many object relation returns ObjectMetadata wrappers, not objects.
     *
     * @see https://github.com/pimcore/platform-version/issues/953
     */
    public function testAdvancedManyToManyObjectRelationResolvesWrappedObjects(): void
    {
        $resolved = [];
        $resolver = $this->buildResolver(
            $this->securityDenying($this->makeEmpty(UserInterface::class), ['hidden']),
            $resolved
        );

        $result = $resolver->resolveForCoreElement(
            $this->relationColumn(),
            $this->rowObject([
                $this->objectMetadata('first'),
                $this->objectMetadata('hidden'),
                $this->objectMetadata('second'),
            ])
        );

        $values = $result->getValue();
        self::assertCount(2, $values);
        self::assertSame('first', $values[0]->getValue());
        self::assertSame('second', $values[1]->getValue());
        self::assertSame('supplier', $values[0]->getRelation());
        self::assertSame(['first', 'second'], $resolved);
    }

    /**
     * The getter of an advanced many-to-many relation (any element type) returns ElementMetadata wrappers.
     *
     * @see https://github.com/pimcore/platform-version/issues/953
     */
    public function testAdvancedManyToManyRelationResolvesWrappedObjects(): void
    {
        $resolved = [];
        $resolver = $this->buildResolver(
            $this->securityDenying($this->makeEmpty(UserInterface::class), []),
            $resolved
        );

        $result = $resolver->resolveForCoreElement(
            $this->relationColumn(),
            $this->rowObject([$this->elementMetadata('first')])
        );

        $values = $result->getValue();
        self::assertCount(1, $values);
        self::assertSame('first', $values[0]->getValue());
        self::assertSame(['first'], $resolved);
    }

    public function testAdvancedRelationWithoutWrappedObjectIsSkipped(): void
    {
        $resolved = [];
        $resolver = $this->buildResolver(
            $this->securityDenying($this->makeEmpty(UserInterface::class), []),
            $resolved
        );

        $result = $resolver->resolveForCoreElement(
            $this->relationColumn(),
            $this->rowObject([new ObjectMetadata('supplier'), new ElementMetadata('supplier')])
        );

        self::assertSame([], $resolved);
        self::assertSame([], $result->getValue());
    }

    public function testRelationTargetWithoutViewPermissionIsNotResolved(): void
    {
        $resolved = [];
        $resolver = $this->buildResolver(
            $this->securityDenying($this->makeEmpty(UserInterface::class), ['hidden']),
            $resolved
        );

        $result = $resolver->resolveForCoreElement(
            $this->relationColumn(),
            $this->rowObject($this->relatedObject('hidden'))
        );

        self::assertSame([], $resolved);
        self::assertSame([], $result->getValue());
    }

    public function testMixedToManyRelationOnlyResolvesViewableTargets(): void
    {
        $resolved = [];
        $resolver = $this->buildResolver(
            $this->securityDenying($this->makeEmpty(UserInterface::class), ['hidden']),
            $resolved
        );

        $result = $resolver->resolveForCoreElement(
            $this->relationColumn(),
            $this->rowObject([$this->relatedObject('visible'), $this->relatedObject('hidden')])
        );

        $values = $result->getValue();
        self::assertCount(1, $values);
        self::assertSame('visible', $values[0]->getValue());
        self::assertSame('supplier', $values[0]->getRelation());
        self::assertSame(['visible'], $resolved);
    }

    public function testExportChecksPermissionWithExportUserAndOmitsHiddenTarget(): void
    {
        $exportUser = $this->makeEmpty(UserInterface::class);
        $checked = [];
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $this->makeEmpty(UserInterface::class),
            'hasElementPermission' => static function ($element, $user) use (&$checked): void {
                $checked[] = $user;

                throw new ForbiddenException();
            },
        ]);
        $resolved = [];
        $resolver = $this->buildResolver($security, $resolved);

        $result = $resolver->resolveForExport(
            $this->relationColumn(),
            $this->rowObject($this->relatedObject('hidden')),
            $exportUser
        );

        self::assertSame([], $resolved);
        self::assertSame('', $result->getValue());
        self::assertCount(1, $checked);
        self::assertSame($exportUser, $checked[0]);
    }

    public function testNoRelationValuesWhenCurrentUserCannotBeResolved(): void
    {
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => static function (): never {
                throw new UserNotFoundException();
            },
        ]);
        $resolved = [];
        $resolver = $this->buildResolver($security, $resolved);

        $result = $resolver->resolveForCoreElement(
            $this->relationColumn(),
            $this->rowObject($this->relatedObject('any'))
        );

        self::assertSame([], $resolved);
        self::assertSame([], $result->getValue());
    }

    public function testExportUserIsNotReusedForLaterCoreElementResolution(): void
    {
        $exportUser = $this->makeEmpty(UserInterface::class);
        $currentUser = $this->makeEmpty(UserInterface::class);
        $checked = [];
        $security = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => $currentUser,
            'hasElementPermission' => static function ($element, $user) use (&$checked): void {
                $checked[] = $user;
            },
        ]);
        $resolved = [];
        $resolver = $this->buildResolver($security, $resolved);
        $row = $this->rowObject($this->relatedObject('a'));

        $resolver->resolveForExport($this->relationColumn(), $row, $exportUser);
        $checked = [];
        $resolver->resolveForCoreElement($this->relationColumn(), $row);

        self::assertCount(1, $checked);
        self::assertSame($currentUser, $checked[0]);
    }
}
