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
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\PimcoreResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ReverseObjectRelationAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\EventSubscriber\OwnerWriteSubscriber;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerSaveValidator;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerWriteQueue;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\RelationDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\TargetRefusalService;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Event\Model\DataObjectEvent;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToOneRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ReverseObjectRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\ReverseRelationOwnerTestObject;
use Pimcore\Model\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once __DIR__ . '/../../../../Support/Fixture/ReverseRelationOwnerTestObject.php';

/**
 * A caller without a Studio session (e.g. the portal) passes the Pimcore user explicitly.
 *
 * @internal
 */
final class ReverseObjectRelationAdapterExplicitUserTest extends Unit
{
    private const OWNER_FIELD = 'publisher';

    /**
     * @throws Exception
     */
    public function testAC1OwnerSavedThroughTheReverseSideRecordsThePassedUserAsModifier(): void
    {
        $element = $this->makeEmpty(Concrete::class, [
            'getId' => 10,
            'getRelationData' => [['dest_id' => 20, 'id' => 20]],
        ]);
        $owner = new ReverseRelationOwnerTestObject();
        $owner->setId(20);
        $owner->setPublished(true);
        $owner->setClassName('Owner');
        $owner->setClass(
            (new ClassDefinition())->setId('owner')->addFieldDefinition(
                self::OWNER_FIELD,
                (new ManyToOneRelation())->setName(self::OWNER_FIELD)
            )
        );
        $owner->setPublisher($element);

        $concreteObjectResolver = $this->makeEmpty(ConcreteObjectResolverInterface::class, ['getById' => $owner]);
        $ownerWriteQueue = new OwnerWriteQueue();
        $adapter = new ReverseObjectRelationAdapter(
            $this->makeEmpty(ClassDefinitionResolverInterface::class, ['getByName' => $owner->getClass()]),
            $concreteObjectResolver,
            $this->makeEmpty(LoggerInterface::class),
            $this->makeEmpty(RelationDataServiceInterface::class, ['getSetterData' => []]),
            $ownerWriteQueue,
            new OwnerSaveValidator(
                $concreteObjectResolver,
                $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                    'useInheritedValues' => static fn (bool $inherit, callable $fn, array $args = []): mixed
                        => $fn(...$args),
                ]),
                new EventDispatcher(),
                $this->makeEmpty(PimcoreResolverInterface::class),
                $this->makeEmpty(SecurityServiceInterface::class)
            ),
            new TargetRefusalService()
        );

        $adapter->getDataForSetter(
            $element,
            (new ReverseObjectRelation())
                ->setName('reverse')
                ->setOwnerClassName('Owner')
                ->setOwnerFieldName(self::OWNER_FIELD),
            'reverse',
            ['reverse' => []],
            $this->makeEmpty(UserInterface::class, ['getId' => 42])
        );
        (new OwnerWriteSubscriber($ownerWriteQueue))->onSaved(new DataObjectEvent($element));

        $this->assertSame(1, $owner->getSaveCount());
        $this->assertSame(42, $owner->getUserModification());
    }
}
