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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Data\Adapter;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\AdvancedManyToManyObjectRelationAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\AdvancedManyToManyRelationAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\HotspotImageAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ImageAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ImageGalleryAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ManyToManyObjectRelationAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ManyToManyRelationAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ManyToOneRelationAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\VideoAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\RelationDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\TargetRefusalService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\TargetRefusalServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\PatchServiceInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Image;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ImageGallery;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;
use function is_array;

/**
 * A target which was sent and cannot be stored used to be left out, which removed the stored value while the write
 * reported success.
 *
 * @internal
 */
final class UnstorableRelationTargetTest extends Unit
{
    private const int MISSING = 404;

    private const int FOLDER = 7;

    private const int EXISTING = 5;

    private const int OTHER_CLASS = 6;

    private const int NOT_AN_IMAGE = 8;

    private const string FIELD = 'field';

    private const string OBJECT = 'object';

    private const string ELEMENT = 'element';

    private const string MANY_TO_ONE = 'manyToOne';

    private const string MANY_TO_MANY = 'manyToMany';

    private const string MANY_TO_MANY_OBJECT = 'manyToManyObject';

    private const string ADVANCED = 'advanced';

    private const string ADVANCED_OBJECT = 'advancedObject';

    private const string IMAGE = 'image';

    private const string HOTSPOT = 'hotspot';

    private const string GALLERY = 'gallery';

    private const string VIDEO = 'video';

    private const array UNSTORABLE = [
        'many to one: missing target' => [self::MANY_TO_ONE, ['id' => self::MISSING, 'type' => self::OBJECT]],
        'many to one: no type' => [self::MANY_TO_ONE, ['id' => self::EXISTING]],
        'many to one: id is not a number' => [self::MANY_TO_ONE, ['id' => '5abc', 'type' => self::OBJECT]],
        'many to one: not an element reference' => [self::MANY_TO_ONE, 'abc'],
        'many to many: missing target' => [self::MANY_TO_MANY, [['id' => self::MISSING, 'type' => self::OBJECT]]],
        'many to many: one of two missing' => [self::MANY_TO_MANY, [
            ['id' => self::EXISTING, 'type' => self::OBJECT],
            ['id' => self::MISSING, 'type' => self::OBJECT],
        ]],
        'many to many: entry without id' => [self::MANY_TO_MANY, [['type' => self::OBJECT]]],
        'many to many object: missing target' => [self::MANY_TO_MANY_OBJECT, [['id' => self::MISSING]]],
        'many to many object: folder, resolves to no object' => [self::MANY_TO_MANY_OBJECT, [['id' => self::FOLDER]]],
        'advanced: missing target' => [self::ADVANCED, [
            [self::ELEMENT => ['id' => self::MISSING, 'type' => self::OBJECT]],
        ]],
        'advanced: row is not a row' => [self::ADVANCED, [self::EXISTING]],
        'advanced object: missing target' => [self::ADVANCED_OBJECT, [
            [self::ELEMENT => ['id' => self::MISSING, 'type' => self::OBJECT]],
        ]],
        'advanced object: class not allowed' => [self::ADVANCED_OBJECT, [
            [self::ELEMENT => ['id' => self::OTHER_CLASS, 'type' => self::OBJECT]],
        ]],
        'advanced object: not an object' => [self::ADVANCED_OBJECT, [
            [self::ELEMENT => ['id' => self::EXISTING, 'type' => 'asset']],
        ]],
        'image: missing asset' => [self::IMAGE, ['id' => self::MISSING]],
        'image: asset is not an image' => [self::IMAGE, ['id' => self::NOT_AN_IMAGE]],
        'image: not an element reference' => [self::IMAGE, 5],
        'hotspot image: missing asset' => [self::HOTSPOT, [self::IMAGE => ['id' => self::MISSING]]],
        'hotspot image: asset is not an image' => [self::HOTSPOT, [self::IMAGE => ['id' => self::NOT_AN_IMAGE]]],
        'hotspot image: negative id' => [self::HOTSPOT, [self::IMAGE => ['id' => -1]]],
        'hotspot image: not an element reference' => [self::HOTSPOT, 'abc'],
        'gallery: missing asset' => [self::GALLERY, [[self::IMAGE => ['id' => self::MISSING]]]],
        'gallery: not a list' => [self::GALLERY, 'abc'],
        'video: missing asset' => [self::VIDEO, ['type' => 'asset', 'data' => ['id' => self::MISSING]]],
        'video: not a video value' => [self::VIDEO, 'abc'],
    ];

