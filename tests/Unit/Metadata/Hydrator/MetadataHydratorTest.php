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

    private function createPredefined(bool $isWriteable): Predefined
    {
        $dao = $this->createMock(Predefined\Dao::class);
        $dao->method('isWriteable')->willReturn($isWriteable);

        $predefined = new Predefined();
        // the location aware daos are no AbstractDao, so setDao() does not take them
        (new ReflectionProperty($predefined, 'dao'))->setValue($predefined, $dao);
        $predefined->setId('vendor-definition');
        $predefined->setName('vendor_definition');
        $predefined->setType('input');

        return $predefined;
    }

    private function createHydrator(): MetadataHydrator
    {
        return new MetadataHydrator(
            $this->createMock(DataResolverServiceInterface::class),
            $this->createMock(ReferenceResolverInterface::class)
        );
    }
}
