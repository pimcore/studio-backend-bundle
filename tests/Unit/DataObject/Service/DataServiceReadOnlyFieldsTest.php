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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
final class DataServiceReadOnlyFieldsTest extends Unit
{
    /**
     * Read-only (noteditable) fields are ignored on write, editable fields in the same payload are still saved.
     */
    public function testNoteditableFieldIsIgnoredOnUpdate(): void
    {
        $editable = new Input();
        $editable->setName('title');
        $readOnly = new Input();
        $readOnly->setName('status');
        $readOnly->setNoteditable(true);

        $class = new ClassDefinition();
        $class->setName('Product');
        $class->setFieldDefinitions(['title' => $editable, 'status' => $readOnly]);

        $element = $this->createMock(Concrete::class);
        $element->method('getClass')->willReturn($class);
        $written = [];
        $element->method('setValue')->willReturnCallback(
            static function (string $key, mixed $value) use (&$written, $element) {
                $written[$key] = $value;

                return $element;
            }
        );

        $adapter = $this->createMock(SetterDataInterface::class);
        $adapter->method('getDataForSetter')->willReturnCallback(
            static fn ($el, $fd, string $key, array $data) => $data[$key]
        );
        $adapterService = $this->createMock(DataAdapterServiceInterface::class);
        $adapterService->method('tryDataAdapter')->willReturn($adapter);

        $service = new DataService(
            $this->createMock(ClassDefinitionResolverInterface::class),
            $adapterService,
            $this->createMock(InheritanceServiceInterface::class),
            $this->createMock(WorkflowDetailsServiceInterface::class),
            $this->createMock(SecurityServiceInterface::class),
            $this->createMock(LabelLanguageResolverInterface::class),
            $this->createMock(TranslatorInterface::class)
        );

        $service->updateEditableData(
            $element,
            ['title' => 'New title', 'status' => 'approved'],
            $this->createMock(UserInterface::class)
        );

        $this->assertSame(['title' => 'New title'], $written);
    }
}