    private const array WITHOUT_TARGET = [
        'many to one: null' => [self::MANY_TO_ONE, null],
        'many to one: empty list' => [self::MANY_TO_ONE, []],
        'many to one: empty reference' => [self::MANY_TO_ONE, ['id' => null, 'type' => null]],
        'many to many: empty list' => [self::MANY_TO_MANY, []],
        'many to many object: empty list' => [self::MANY_TO_MANY_OBJECT, []],
        'advanced: row without element' => [self::ADVANCED, [['data' => []]]],
        'advanced object: row without element id' => [self::ADVANCED_OBJECT, [[self::ELEMENT => ['id' => null]]]],
        'image: null' => [self::IMAGE, null],
        'image: empty reference' => [self::IMAGE, ['id' => null]],
        'hotspot image: no image' => [self::HOTSPOT, [
            self::IMAGE => null, 'hotspots' => [], 'marker' => [], 'crop' => [],
        ]],
        'gallery: null' => [self::GALLERY, null],
        'video: null' => [self::VIDEO, null],
        'video: asset type without video' => [self::VIDEO, ['type' => 'asset', 'data' => null]],
    ];

    /**
     * @dataProvider unstorableTargets
     *
     * @throws Exception
     */
    public function testUnstorableTargetIsRefusedNamingTheField(string $adapter, mixed $value): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('of field "field" cannot be stored');

