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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Metadata\Data\Adapter;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\RelatedElementData;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Data\Adapter\ManyToOneRelationAdapter;
use Pimcore\Model\Asset\Image;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use function sprintf;

/**
 * @internal
 */
final class ManyToOneRelationAdapterTest extends Unit
{
    private const string FIELD = 'car';

    private const int ID = 13;

    private const int MISSING_ID = 999999;

    /**
     * Writing such a value used to answer success and drop the stored relation.
     *
     * @dataProvider unstorableValues
     *
     * @throws Exception
     */
    public function testDenormalizeRefusesAValueThatCannotBeStored(string $metadataType, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(
            'The value %s of metadata "%s" cannot be stored',
            json_encode($value),
            self::FIELD
        ));

        $this->denormalize($metadataType, $value);
    }

    public static function unstorableValues(): array
    {
        return [
            'target does not exist' => ['object', ['id' => self::MISSING_ID, 'type' => 'object']],
            'list instead of one value' => ['object', [['id' => self::ID, 'type' => 'object']]],
            'bare id' => ['object', self::ID],
            'no type' => ['object', ['id' => self::ID]],
            'no id' => ['object', ['type' => 'object']],
            'empty id' => ['object', ['id' => null, 'type' => 'object']],
            'id that is no number' => ['object', ['id' => 'abc', 'type' => 'object']],
            'type that is no string' => ['object', ['id' => self::ID, 'type' => 5]],
            'asset for an object field' => ['object', ['id' => self::ID, 'type' => 'asset']],
            'object for an asset field' => ['asset', ['id' => self::ID, 'type' => 'object']],
            'unknown type' => ['object', ['id' => self::ID, 'type' => 'foo']],
            'other subtype than the target has' => ['asset', ['id' => self::ID, 'type' => 'video']],
        ];
    }

    /**
     * PHP casts such a string to PHP_INT_MAX, so it would link the element with that id.
     *
     * @throws Exception
     */
    public function testDenormalizeRefusesAnIdBeyondTheIntegerRange(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->denormalize('object', ['id' => PHP_INT_MAX . '0', 'type' => 'object'], existingId: PHP_INT_MAX);
    }

    /**
     * @dataProvider storableValues
     *
     * @throws Exception
     */
    public function testDenormalizeReturnsTheTarget(string $metadataType, array $value): void
    {
        $this->assertSame(self::ID, $this->denormalize($metadataType, $value)?->getId());
    }

    public static function storableValues(): array
    {
        return [
            'object' => ['object', ['id' => self::ID, 'type' => 'object']],
            'data-object' => ['object', ['id' => self::ID, 'type' => 'data-object']],
            'numeric string id' => ['object', ['id' => '13', 'type' => 'object']],
            'asset' => ['asset', ['id' => self::ID, 'type' => 'asset']],
            'document' => ['document', ['id' => self::ID, 'type' => 'document']],
            // The default value of a predefined metadata definition carries the subtype of the target.
            'asset subtype' => ['asset', ['id' => self::ID, 'type' => 'image']],
            'document subtype' => ['document', ['id' => self::ID, 'type' => 'page']],
        ];
    }

    /**
     * Refusing or accepting by the subtype of the target would tell it to a user who may not view the target.
     *
     * @dataProvider subtypesTheTargetDoesNotHave
     *
     * @throws Exception
     */
    public function testDenormalizeDoesNotCompareTheSubtypeWithoutViewAccess(string $metadataType, string $type): void
    {
        $target = $this->denormalize($metadataType, ['id' => self::ID, 'type' => $type], hasViewAccess: false);

        $this->assertSame(self::ID, $target?->getId());
    }

    /**
     * @dataProvider subtypesTheTargetDoesNotHave
     *
     * @throws Exception
     */
    public function testDenormalizeComparesTheSubtypeWithViewAccess(string $metadataType, string $type): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->denormalize($metadataType, ['id' => self::ID, 'type' => $type]);
    }

    public static function subtypesTheTargetDoesNotHave(): array
    {
        return [
            'video for an image' => ['asset', 'video'],
            'asset subtype document for an image' => ['asset', 'document'],
            'snippet for a page' => ['document', 'snippet'],
            'variant for an object' => ['object', 'variant'],
        ];
    }

    /**
     * @dataProvider typesOfOtherElements
     *
     * @throws Exception
     */
    public function testDenormalizeRefusesAnotherElementTypeWithoutViewAccess(string $metadataType, string $type): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->denormalize($metadataType, ['id' => self::ID, 'type' => $type], hasViewAccess: false);
    }

    public static function typesOfOtherElements(): array
    {
        return [
            'object for an asset field' => ['asset', 'object'],
            'data-object for an asset field' => ['asset', 'data-object'],
            'asset for a document field' => ['document', 'asset'],
            'object for a document field' => ['document', 'object'],
            'asset for an object field' => ['object', 'asset'],
            'document for an object field' => ['object', 'document'],
        ];
    }

    /**
     * @dataProvider clearingValues
     *
     * @throws Exception
     */
    public function testDenormalizeClearsTheRelationForAnEmptyValue(mixed $value): void
    {
        $this->assertNull($this->denormalize('object', $value));
    }

    public static function clearingValues(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'empty array' => [[]],
        ];
    }

    /**
     * GHSA-pg5f-74vr-w237: a metadata relation can be pointed at any element id, so nothing but the
     * id and type is returned for a target the user may not view.
     *
     * @throws Exception
     */
    public function testNormalizeWithholdsTargetDataWithoutViewAccess(): void
    {
        $data = $this->normalize(hasViewAccess: false);

        $this->assertSame(6, $data['id']);
        $this->assertSame('document', $data['type']);
        $this->assertSame('', $data['fullPath']);
        $this->assertSame('', $data['subtype']);
        $this->assertNull($data['isPublished']);
        $this->assertFalse($data['hasViewAccess']);
    }

    /**
     * @throws Exception
     */
    public function testNormalizeReturnsTargetDataWithViewAccess(): void
    {
        $data = $this->normalize(hasViewAccess: true);

        $this->assertSame('/secret-docs/board', $data['fullPath']);
        $this->assertSame('page', $data['subtype']);
        $this->assertFalse($data['isPublished']);
        $this->assertTrue($data['hasViewAccess']);
    }

    /**
     * @throws Exception
     */
    public function testNormalizeIgnoresValuesThatAreNoElements(): void
    {
        $adapter = new ManyToOneRelationAdapter(
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(ElementDataServiceInterface::class)
        );

        $this->assertNull($adapter->normalize('not an element', 'document'));
    }

    /**
     * Only one id exists (13 unless given), once per element type.
     *
     * @throws Exception
     */
    private function denormalize(
        string $metadataType,
        mixed $value,
        bool $hasViewAccess = true,
        int $existingId = self::ID
    ): ?ElementInterface {
        $target = ['getId' => $existingId, 'isAllowed' => $hasViewAccess];
        $elements = [
            'asset' => $this->makeEmpty(Image::class, $target + ['getType' => 'image']),
            'document' => $this->makeEmpty(Page::class, $target + ['getType' => 'page']),
            'object' => $this->makeEmpty(Concrete::class, $target + ['getType' => 'object']),
        ];
        $adapter = new ManyToOneRelationAdapter(
            $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => static fn (string $type, int|string $id) =>
                    (int)$id === $existingId ? $elements[$type] ?? null : null,
            ]),
            $this->makeEmpty(ElementDataServiceInterface::class)
        );

        return $adapter->denormalize(
            ['name' => self::FIELD, 'type' => $metadataType, 'data' => $value],
            new User()
        );
    }

    /**
     * @throws Exception
     */
    private function normalize(bool $hasViewAccess): array
    {
        $document = $this->makeEmpty(Page::class, [
            'getId' => 6,
            'isPublished' => false,
            'getRealFullPath' => '/secret-docs/board',
            'getType' => 'page',
        ]);

        $adapter = new ManyToOneRelationAdapter(
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(ElementDataServiceInterface::class, [
                'getRelatedElementData' => new RelatedElementData(
                    6,
                    'document',
                    'page',
                    '/secret-docs/board',
                    false,
                    $hasViewAccess
                ),
            ])
        );

        return $adapter->normalize($document, 'document');
    }
}
