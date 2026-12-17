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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DetailDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\RemoteStorageDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectDetail;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectPermissions;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\FieldValidationFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Response\ElementIcon;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementIconTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseErrorKeys;
use Pimcore\Bundle\StudioBackendBundle\Version\Schema\DataObjectVersion;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\CalculatedValue;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;
use RuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
final class DataServiceTest extends Unit
{
    public function testTheEditViewIsHydratedWithoutHistoricalVersionContext(): void
    {
        $adapter = $this->createSpyAdapter();
        $service = $this->createService($adapter);
        $detail = $this->createDetail();

        $service->setObjectDetailData($detail, $this->createObject());

        $this->assertSame(['total' => 'detail'], $detail->getObjectData());
        $this->assertCount(1, $adapter->contexts);
        $this->assertNull($adapter->contexts[0]);
    }

    public function testAVersionIsHydratedAsHistoricalVersion(): void
    {
        $adapter = $this->createSpyAdapter();
        $service = $this->createService($adapter);
        $version = $this->createVersion();

        $service->setObjectDetailData($version, $this->createObject());

        $this->assertSame(['total' => 'detail'], $version->getObjectData());
        $this->assertCount(1, $adapter->contexts);
        $this->assertInstanceOf(FieldContextData::class, $adapter->contexts[0]);
        $this->assertTrue($adapter->contexts[0]->isHistoricalVersion());
        $this->assertNull($adapter->contexts[0]->getContextObject());
    }

    public function testThePreviewFieldNameIsTheTitleTranslatedInTheLabelLanguage(): void
    {
        $field = new Input();
        $field->setName('code');
        $field->setTitle('fieldTitle.Product.code');

        $this->assertSame(
            'studio|de|fieldTitle.Product.code',
            $this->createPreviewService()->getPreviewFieldName($field)
        );
    }

    public function testThePreviewFieldNameIsTheRawTitleWhenItCannotBeATranslationKey(): void
    {
        $title = str_repeat('a', 191);
        $field = new Input();
        $field->setName('code');
        $field->setTitle($title);

        $this->assertSame($title, $this->createPreviewService()->getPreviewFieldName($field));
    }

    public function testThePreviewFieldNameIsTheFieldNameWithoutTitle(): void
    {
        $field = new Input();
        $field->setName('code');

        $this->assertSame('code', $this->createPreviewService()->getPreviewFieldName($field));
    }