        $this->set($adapter, $value, new TargetRefusalService());
    }

    /**
     * @throws Exception
     */
    public function testRefusalNamesTheIdOfTheTarget(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The target with ID 404 of field "field" cannot be stored');

        $this->set(self::MANY_TO_MANY, [['id' => self::MISSING, 'type' => self::OBJECT]], new TargetRefusalService());
    }

    /**
     * @dataProvider valuesWithoutTarget
     *
     * @throws Exception
     */
    public function testValueWithoutTargetIsNotRefused(string $adapter, mixed $value): void
    {
        $result = $this->set($adapter, $value, new TargetRefusalService());

        $this->assertEmpty($result);
    }

    /**
     * @dataProvider unstorableTargets
     *
     * @throws Exception
     */
    public function testNothingIsRefusedWithoutRefusal(string $adapter, mixed $value): void
    {
        $service = new TargetRefusalService();
        $completed = false;

        $service->runWithoutRefusal(function () use ($adapter, $value, $service, &$completed): void {
            $this->set($adapter, $value, $service);
            $completed = true;
        });

        $this->assertTrue($completed);
    }

    /**
     * @throws Exception
     */
    public function testOnlyTheUnstorableTargetIsLeftOutWithoutRefusal(): void
    {
        $service = new TargetRefusalService();
        $result = null;

        $service->runWithoutRefusal(function () use ($service, &$result): void {
            $result = $this->set(
                self::MANY_TO_MANY,
                [['id' => self::MISSING, 'type' => self::OBJECT], ['id' => self::EXISTING, 'type' => self::OBJECT]],
                $service
            );
        });

        $this->assertCount(1, $result);
        $this->assertSame(self::EXISTING, $result[0]->getId());
    }

    /**
     * @throws Exception
     */
    public function testRefusalIsBackAfterRunningWithoutIt(): void
    {
        $service = new TargetRefusalService();

        try {
            $service->runWithoutRefusal(static fn () => throw new Exception('lookup failed'));
        } catch (Exception) {
            // Expected: only the state of the service after the failed callback matters.
        }

        $this->expectException(ValidationException::class);
        $service->refuse(self::FIELD, ['id' => self::MISSING]);
    }

    /**
     * @throws Exception
     */
    public function testExistingTargetsAreStored(): void
    {
        $service = new TargetRefusalService();

        $this->assertInstanceOf(
            Concrete::class,
            $this->set(self::MANY_TO_ONE, ['id' => self::EXISTING, 'type' => 'data-object'], $service)
        );
        $this->assertCount(1, $this->set(self::MANY_TO_MANY, [['id' => '5', 'type' => self::OBJECT]], $service));
        $this->assertCount(1, $this->set(self::MANY_TO_MANY_OBJECT, [['id' => self::EXISTING]], $service));
        $this->assertCount(
            1,
            $this->set(
                self::ADVANCED_OBJECT,
                [[self::ELEMENT => ['id' => self::EXISTING, 'type' => 'data-object'], 'data' => []]],
                $service
            )
        );
        $this->assertInstanceOf(Image::class, $this->set(self::IMAGE, ['id' => self::EXISTING + 100], $service));

        $hotspot = $this->set(
            self::HOTSPOT,
            [self::IMAGE => ['id' => self::EXISTING + 100], 'hotspots' => [], 'marker' => [], 'crop' => []],
            $service
        );
        $this->assertInstanceOf(Image::class, $hotspot->getImage());
    }

    public static function unstorableTargets(): array
    {
        return self::UNSTORABLE;
    }

    public static function valuesWithoutTarget(): array
    {
        return self::WITHOUT_TARGET;
    }

    /**
     * @throws Exception
     */
    private function set(string $adapter, mixed $value, TargetRefusalServiceInterface $service): mixed
    {
        return $this->createAdapter($adapter, $value, $service)->getDataForSetter(
            $this->makeEmpty(Concrete::class),
            $this->createFieldDefinition($adapter),
            self::FIELD,
            [self::FIELD => $value],
            $this->makeEmpty(UserInterface::class)
        );
    }

    private function createFieldDefinition(string $adapter): Data
    {
        return match ($adapter) {
            self::ADVANCED => $this->makeEmpty(AdvancedManyToManyRelation::class, [
                'getName' => self::FIELD,
                'getColumnKeys' => [],
            ]),
            self::ADVANCED_OBJECT => $this->makeEmpty(AdvancedManyToManyObjectRelation::class, [
                'getName' => self::FIELD,
                'getColumnKeys' => [],
                'getAllowedClassId' => 'Car',
            ]),
            self::GALLERY => new ImageGallery(),
            default => $this->makeEmpty(Data::class, ['getName' => self::FIELD]),
        };
    }

    private function createAdapter(
        string $adapter,
        mixed $value,
        TargetRefusalServiceInterface $service
    ): SetterDataInterface {
        $car = $this->makeEmpty(Concrete::class, ['getClassName' => 'Car', 'getId' => self::EXISTING]);
        $truck = $this->makeEmpty(Concrete::class, ['getClassName' => 'Truck', 'getId' => self::OTHER_CLASS]);
        $objects = [self::EXISTING => $car, self::OTHER_CLASS => $truck];
        $image = $this->makeEmpty(Image::class);
        $assets = [self::EXISTING + 100 => $image, self::NOT_AN_IMAGE => $this->makeEmpty(Asset::class)];

        $elements = $this->makeEmpty(ServiceResolverInterface::class, [
            'getElementById' => static fn (string $type, int $id) => $type === 'asset'
                ? $assets[$id] ?? null
                : $objects[$id] ?? null,
        ]);
        $objectResolver = $this->makeEmpty(ConcreteObjectResolverInterface::class, [
            'getById' => static fn (int $id): ?Concrete => $objects[$id] ?? null,
        ]);
        $assetResolver = $this->makeEmpty(AssetResolverInterface::class, [
            'getById' => static fn (int $id) => $assets[$id] ?? null,
        ]);
        $relationData = $this->makeEmpty(RelationDataServiceInterface::class, [
            'getSetterData' => is_array($value) ? $value : null,
        ]);
        $hotspot = new HotspotImageAdapter(
            $this->makeEmpty(DataServiceInterface::class),
            $elements,
            $this->makeEmpty(ElementDataServiceInterface::class),
            $service
        );

        return match ($adapter) {
            self::MANY_TO_ONE => new ManyToOneRelationAdapter(
                $elements,
                $this->makeEmpty(ElementDataServiceInterface::class),
                $service
            ),
            self::MANY_TO_MANY => new ManyToManyRelationAdapter($relationData, $elements, $service),
            self::MANY_TO_MANY_OBJECT => new ManyToManyObjectRelationAdapter($relationData, $objectResolver, $service),
            self::ADVANCED => new AdvancedManyToManyRelationAdapter($relationData, $elements, $service),
            self::ADVANCED_OBJECT => new AdvancedManyToManyObjectRelationAdapter(
                $objectResolver,
                $relationData,
                $service
            ),
            self::IMAGE => new ImageAdapter(
                $assetResolver,
                $this->makeEmpty(DataServiceInterface::class),
                $this->makeEmpty(ElementDataServiceInterface::class),
                $service
            ),
            self::HOTSPOT => $hotspot,
            self::GALLERY => new ImageGalleryAdapter(
                $hotspot,
                $this->makeEmpty(PatchServiceInterface::class),
                $service
            ),
            self::VIDEO => new VideoAdapter(
                $assetResolver,
                $this->makeEmpty(DataServiceInterface::class),
                $this->makeEmpty(ElementDataServiceInterface::class),
                $service
            ),
        };
    }
}
