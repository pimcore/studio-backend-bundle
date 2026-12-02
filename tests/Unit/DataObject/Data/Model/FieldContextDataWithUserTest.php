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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Data\Model;

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\QualifiedValue;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Model\DataObject\Classificationstore;
use Pimcore\Model\UserInterface;

/**
 * withUser() swaps the user and carries every other field of the context, the classification store
 * entry upstream added included.
 *
 * @internal
 */
final class FieldContextDataWithUserTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testAC2WithUserKeepsTheClassificationStoreValueAndTheHistoricalVersion(): void
    {
        $store = $this->makeEmpty(Classificationstore::class, [
            'getLocalizedKeyValue' => Expected::never(),
        ]);
        $oldUser = $this->makeEmpty(UserInterface::class);
        $newUser = $this->makeEmpty(UserInterface::class);
        $context = new FieldContextData(
            $store,
            'de',
            10,
            100,
            ['legacy' => true],
            resolveInheritedValue: true,
            containerFieldName: 'attributes',
            historicalVersion: true,
            user: $oldUser,
            classificationStoreValue: new QualifiedValue('entry-value', 'metric'),
        );

        $copy = $context->withUser($newUser);

        $this->assertNotSame($context, $copy);
        $this->assertSame($newUser, $copy->getUser());
        $this->assertSame($oldUser, $context->getUser());
        $this->assertSame('entry-value', $copy->getFieldValueFromContextObject('attributes'));
        $this->assertTrue($copy->isHistoricalVersion());
        $this->assertTrue($copy->shouldResolveInheritedValue());
        $this->assertSame($store, $copy->getContextObject());
        $this->assertSame('de', $copy->getLanguage());
        $this->assertSame(10, $copy->getClassificationStoreGroupId());
        $this->assertSame(100, $copy->getClassificationStoreKeyId());
        $this->assertSame(['legacy' => true], $copy->getLegacyParameters());
        $this->assertFalse($copy->isContainerContextUnresolved());
    }

    /**
     * @throws Exception
     */
    public function testAC2WithUserOfAContextWithoutAnEntryStillReadsTheSlot(): void
    {
        $store = $this->makeEmpty(Classificationstore::class, [
            'getLocalizedKeyValue' => Expected::once('slot-value'),
        ]);
        $context = new FieldContextData($store, 'en', 10, 100);

        $copy = $context->withUser($this->makeEmpty(UserInterface::class));

        $this->assertSame('slot-value', $copy->getFieldValueFromContextObject('attributes'));
        $this->assertFalse($copy->isHistoricalVersion());
    }
}