    /**
     * @return SetterDataInterface&DetailDataInterface&object{contexts: array<int, FieldContextData|null>}
     */
    private function createSpyAdapter(): SetterDataInterface
    {
        return new class() implements SetterDataInterface, DetailDataInterface {
            /** @var array<int, FieldContextData|null> */
            public array $contexts = [];

            public function getDataForSetter(
                Concrete $element,
                Data $fieldDefinition,
                string $key,
                array $data,
                UserInterface $user,
                ?FieldContextData $contextData = null,
                bool $isPatch = false
            ): mixed {
                return null;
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
        };
    }

    private function createService(SetterDataInterface $adapter): DataService
    {
        $calculatedValue = new CalculatedValue();
        $calculatedValue->setName('total');
        $class = new ClassDefinition();
        $class->setFieldDefinitions(['total' => $calculatedValue]);

        return new DataService(
            $this->makeEmpty(ClassDefinitionResolverInterface::class, ['getById' => $class]),
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $adapter]),
            $this->makeEmpty(InheritanceServiceInterface::class),
            $this->makeEmpty(WorkflowDetailsServiceInterface::class, ['hasElementWorkflows' => false]),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(LabelLanguageResolverInterface::class),
            $this->makeEmpty(TranslatorInterface::class),
        );
    }

    private function createPreviewService(): DataService
    {
        return new DataService(
            $this->makeEmpty(ClassDefinitionResolverInterface::class),
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $this->makeEmpty(InheritanceServiceInterface::class),
            $this->makeEmpty(WorkflowDetailsServiceInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(LabelLanguageResolverInterface::class, ['getLabelLanguage' => 'de']),
            $this->makeEmpty(TranslatorInterface::class, [
                'trans' => static fn (string $id, array $parameters, ?string $domain, ?string $locale): string => $domain . '|' . $locale . '|' . $id,
            ]),
        );
    }

    private function createObject(): Concrete
    {
        return $this->makeEmpty(Concrete::class, [
            'getClassId' => 'product',
            'get' => null,
            'getModificationDate' => 1,
        ]);
    }

    private function createDetail(): DataObjectDetail
    {
        return new DataObjectDetail(
            'object',
            'Product',
            'object',
            true,
            false,
            false,
            '/object',
            new DataObjectPermissions(
                save: true,
                unpublish: true,
                localizedEdit: 'en',
                localizedView: 'en',
                list: true,
                view: true,
                publish: true,
                delete: true,
                rename: true,
                create: true,
                settings: true,
                versions: true,
                properties: true
            ),
            0,
            'key',
            'ASC',
            false,
            5,
            1,
            '/',
            new ElementIcon(ElementIconTypes::NAME->value, 'class'),
            1,
            1,
            null,
            false,
            1,
            1
        );
    }

    private function createVersion(): DataObjectVersion
    {
        return new DataObjectVersion(
            'object',
            'object',
            false,
            '/object',
            0,
            5,
            1,
            '/',
            new ElementIcon(ElementIconTypes::NAME->value, 'class'),
            1,
            1,
            null,
            false,
            1,
            1,
            'Product',
            true
        );
    }

    /**
     * Regression test for pimcore/platform-version#376: a validation failure raised while a data
     * adapter applies a value must reach the client as a 422, not as a generic saving error.
     *
     * @throws Exception
     */
    public function testUpdateEditableDataMapsValidationExceptionToFieldValidationFailed(): void
    {
        $this->expectException(FieldValidationFailedException::class);
        $this->expectExceptionMessage('field is mandatory');

        $this->updateWithAdapterThrowing(new ValidationException('field is mandatory'));
    }

    /**
     * @throws Exception
     */
    public function testUpdateEditableDataWrapsOtherExceptionsAsSavingFailed(): void
    {
        $this->expectException(ElementSavingFailedException::class);

        $this->updateWithAdapterThrowing(new RuntimeException('boom'));
    }

    /**
     * A refused permission raised while a data adapter applies a value must reach the client as a 403.
     *
     * @throws Exception
     */
    public function testUpdateEditableDataKeepsForbiddenException(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->updateWithAdapterThrowing(new ForbiddenException());
    }

    /**
     * The sibling of the case above, and the one the Classification Store's own refusals need: a
     * value the key's declaration does not permit is refused inside the adapter with the status and
     * the error key that refusal states, and a client has to receive both rather than the 500 and
     * the generic error key wrapping it would report.
     *
     * @throws Exception
     */
    public function testUpdateEditableDataKeepsTheStatusAndErrorKeyOfAValidationRefusal(): void
    {
        try {
            $this->updateWithAdapterThrowing(new InvalidArgumentException(
                'The value names a variant the key does not declare.',
                errorKey: HttpResponseErrorKeys::UNDECLARED_VARIANT->value
            ));
            $this->fail('Expected the refusal to reach the caller');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(HttpResponseCodes::UNPROCESSABLE_CONTENT->value, $exception->getStatusCode());
            $this->assertSame(HttpResponseErrorKeys::UNDECLARED_VARIANT->value, $exception->getErrorKey());
        }
    }

    /**
     * @throws Exception
     */
    public function testUpdateEditableDataSkipsRemoteWritingAdapterWhenRemoteChangesAreNotApplied(): void
    {
        $calls = 0;
        $adapter = new class($calls) implements SetterDataInterface, RemoteStorageDataInterface {
            public function __construct(private int &$calls)
            {
            }

            public function getDataForSetter(
                Concrete $element,
                ClassDefinition\Data $fieldDefinition,
                string $key,
                array $data,
                UserInterface $user,
                ?FieldContextData $contextData = null,
                bool $isPatch = false
            ): mixed {
                $this->calls++;

                return null;
            }
        };

        $this->updateWith($adapter, false);
        $this->assertSame(0, $calls, 'the remote writing adapter must not run for a draft');

        $this->updateWith($adapter, true);
        $this->assertSame(1, $calls, 'the remote writing adapter runs for a real save');
    }

    /**
     * @throws Exception
     */
    public function testUpdateEditableDataStillAppliesOtherAdaptersWhenRemoteChangesAreNotApplied(): void
    {
        $calls = 0;
        $adapter = $this->makeEmpty(SetterDataInterface::class, [
            'getDataForSetter' => static function () use (&$calls): mixed {
                $calls++;

                return 'value';
            },
        ]);

        $this->updateWith($adapter, false);

        $this->assertSame(1, $calls);
    }

    /**
     * @throws Exception
     */
    public function testAKeyWithoutAnExportAdapterIsExportedFromTheObjectWithTheContextItIsGiven(): void
    {
        $object = $this->makeEmpty(Concrete::class);
        $parameters = [
            'context' => ['containerType' => 'classificationstore', 'groupId' => 3, 'keyId' => 7],
        ];
        $seen = [];
        $definition = $this->makeEmpty(Input::class, [
            'getFieldType' => 'input',
            'getForCsvExport' => static function (mixed $received, array $params) use (&$seen): string {
                $seen = [$received, $params];

                return 'csv';
            },
        ]);

        $export = $this->createService($this->makeEmpty(SetterDataInterface::class))->getExportFieldValue($object, $definition, 'key', new FieldContextData(legacyParameters: $parameters));

        $this->assertSame('csv', $export);
        $this->assertSame($object, $seen[0]);
        $this->assertSame($parameters, $seen[1]);
    }

    /**
     * @throws Exception
     */
    private function updateWith(SetterDataInterface $adapter, bool $applyRemoteChanges): void
    {
        $this->createUpdateService($adapter)->updateEditableData(
            $this->createUpdateElement(),
            ['name' => 'value'],
            $this->makeEmpty(UserInterface::class),
            $applyRemoteChanges
        );
    }

    /**
     * @throws Exception
     */
    private function updateWithAdapterThrowing(Exception $exception): void
    {
        $adapter = $this->makeEmpty(SetterDataInterface::class, [
            'getDataForSetter' => static function () use ($exception): mixed {
                throw $exception;
            },
        ]);

        $this->createUpdateService($adapter)->updateEditableData(
            $this->createUpdateElement(),
            ['name' => 'value'],
            $this->makeEmpty(UserInterface::class)
        );
    }

    /**
     * @throws Exception
     */
    private function createUpdateService(SetterDataInterface $adapter): DataService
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

    /**
     * @throws Exception
     */
    private function createUpdateElement(): Concrete
    {
        $class = (new ClassDefinition())->setId('test')->addFieldDefinition('name', (new Input())->setName('name'));

        return $this->makeEmpty(Concrete::class, ['getId' => 1, 'getClass' => $class]);
    }
}
