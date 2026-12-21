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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\BlockAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Block;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\BlockElement;
use Pimcore\Model\UserInterface;
use ReflectionMethod;

/**
 * @internal
 *
 * Read-only (noteditable) child fields inside blocks are ignored on write.
 */
final class BlockAdapterNoteditableTest extends Unit
{
    public function testBlockIgnoresNoteditableChildOfNewItem(): void
    {
        $result = $this->process([], 0);

        $this->assertArrayNotHasKey('locked', $result);
        $this->assertSame('written', $result['free']->getData());
    }

    public function testBlockKeepsStoredNoteditableChildOfExistingItem(): void
    {
        $stored = [0 => ['locked' => new BlockElement('locked', 'input', 'stored')]];

        $result = $this->process($stored, 0);

        $this->assertArrayHasKey('locked', $result);
        $this->assertSame('stored', $result['locked']->getData());
        $this->assertSame('written', $result['free']->getData());
    }

    private function process(array $storedBlocks, int $index): array
    {
        $adapter = new BlockAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, [
                'tryDataAdapter' => $this->makeEmpty(SetterDataInterface::class, ['getDataForSetter' => 'written']),
            ]),
            $this->makeEmpty(DataServiceInterface::class),
        );
        $blockDefinition = $this->makeEmpty(Block::class, [
            'getName' => 'blk',
            'getFieldDefinitions' => ['locked' => $this->field(true, 'locked'), 'free' => $this->field(false, 'free')],
        ]);
        $element = $this->makeEmpty(Concrete::class, ['get' => $storedBlocks, 'getClassId' => 'CL']);

        $method = new ReflectionMethod(BlockAdapter::class, 'processBlockElement');

        return $method->invoke(
            $adapter,
            $element,
            $this->makeEmpty(UserInterface::class),
            $blockDefinition,
            ['locked' => 'x', 'free' => 'y'],
            false,
            $index,
            null,
        );
    }

    private function field(bool $noteditable, string $name): Data
    {
        return $this->makeEmpty(Data::class, [
            'getFieldType' => 'input',
            'getFieldtype' => 'input',
            'getName' => $name,
            'getNoteditable' => $noteditable,
        ]);
    }
}
