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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Data\Adapter\DateAdapter;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class DateAdapterTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testDenormalizeAcceptsNumericTimestamps(): void
    {
        $this->assertSame(1700000000.0, $this->denormalize(1700000000));
        $this->assertSame(1700000000.5, $this->denormalize(1700000000.5));
        $this->assertSame(1700000000.0, $this->denormalize('1700000000'));
    }

    /**
     * @throws Exception
     */
    public function testDenormalizeTreatsMissingAndEmptyValuesAsNull(): void
    {
        $this->assertNull($this->denormalize(null));
        $this->assertNull($this->denormalize(''));
        $this->assertNull((new DateAdapter())->denormalize([], $this->makeEmpty(UserInterface::class)));
    }

    /**
     * @throws Exception
     */
    public function testDenormalizeRejectsValuesThatAreNoTimestamps(): void
    {
        foreach (['tomorrow', '2026-12-01', true, ['1700000000']] as $value) {
            try {
                $this->denormalize($value);
                $this->fail('Expected an InvalidArgumentException for ' . json_encode($value));
            } catch (InvalidArgumentException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        }
    }

    /**
     * An empty value read as 0 was written back as 01/01/1970 by the next save of the asset.
     */
    public function testNormalizeReadsMissingAndEmptyValuesAsNull(): void
    {
        $this->assertNull($this->normalize(null));
        $this->assertNull($this->normalize(''));
    }

    public function testNormalizeKeepsTimestampsIncludingZero(): void
    {
        $this->assertSame(0, $this->normalize(0));
        $this->assertSame(0, $this->normalize('0'));
        $this->assertSame(1700000000, $this->normalize(1700000000));
        $this->assertSame(1700000000, $this->normalize('1700000000'));
    }

    /**
     * @throws Exception
     */
    private function denormalize(mixed $value): ?float
    {
        return (new DateAdapter())->denormalize(['data' => $value], $this->makeEmpty(UserInterface::class));
    }

    private function normalize(mixed $value): ?int
    {
        return (new DateAdapter())->normalize($value, 'date');
    }
}
