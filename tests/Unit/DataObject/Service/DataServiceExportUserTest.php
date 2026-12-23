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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\EncryptedFieldAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\EncryptedField as EncryptedFieldDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToOneRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\EncryptedField;
use Pimcore\Model\User;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The export user must be honoured for element reference fields, also when delegated through an encrypted field
 * (GHSA-pg5f-74vr-w237).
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
        $target = $this->target('/restricted/secret-supplier', false);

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

        $adapter = null;
        $adapterService = $this->createMock(DataAdapterServiceInterface::class);
        $adapterService->method('tryDataAdapter')->willReturnCallback(
            static function (string $type) use (&$adapter) {
                return $type === 'encryptedField' ? $adapter : null;
            }
        );

        $service = $this->createService($adapterService);
        $adapter = new EncryptedFieldAdapter($adapterService, $service);

        $result = $service->getExportFieldValue(
            $object,
            $field,
            'secret',
            new FieldContextData(user: new User())
        );

        $this->assertStringNotContainsString('/restricted/secret-supplier', $result);
    }

    /**
     * @throws Exception
     */
    public function testOnlyViewableRelationTargetsAreExported(): void
    {
        $field = $this->getMockBuilder(ManyToManyObjectRelation::class)
            ->onlyMethods(['getDataFromObjectParam'])
            ->getMock();
        $field->method('getDataFromObjectParam')->willReturn([
            $this->target('/catalog/visible', true),
            $this->target('/restricted/hidden', false),
        ]);
        $field->setName('related');

        $adapterService = $this->createMock(DataAdapterServiceInterface::class);
        $adapterService->method('tryDataAdapter')->willReturn(null);

        $result = $this->createService($adapterService)->getExportFieldValue(
            $this->createMock(Concrete::class),
            $field,
            'related',
            new FieldContextData(user: new User())
        );

        $this->assertSame('/catalog/visible', $result);
    }

    private function target(string $path, bool $allowed): Concrete
    {
        $target = $this->createMock(Concrete::class);
        $target->method('getRealFullPath')->willReturn($path);
        $target->method('isAllowed')->willReturn($allowed);

        return $target;
    }

    private function createService(DataAdapterServiceInterface $adapterService): DataService
    {
        // The session user must never be consulted when the export user is given explicitly.
        $security = $this->createMock(SecurityServiceInterface::class);
        $security->expects($this->never())->method('getCurrentUser');

        return new DataService(
            $this->createMock(ClassDefinitionResolverInterface::class),
            $adapterService,
            $this->createMock(InheritanceServiceInterface::class),
            $this->createMock(WorkflowDetailsServiceInterface::class),
            $security,
            $this->createMock(LabelLanguageResolverInterface::class),
            $this->createMock(TranslatorInterface::class)
        );
    }
}
