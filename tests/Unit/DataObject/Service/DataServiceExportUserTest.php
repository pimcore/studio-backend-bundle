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
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\EncryptedFieldAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField as EncryptedFieldDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToOneRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\EncryptedField;
use Pimcore\Model\User;

/**
 * The export user must be honoured for fields delegated through an encrypted field (GHSA-pg5f-74vr-w237).
 *
 * @internal
 */
final class DataServiceExportUserTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testEncryptedDelegateDoesNotFallBackToSessionUser(): void
    {
        $target = $this->createMock(Concrete::class);
        $target->method('getRealFullPath')->willReturn('/restricted/secret-supplier');
        $target->method('isAllowed')->willReturn(false);

        // The delegate resolves the related element, as a real relation would for the exported object.
        $delegate = $this->getMockBuilder(ManyToOneRelation::class)
            ->onlyMethods(['getDataFromObjectParam'])
            ->getMock();
        $delegate->method('getDataFromObjectParam')->willReturn($target);
        $delegate->setName('supplier');
        $field = new EncryptedFieldDefinition();
        $field->setName('secret');
        $field->setDelegate($delegate);

        $object = $this->createMock(Concrete::class);
        $object->method('get')->willReturn(new EncryptedField($delegate, 'secret'));

        // The session user must never be consulted when the export user is given explicitly.
        $security = $this->createMock(SecurityServiceInterface::class);
        $security->expects($this->never())->method('getCurrentUser');

        $adapter = null;
        $adapterService = $this->createMock(DataAdapterServiceInterface::class);
        $adapterService->method('tryDataAdapter')->willReturnCallback(
            static function (string $type) use (&$adapter) {
                return $type === 'encryptedField' ? $adapter : null;
            }
        );

        $service = new DataService(
            $this->createMock(ClassDefinitionResolverInterface::class),
            $adapterService,
            $this->createMock(InheritanceServiceInterface::class),
            $this->createMock(WorkflowDetailsServiceInterface::class),
            $security
        );
        $adapter = new EncryptedFieldAdapter($adapterService, $service);

        $result = $service->getExportFieldValue($object, $field, 'secret', null, new User());

        $this->assertStringNotContainsString('/restricted/secret-supplier', $result);
    }
}
