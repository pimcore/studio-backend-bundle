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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataInheritanceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DetailDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Callers without a Studio session (e.g. the portal) pass the user explicitly; the services hand it to the adapters.
 *
 * @internal
 */
final class DataServiceExplicitUserTest extends Unit
{
    public function testAC2GetDetailValuePassesTheExplicitUserToTheAdapter(): void
    {
        $adapter = $this->createSpyAdapter();
        $user = $this->makeEmpty(UserInterface::class);

        $result = $this->createService($adapter)
            ->getDetailValue($this->createObject(), 'value', new Input(), null, $user);

        $this->assertSame('detail', $result);
        $this->assertInstanceOf(FieldContextData::class, $adapter->contexts[0]);
        $this->assertSame($user, $adapter->contexts[0]->getUser());
    }

    public function testAC2GetDetailValueKeepsTheContextAndAddsTheExplicitUser(): void
    {
        $adapter = $this->createSpyAdapter();
        $user = $this->makeEmpty(UserInterface::class);
        $context = new FieldContextData(language: 'de', resolveInheritedValue: true, historicalVersion: true);

        $this->createService($adapter)->getDetailValue($this->createObject(), 'value', new Input(), $context, $user);

        $passed = $adapter->contexts[0];
        $this->assertSame($user, $passed->getUser());
        $this->assertSame('de', $passed->getLanguage());
        $this->assertTrue($passed->shouldResolveInheritedValue());
        $this->assertTrue($passed->isHistoricalVersion());
    }

    public function testAC2UpdateEditableDataPassesTheExplicitUserToTheAdapter(): void
    {
        $adapter = $this->createSpyAdapter();
        $user = $this->makeEmpty(UserInterface::class);
        $class = (new ClassDefinition())->setId('test')->addFieldDefinition('name', (new Input())->setName('name'));
        $element = $this->makeEmpty(Concrete::class, ['getId' => 1, 'getClass' => $class]);

        $this->createService($adapter)->updateEditableData($element, ['name' => 'value'], $user);

        $this->assertSame([$user], $adapter->setterUsers);
    }

    public function testAC2GetInheritanceDataPassesTheExplicitUserToTheAdapter(): void
    {
        $adapter = $this->createSpyAdapter();
        $user = $this->makeEmpty(UserInterface::class);
        $object = $this->createObject($this->createObject());

        $this->createInheritanceService($adapter)->getInheritanceData($object, ['name' => new Input()], true, $user);

        $this->assertCount(1, $adapter->inheritanceContexts);
        $this->assertSame($user, $adapter->inheritanceContexts[0]?->getUser());
        $this->assertTrue($adapter->inheritanceContexts[0]?->shouldResolveInheritedValue());
    }

    public function testAC3GetDetailValueWithoutUserPassesTheContextUnchanged(): void
    {
        $adapter = $this->createSpyAdapter();
        $context = new FieldContextData(language: 'de');

        $this->createService($adapter)->getDetailValue($this->createObject(), 'value', new Input());
        $this->createService($adapter)->getDetailValue($this->createObject(), 'value', new Input(), $context);

        $this->assertNull($adapter->contexts[0]);
        $this->assertSame($context, $adapter->contexts[1]);
    }

    public function testAC3GetInheritanceDataWithoutUserLeavesTheUserToTheAdapter(): void
    {
        $adapter = $this->createSpyAdapter();
        $object = $this->createObject($this->createObject());

        $this->createInheritanceService($adapter)->getInheritanceData($object, ['name' => new Input()], true);

        $this->assertCount(1, $adapter->inheritanceContexts);
        $this->assertNull($adapter->inheritanceContexts[0]?->getUser());
    }

    /**
     * @return SetterDataInterface&DetailDataInterface&DataInheritanceInterface&object{
     *     contexts: array<int, FieldContextData|null>,
     *     inheritanceContexts: array<int, FieldContextData|null>,
     *     setterUsers: array<int, UserInterface>
     * }
     */
    private function createSpyAdapter(): SetterDataInterface
    {
        return new class() implements SetterDataInterface, DetailDataInterface, DataInheritanceInterface {
            /** @var array<int, FieldContextData|null> */
            public array $contexts = [];

            /** @var array<int, FieldContextData|null> */
            public array $inheritanceContexts = [];

            /** @var array<int, UserInterface> */
            public array $setterUsers = [];

            public function getDataForSetter(
                Concrete $element,
                Data $fieldDefinition,
                string $key,
                array $data,
                UserInterface $user,
                ?FieldContextData $contextData = null,
                bool $isPatch = false
            ): mixed {
                $this->setterUsers[] = $user;

                return $data[$key];
            }

            public function getDetailData(
                Concrete $object,
                mixed $value,
                Data $fieldDefinition,
                ?FieldContextData $contextData = null,
            ): string {
                $this->contexts[] = $contextData;

                return 'detail';
            }

            public function getFieldInheritance(
                Concrete $object,
                Data $fieldDefinition,
                string $key,
                ?FieldContextData $contextData = null
            ): array {
                $this->inheritanceContexts[] = $contextData;

                return [];
            }
        };
    }

    private function createService(SetterDataInterface $adapter): DataService
    {
        return new DataService(
            $this->makeEmpty(ClassDefinitionResolverInterface::class),
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $adapter]),
            $this->makeEmpty(InheritanceServiceInterface::class),
            $this->makeEmpty(WorkflowDetailsServiceInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(LabelLanguageResolverInterface::class),
            $this->makeEmpty(TranslatorInterface::class),
        );
    }

    private function createInheritanceService(SetterDataInterface $adapter): InheritanceService
    {
        return new InheritanceService(
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $adapter]),
            $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'useInheritedValues' => static fn (bool $inherit, callable $function): mixed => $function(),
            ]),
        );
    }

    private function createObject(?Concrete $parent = null): Concrete
    {
        return $this->makeEmpty(Concrete::class, [
            'getId' => $parent ? 2 : 1,
            'getParent' => $parent,
            'getClassId' => 'product',
        ]);
    }
}
