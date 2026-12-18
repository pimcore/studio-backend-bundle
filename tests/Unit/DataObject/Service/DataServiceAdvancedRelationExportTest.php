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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\User;

final class DataServiceAdvancedRelationExportTest extends Unit
{
    private DataService $service;

    protected function setUp(): void
    {
        $adapters = $this->createMock(DataAdapterServiceInterface::class);
        $adapters->method('tryDataAdapter')->willReturn(null);
        $this->service = new DataService(
            $this->createMock(ClassDefinitionResolverInterface::class),
            $adapters,
            $this->createMock(InheritanceServiceInterface::class),
            $this->createMock(WorkflowDetailsServiceInterface::class),
        );
    }

    private function element(int $id, string $path, bool $viewable): Concrete
    {
        $element = $this->createMock(Concrete::class);
        $element->method('getId')->willReturn($id);
        $element->method('getRealFullPath')->willReturn($path);
        $element->method('isAllowed')->willReturn($viewable);

        return $element;
    }

    private function objectMetadata(Concrete $element): ObjectMetadata
    {
        // the core class reloads the element by id; hand out the prepared one instead
        return new class($element) extends ObjectMetadata {
            public function __construct(private readonly Concrete $target)
            {
                parent::__construct('f', []);
            }

            public function getElement(): Concrete
            {
                return $this->target;
            }

            public function getObject(): Concrete
            {
                return $this->target;
            }
        };
    }

    private function elementMetadata(Concrete $element): ElementMetadata
    {
        return new class($element) extends ElementMetadata {
            public function __construct(private readonly Concrete $target)
            {
                parent::__construct('f', []);
            }

            public function getElement(): Concrete
            {
                return $this->target;
            }
        };
    }

    public function testAdvancedManyToManyObjectRelationRedactsHiddenTargets(): void
    {
        $visible = $this->element(11, '/catalog/ok', true);
        $hidden = $this->element(12, '/restricted/secret', false);
        $data = [
            $this->objectMetadata($visible),
            $this->objectMetadata($hidden),
        ];

        $result = $this->service->getExportFieldValue(
            $this->createMock(Concrete::class),
            (new AdvancedManyToManyObjectRelation())->setName('f'),
            'f',
            new FieldContextData(legacyParameters: ['injectedData' => $data], user: new User())
        );

        $this->assertStringNotContainsString('/restricted/secret', $result);
        $this->assertSame('/catalog/ok,12', $result);
    }

    public function testAdvancedManyToManyRelationRedactsHiddenTargets(): void
    {
        $visible = $this->element(11, '/catalog/ok', true);
        $hidden = $this->element(12, '/restricted/secret', false);
        $data = [
            $this->elementMetadata($visible),
            $this->elementMetadata($hidden),
        ];

        $result = $this->service->getExportFieldValue(
            $this->createMock(Concrete::class),
            (new AdvancedManyToManyRelation())->setName('f'),
            'f',
            new FieldContextData(legacyParameters: ['injectedData' => $data], user: new User())
        );

        $this->assertStringNotContainsString('/restricted/secret', $result);
        $this->assertSame('object:/catalog/ok,object:12', $result);
    }
}
