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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Metadata\Hydrator;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Hydrator\MetadataHydrator;
use Pimcore\Bundle\StudioBackendBundle\Metadata\Service\DataResolverServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Resolver\Element\ReferenceResolverInterface;
use Pimcore\Model\Metadata\Predefined;
use ReflectionProperty;

/**
 * @internal
 */
final class MetadataHydratorTest extends Unit
{
    public function testADefinitionWithoutDatesIsHydrated(): void
    {
        // a definition from the symfony config carries no creation or modification date
        $predefined = $this->createPredefined(false);

        $metadata = $this->createHydrator()->hydratePredefined($predefined);

        $this->assertSame('vendor-definition', $metadata->getId());
        $this->assertNull($metadata->getCreationDate());
        $this->assertNull($metadata->getModificationDate());
        $this->assertFalse($metadata->isWriteable());
    }

    public function testTheDatesOfADefinitionAreKept(): void
    {
        $predefined = $this->createPredefined(true);
        $predefined->setCreationDate(1634025600);
        $predefined->setModificationDate(1634025700);

        $metadata = $this->createHydrator()->hydratePredefined($predefined);

        $this->assertSame(1634025600, $metadata->getCreationDate());
        $this->assertSame(1634025700, $metadata->getModificationDate());
        $this->assertTrue($metadata->isWriteable());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function elementTypeProvider(): iterable
    {
        yield 'asset' => ['asset'];
        yield 'document' => ['document'];
        yield 'object' => ['object'];
    }

    /**
     * @dataProvider elementTypeProvider
     */
    public function testADeletedDefaultElementIsAnEmptyDefault(string $type): void
    {
        $predefined = $this->createPredefined(true, $type, '430');
        $referenceResolver = $this->createMock(ReferenceResolverInterface::class);
        $referenceResolver->expects($this->once())
            ->method('resolveData')
            ->with($type, 430)
            ->willThrowException(new NotFoundException($type, 430));

        $metadata = $this->createHydrator($referenceResolver)->hydratePredefined($predefined);

        $this->assertNull($metadata->getData());
        $this->assertSame($type, $metadata->getType());
    }

    /**
     * @dataProvider elementTypeProvider
     */
    public function testAnExistingDefaultElementIsResolved(string $type): void
    {
        $predefined = $this->createPredefined(true, $type, '430');
        $referenceResolver = $this->createMock(ReferenceResolverInterface::class);
        $referenceResolver->method('resolveData')
            ->with($type, 430)
            ->willReturn(['id' => 430, 'fullPath' => '/folder']);

        $metadata = $this->createHydrator($referenceResolver)->hydratePredefined($predefined);

        $this->assertSame(['id' => 430, 'fullPath' => '/folder'], $metadata->getData());
    }

    public function testAnEmptyElementDefaultIsNotResolved(): void
    {
        $predefined = $this->createPredefined(true, 'asset', null);
        $referenceResolver = $this->createMock(ReferenceResolverInterface::class);
        $referenceResolver->expects($this->never())->method('resolveData');

        $metadata = $this->createHydrator($referenceResolver)->hydratePredefined($predefined);

        $this->assertNull($metadata->getData());
    }

    private function createPredefined(bool $isWriteable, string $type = 'input', mixed $data = null): Predefined
    {
        $dao = $this->createMock(Predefined\Dao::class);
        $dao->method('isWriteable')->willReturn($isWriteable);

        $predefined = new Predefined();
        // the location aware daos are no AbstractDao, so setDao() does not take them
        (new ReflectionProperty($predefined, 'dao'))->setValue($predefined, $dao);
        $predefined->setId('vendor-definition');
        $predefined->setName('vendor_definition');
        $predefined->setType($type);
        $predefined->setData($data);

        return $predefined;
    }

    private function createHydrator(?ReferenceResolverInterface $referenceResolver = null): MetadataHydrator
    {
        return new MetadataHydrator(
            $this->createMock(DataResolverServiceInterface::class),
            $referenceResolver ?? $this->createMock(ReferenceResolverInterface::class)
        );
    }
}
