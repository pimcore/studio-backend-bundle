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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Property\Repository;

use Carbon\Carbon;
use Codeception\Test\Unit;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Property\Predefined\PredefinedResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\FilterMapperServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Listing\Service\ListingFilterInterface;
use Pimcore\Bundle\StudioBackendBundle\Property\Repository\PropertyRepository;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Property;

/**
 * @internal
 */
final class PropertyRepositoryTest extends Unit
{
    private const string KEY = 'release';

    private const string DATE = '2026-05-01T10:00:00+00:00';

    private const int TIMESTAMP = 1777629600;

    /**
     * @dataProvider readableDateProvider
     *
     * @throws Exception
     */
    public function testReadableDateDataIsStoredAsDate(mixed $data): void
    {
        $property = $this->update(['type' => 'date', 'data' => $data]);

        $this->assertInstanceOf(DateTimeInterface::class, $property->getData());
        $this->assertSame(self::TIMESTAMP, $property->getData()->getTimestamp());
    }

    public static function readableDateProvider(): array
    {
        return [
            'ISO text as the API returns it' => [self::DATE],
            'ISO text with another offset' => ['2026-05-01T12:00:00+02:00'],
            'timestamp' => [self::TIMESTAMP],
            'timestamp as text' => [(string) self::TIMESTAMP],
            'timestamp as float' => [(float) self::TIMESTAMP],
        ];
    }

    /**
     * @throws Exception
     */
    public function testDateObjectIsKept(): void
    {
        foreach ([new Carbon(self::DATE), new DateTimeImmutable(self::DATE)] as $date) {
            $this->assertSame($date, $this->update(['type' => 'date', 'data' => $date])->getData());
        }
    }

    /**
     * @throws Exception
     */
    public function testEmptyOrMissingDateDataStaysEmpty(): void
    {
        $this->assertNull($this->update(['type' => 'date', 'data' => null])->getData());
        $this->assertNull($this->update(['type' => 'date', 'data' => ''])->getData());
        $this->assertNull($this->update(['type' => 'date'])->getData());
    }

    /**
     * Studio reports a cleared date field as the timestamp 0.
     *
     * @dataProvider zeroTimestampProvider
     *
     * @throws Exception
     */
    public function testZeroTimestampStoresNoDate(mixed $data): void
    {
        $this->assertNull($this->update(['type' => 'date', 'data' => $data])->getData());
    }

    public static function zeroTimestampProvider(): array
    {
        return [
            'number' => [0],
            'text' => ['0'],
            'float' => [0.0],
        ];
    }

    /**
     * @dataProvider unreadableDateProvider
     *
     * @throws Exception
     */
    public function testUnreadableDateDataIsRefused(mixed $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->update(['type' => 'date', 'data' => $data], false);
    }

    public static function unreadableDateProvider(): array
    {
        return [
            'text' => ['not a date'],
            'blank text' => ['   '],
            'impossible date' => ['2026-13-45'],
            'array' => [['date' => self::DATE]],
            'empty array' => [[]],
            'true' => [true],
            'false' => [false],
        ];
    }

    /**
     * The storage column matches type names loosely, so only the exact spelling may pass.
     *
     * @dataProvider malformedTypeProvider
     *
     * @throws Exception
     */
    public function testMalformedTypeNameIsRefused(string $type): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->update(['type' => $type, 'data' => 'some text'], false);
    }

    public static function malformedTypeProvider(): array
    {
        return [
            'upper case' => ['Date'],
            'trailing space' => ['date '],
            'leading space' => [' date'],
            'trailing newline' => ["date\n"],
            'accent' => ["d\u{00e1}te"],
        ];
    }

    /**
     * @throws Exception
     */
    public function testOtherTypesKeepTheirData(): void
    {
        $this->assertSame(self::DATE, $this->update(['type' => 'text', 'data' => self::DATE])->getData());
        $this->assertSame('a', $this->update(['type' => 'select', 'data' => 'a'])->getData());
        $this->assertTrue($this->update(['type' => 'bool', 'data' => true])->getData());
        // an empty type name cannot turn into another type, so it is passed on as before
        $this->assertSame('a', $this->update(['type' => '', 'data' => 'a'])->getData());
    }

    /**
     * @throws Exception
     */
    private function update(array $propertyData, bool $expectStored = true): ?Property
    {
        $stored = null;
        $element = $this->makeEmpty(Page::class, [
            'setProperties' => function (?array $properties) use (&$stored, &$element): Page {
                $stored = $properties;

                return $element;
            },
        ]);

        $repository = new PropertyRepository(
            $this->makeEmpty(FilterMapperServiceInterface::class),
            $this->makeEmpty(PredefinedResolverInterface::class),
            $this->makeEmpty(ListingFilterInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class)
        );

        try {
            $repository->updateElementProperties(
                $element,
                ['properties' => [$propertyData + ['key' => self::KEY, 'inheritable' => false]]]
            );
        } finally {
            if (!$expectStored) {
                $this->assertNull($stored, 'a refused value must not reach the element');
            }
        }

        return $stored[self::KEY];
    }
}
