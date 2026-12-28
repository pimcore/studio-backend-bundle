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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\LocalizedFieldResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\CoreElementColumnResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ExportResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\DataObject\AdapterResolver;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\DataObject\AdvancedColumnResolver;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Resolver\ResolverTypeGuesserInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\TransformerInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\Column;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\ColumnData;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\GridServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\TransformerLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\AdvancedColumnSourceFieldContext;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\AdvancedValue;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\UserInterface;
use RuntimeException;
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
            new AdvancedColumnSourceFieldContext(),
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

    public function testResolveForCoreElementForwardsClassificationStoreIdentifiers(): void
    {
        $forwarded = [];
        $classificationStoreResolver = $this->makeEmpty(CoreElementColumnResolverInterface::class, [
            'resolveForCoreElement' => static function (Column $column) use (&$forwarded): ColumnData {
                $forwarded = $column->getConfig();

                return new ColumnData(key: 'csstore.size', locale: null, value: 'XL', fieldType: 'input');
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
            new AdvancedColumnSourceFieldContext(),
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
                        'config' => [
                            'field' => 'csstore',
                            'groupIdentifier' => 'product-data',
                            'keyIdentifier' => 'weight',
                        ],
                    ],
                ],
                'transformers' => [],
            ],
        );

        $resolver->resolveForCoreElement($column, $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR']));

        $this->assertSame('product-data', $forwarded['groupIdentifier']);
        $this->assertSame('weight', $forwarded['keyIdentifier']);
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
            new AdvancedColumnSourceFieldContext(),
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
            new AdvancedColumnSourceFieldContext(),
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

    /**
     * Regression test with a real AdapterResolver: fallback values on, system default language "en",
     * the "de" value empty. The export with a transformer must stay empty like the export without one,
     * while the interactive grid keeps its jump to the default language.
     */
    public function testExportWithTransformerDoesNotFallBackToDefaultLanguage(): void
    {
        $sourceFieldContext = new AdvancedColumnSourceFieldContext();
        $adapterResolver = new AdapterResolver(
            $this->makeEmpty(DataServiceInterface::class, [
                'getNormalizedValue' => static fn (mixed $value): mixed => $value,
            ]),
            $this->makeEmpty(InheritanceServiceInterface::class),
            $this->makeEmpty(DataObjectServiceResolverInterface::class),
            $this->makeEmpty(ToolResolverInterface::class, ['getDefaultLanguage' => 'en']),
            $this->makeEmpty(LocalizedFieldResolverInterface::class, ['doGetFallbackValues' => true]),
            $sourceFieldContext,
            $this->makeEmpty(SecurityServiceInterface::class),
        );
        $resolver = $this->makeResolverWithNoopTransformer($adapterResolver, $sourceFieldContext, 'dataobject.adapter');
        $column = $this->makeAdvancedColumnWithTransformer('description');
        $element = $this->makeElementWithDescriptions(['de' => '', 'en' => 'English text']);

        $exported = $resolver->resolveForExport($column, $element, $this->makeEmpty(UserInterface::class));
        $displayed = $resolver->resolveForCoreElement($column, $element);

        self::assertSame('', $exported->getValue());
        self::assertSame('English text', $displayed->getValue()[0]->getValue());
    }

    public function testResolveForExportMarksSourceFieldContextWhileResolving(): void
    {
        $sourceFieldContext = new AdvancedColumnSourceFieldContext();
        $observed = null;
        $resolver = $this->makeResolverWithNoopTransformer(
            $this->makeObservingSubResolver($sourceFieldContext, $observed),
            $sourceFieldContext
        );

        $resolver->resolveForExport(
            $this->makeAdvancedColumnWithTransformer('description'),
            $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR']),
            $this->makeEmpty(UserInterface::class)
        );

        self::assertTrue($observed, 'the flag must be set while the source field resolves');
        self::assertFalse($sourceFieldContext->isResolvingSourceField(), 'the flag must be cleared afterwards');
    }

    public function testResolveForCoreElementLeavesSourceFieldContextUnset(): void
    {
        $sourceFieldContext = new AdvancedColumnSourceFieldContext();
        $observed = null;
        $resolver = $this->makeResolverWithNoopTransformer(
            $this->makeObservingSubResolver($sourceFieldContext, $observed),
            $sourceFieldContext
        );

        $resolver->resolveForCoreElement(
            $this->makeAdvancedColumnWithTransformer('description'),
            $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR'])
        );

        self::assertFalse($observed, 'the interactive grid must keep its default-language fallback');
    }

    public function testResolveForExportClearsSourceFieldContextWhenResolvingThrows(): void
    {
        $sourceFieldContext = new AdvancedColumnSourceFieldContext();
        $subResolver = $this->makeEmpty(CoreElementColumnResolverInterface::class, [
            'resolveForCoreElement' => static fn (): ColumnData => throw new RuntimeException('broken field'),
        ]);
        $resolver = $this->makeResolverWithNoopTransformer($subResolver, $sourceFieldContext);

        try {
            $resolver->resolveForExport(
                $this->makeAdvancedColumnWithTransformer('description'),
                $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR']),
                $this->makeEmpty(UserInterface::class)
            );
            self::fail('the exception must propagate');
        } catch (RuntimeException) {
            self::assertFalse($sourceFieldContext->isResolvingSourceField());
        }
    }

    public function testResolveForExportRestoresAnAlreadySetSourceFieldContext(): void
    {
        $sourceFieldContext = new AdvancedColumnSourceFieldContext();
        $sourceFieldContext->setResolvingSourceField(true);
        $observed = null;
        $resolver = $this->makeResolverWithNoopTransformer(
            $this->makeObservingSubResolver($sourceFieldContext, $observed),
            $sourceFieldContext
        );

        $resolver->resolveForExport(
            $this->makeAdvancedColumnWithTransformer('description'),
            $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR']),
            $this->makeEmpty(UserInterface::class)
        );

        self::assertTrue($sourceFieldContext->isResolvingSourceField(), 'an outer caller must keep its flag');
    }

    /**
     * A source field with no value at the resolved locale (and no fallback) resolves to `null`.
     * `null` is not string-convertible, so the export loop used to fall through to
     * `json_encode(null)`, which is literally the four characters "null" - indistinguishable from a
     * legitimate value. It must export as an empty string instead.
     */
    public function testResolveForExportConvertsMissingSourceValueToEmptyStringNotLiteralNull(): void
    {
        $result = $this->resolveExportForSingleValue(null);

        self::assertSame('', $result->getValue());
    }

    /**
     * A `null` nested inside an array (e.g. one item of a multi-value source field left empty) is a
     * different case from a bare top-level `null`: it is standard, unambiguous JSON, not the
     * literal string "null" the export loop must avoid for a missing scalar value.
     */
    public function testResolveForExportKeepsNullInsideAnArrayAsJson(): void
    {
        $result = $this->resolveExportForSingleValue(['a', null]);

        self::assertSame('["a",null]', $result->getValue());
    }

    /**
     * {@see AdvancedColumnResolver::resolveForCoreElement()} never stringifies its values - it
     * returns the raw {@see AdvancedValue} list as-is, so a missing source value stays a real PHP
     * `null` there and the "null"-string bug never applied to this path in the first place.
     */
    public function testResolveForCoreElementKeepsRawNullValue(): void
    {
        $subResolver = $this->makeEmpty(CoreElementColumnResolverInterface::class, [
            'resolveForCoreElement' => static fn (): ColumnData => new ColumnData(
                key: 'description',
                locale: 'de',
                value: null,
                fieldType: 'input',
            ),
        ]);

        $resolver = new AdvancedColumnResolver(
            $this->makeEmpty(TransformerLoaderInterface::class, ['loadTransformers' => []]),
            $this->makeEmpty(GridServiceInterface::class, [
                'getColumnResolvers' => ['dataobject.input' => $subResolver],
                'isLocaleViewableForElement' => true,
            ]),
            $this->makeEmpty(ResolverTypeGuesserInterface::class, [
                'guessType' => 'dataobject.input',
                'isLocalizable' => true,
            ]),
            $this->makeEmpty(ToolResolverInterface::class),
            $this->makeEmpty(LocalizedFieldResolverInterface::class),
            new AdvancedColumnSourceFieldContext(),
            $this->makeEmpty(SecurityServiceInterface::class),
        );

        $column = $this->makeAdvancedColumn('description', withTransformer: false);
        $element = $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR']);

        $result = $resolver->resolveForCoreElement($column, $element);

        $values = $result->getValue();
        self::assertCount(1, $values);
        self::assertInstanceOf(AdvancedValue::class, $values[0]);
        self::assertNull($values[0]->getValue());
    }

    private function resolveExportForSingleValue(mixed $sourceValue): ColumnData
    {
        $subResolver = $this->makeEmpty(CoreElementColumnResolverInterface::class, [
            'resolveForCoreElement' => static fn (): ColumnData => new ColumnData(
                key: 'description',
                locale: 'de',
                value: $sourceValue,
                fieldType: 'input',
            ),
        ]);

        $transformer = $this->makeEmpty(TransformerInterface::class, [
            'transform' => static fn (array $value): array => $value,
        ]);

        $resolver = new AdvancedColumnResolver(
            $this->makeEmpty(TransformerLoaderInterface::class, ['loadTransformers' => ['noop' => $transformer]]),
            $this->makeEmpty(GridServiceInterface::class, [
                'getColumnResolvers' => ['dataobject.input' => $subResolver],
                'isLocaleViewableForElement' => true,
            ]),
            $this->makeEmpty(ResolverTypeGuesserInterface::class, [
                'guessType' => 'dataobject.input',
                'isLocalizable' => true,
            ]),
            $this->makeEmpty(ToolResolverInterface::class),
            $this->makeEmpty(LocalizedFieldResolverInterface::class),
            new AdvancedColumnSourceFieldContext(),
            $this->makeEmpty(SecurityServiceInterface::class),
        );

        $column = $this->makeAdvancedColumnWithTransformer('description');
        $element = $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR']);
        $user = $this->makeEmpty(UserInterface::class);

        return $resolver->resolveForExport($column, $element, $user);
    }

    private function makeResolverWithNoopTransformer(
        object $subResolver,
        AdvancedColumnSourceFieldContext $sourceFieldContext,
        string $resolverType = 'dataobject.input'
    ): AdvancedColumnResolver {
        $transformer = $this->makeEmpty(TransformerInterface::class, [
            'transform' => static fn (array $value): array => $value,
        ]);

        return new AdvancedColumnResolver(
            $this->makeEmpty(TransformerLoaderInterface::class, ['loadTransformers' => ['noop' => $transformer]]),
            $this->makeEmpty(GridServiceInterface::class, [
                'getColumnResolvers' => [$resolverType => $subResolver],
                'isLocaleViewableForElement' => true,
            ]),
            $this->makeEmpty(ResolverTypeGuesserInterface::class, [
                'guessType' => $resolverType,
                'isLocalizable' => true,
            ]),
            $this->makeEmpty(ToolResolverInterface::class),
            $this->makeEmpty(LocalizedFieldResolverInterface::class),
            $sourceFieldContext,
            $this->makeEmpty(SecurityServiceInterface::class),
        );
    }

    private function makeObservingSubResolver(
        AdvancedColumnSourceFieldContext $sourceFieldContext,
        ?bool &$observed
    ): CoreElementColumnResolverInterface {
        return $this->makeEmpty(CoreElementColumnResolverInterface::class, [
            'resolveForCoreElement' => function () use ($sourceFieldContext, &$observed): ColumnData {
                $observed = $sourceFieldContext->isResolvingSourceField();

                return new ColumnData(key: 'description', locale: 'de', value: 'raw value', fieldType: 'input');
            },
        ]);
    }

    /**
     * @param array<string, string> $descriptions
     */
    private function makeElementWithDescriptions(array $descriptions): Concrete
    {
        $classDefinition = new ClassDefinition();
        $classDefinition->addFieldDefinition('description', new Input());

        return new class($classDefinition, $descriptions) extends Concrete {
            /**
             * @param array<string, string> $descriptions
             */
            public function __construct(
                private readonly ClassDefinition $testClassDefinition,
                private readonly array $descriptions
            ) {
            }

            public function getClass(): ClassDefinition
            {
                return $this->testClassDefinition;
            }

            public function getClassId(): string
            {
                return 'CAR';
            }

            public function getDescription(?string $language = null): string
            {
                return $this->descriptions[$language] ?? '';
            }
        };
    }

    private function makeAdvancedColumnWithTransformer(string $field): Column
    {
        return $this->makeAdvancedColumn($field, withTransformer: true);
    }

    private function makeAdvancedColumn(string $field, bool $withTransformer): Column
    {
        return new Column(
            key: 'advanced',
            locale: 'de',
            type: 'dataobject.advanced',
            group: ['advanced'],
            config: [
                'advancedColumns' => [
                    [
                        'key' => 'simpleField',
                        'config' => ['field' => $field],
                    ],
                ],
                'transformers' => $withTransformer ? [['key' => 'noop', 'config' => []]] : [],
            ],
        );
    }

    /**
     * The getter of an advanced many-to-many object relation returns ObjectMetadata wrappers, not objects.
     *
     * @see https://github.com/pimcore/platform-version/issues/953
     */
    public function testAdvancedManyToManyObjectRelationResolvesWrappedObjects(): void
    {
        $resolved = [];
        $resolver = $this->makeRelationResolver($resolved);

        $result = $resolver->resolveForCoreElement(
            $this->makeRelationColumn(),
            $this->makeRowObject([$this->makeObjectMetadata('first'), $this->makeObjectMetadata('second')])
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
        $resolver = $this->makeRelationResolver($resolved);

        $result = $resolver->resolveForCoreElement(
            $this->makeRelationColumn(),
            $this->makeRowObject([$this->makeElementMetadata('first')])
        );

        $values = $result->getValue();
        self::assertCount(1, $values);
        self::assertSame('first', $values[0]->getValue());
        self::assertSame(['first'], $resolved);
    }

    public function testAdvancedRelationWithoutWrappedObjectIsSkipped(): void
    {
        $resolved = [];
        $resolver = $this->makeRelationResolver($resolved);

        $result = $resolver->resolveForCoreElement(
            $this->makeRelationColumn(),
            $this->makeRowObject([new ObjectMetadata('supplier'), new ElementMetadata('supplier')])
        );

        self::assertSame([], $resolved);
        self::assertSame([], $result->getValue());
    }

    private function makeRelationColumn(): Column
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

    private function makeRelatedObject(string $label): Concrete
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
    private function makeObjectMetadata(string $label): ObjectMetadata
    {
        return $this->makeEmpty(ObjectMetadata::class, ['getObject' => $this->makeRelatedObject($label)]);
    }

    private function makeElementMetadata(string $label): ElementMetadata
    {
        return $this->makeEmpty(ElementMetadata::class, ['getElement' => $this->makeRelatedObject($label)]);
    }

    private function makeRowObject(mixed $supplier): Concrete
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
    private function makeRelationResolver(
        array &$resolvedLabels,
        ?SecurityServiceInterface $securityService = null,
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
            new AdvancedColumnSourceFieldContext(),
            $securityService ?? $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->makeEmpty(UserInterface::class),
            ]),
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

    public function testRelationTargetWithoutViewPermissionIsNotResolved(): void
    {
        $resolved = [];
        $resolver = $this->makeRelationResolver(
            $resolved,
            $this->securityDenying($this->makeEmpty(UserInterface::class), ['hidden'])
        );

        $result = $resolver->resolveForCoreElement(
            $this->makeRelationColumn(),
            $this->makeRowObject($this->makeRelatedObject('hidden'))
        );

        self::assertSame([], $resolved);
        self::assertSame([], $result->getValue());
    }

    public function testMixedToManyRelationOnlyResolvesViewableTargets(): void
    {
        $resolved = [];
        $resolver = $this->makeRelationResolver(
            $resolved,
            $this->securityDenying($this->makeEmpty(UserInterface::class), ['hidden'])
        );

        $result = $resolver->resolveForCoreElement(
            $this->makeRelationColumn(),
            $this->makeRowObject([$this->makeRelatedObject('visible'), $this->makeRelatedObject('hidden')])
        );

        $values = $result->getValue();
        self::assertCount(1, $values);
        self::assertSame('visible', $values[0]->getValue());
        self::assertSame('supplier', $values[0]->getRelation());
        self::assertSame(['visible'], $resolved);
    }

    /**
     * 2026.4 unwraps advanced many-to-many metadata wrappers; the unwrapped targets are checked like plain ones.
     */
    public function testAdvancedManyToManyRelationOnlyResolvesViewableWrappedTargets(): void
    {
        $resolved = [];
        $resolver = $this->makeRelationResolver(
            $resolved,
            $this->securityDenying($this->makeEmpty(UserInterface::class), ['hidden'])
        );

        $result = $resolver->resolveForCoreElement(
            $this->makeRelationColumn(),
            $this->makeRowObject([$this->makeObjectMetadata('visible'), $this->makeElementMetadata('hidden')])
        );

        $values = $result->getValue();
        self::assertCount(1, $values);
        self::assertSame('visible', $values[0]->getValue());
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
        $resolver = $this->makeRelationResolver($resolved, $security);

        $result = $resolver->resolveForExport(
            $this->makeRelationColumn(),
            $this->makeRowObject($this->makeRelatedObject('hidden')),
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
        $resolver = $this->makeRelationResolver($resolved, $security);

        $result = $resolver->resolveForCoreElement(
            $this->makeRelationColumn(),
            $this->makeRowObject($this->makeRelatedObject('any'))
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
        $resolver = $this->makeRelationResolver($resolved, $security);
        $row = $this->makeRowObject($this->makeRelatedObject('a'));

        $resolver->resolveForExport($this->makeRelationColumn(), $row, $exportUser);
        $checked = [];
        $resolver->resolveForCoreElement($this->makeRelationColumn(), $row);

        self::assertCount(1, $checked);
        self::assertSame($currentUser, $checked[0]);
    }
}
