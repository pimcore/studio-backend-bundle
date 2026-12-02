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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\RemoteStorageDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\EventSubscriber\OwnerWriteSubscriber;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerSaveValidator;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerWriteQueue;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\RelationDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\TargetRefusalService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Event\DataObjectEvents;
use Pimcore\Event\Model\DataObjectEvent;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\CalculatedValue;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\Link;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToOneRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\ReverseObjectRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\DataObject\ReverseRelationOwnerTestObject;
use Pimcore\Model\DataObject\ReverseRelationOwnerWithDerivedTitleTestObject;
use Pimcore\Model\DataObject\ReverseRelationOwnerWithHookTestObject;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use function array_map;
use function count;
use function in_array;
use function is_array;
use function is_subclass_of;

require_once __DIR__ . '/../../../../Support/Fixture/ReverseRelationOwnerTestObject.php';

/**
 * Regression tests for the owner-side saves of a reverse relation: removing an entry must not silently fail when
 * the owner field is mandatory (pimcore/platform-version#376), and adding an entry must store the wrapper
 * (ObjectMetadata/ElementMetadata) an advanced many-to-many owner field requires. Owners are only written when
 * the passed user may save them (and publish them when published), and are saved as that user, and only once the
 * edited object's own save succeeded.
 *
 * @internal
 */
final class ReverseObjectRelationAdapterTest extends Unit
{
    private const ELEMENT_ID = 10;

    private const ELEMENT_CACHE_KEY = 'object_10';

    private const OWNER_ID = 20;

    private const OWNER_FIELD = 'publisher';

    private const OWNER_CLASS = 'Owner';

    private const USER_ID = 7;

    /**
     * @throws Exception
     */
    public function testRemovingFromMandatoryManyToOneRaisesValidationError(): void
    {
        $element = $this->makeElement();
        $owner = $this->makeOwner($this->makeManyToOne(mandatory: true), $element);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(self::OWNER_FIELD);

        try {
            $this->callAdapter($element, $owner, remainingRelations: []);
        } finally {
            $this->assertSame($element, $owner->getPublisher(), 'the owner must keep its relation');
            $this->assertSame(0, $owner->getSaveCount(), 'the owner must not be saved');
        }
    }

    /**
     * Applying the field runs before the edited object is validated and saved, so a refused save must
     * leave the owners unchanged.
     *
     * @throws Exception
     */
    public function testOwnersAreNotWrittenBeforeTheEditedObjectIsSaved(): void
    {
        $element = $this->makeElement();
        $removedOwner = $this->makeOwner($this->makeManyToOne(mandatory: false), $element);
        $addedOwner = $this->makeOwner($this->makeManyToOne(mandatory: false), null, id: self::OWNER_ID + 1);

        $subscriber = $this->callAdapter(
            $element,
            [$removedOwner, $addedOwner],
            remainingRelations: [['id' => self::OWNER_ID + 1]],
            elementSaved: false
        );

        $this->assertSame($element, $removedOwner->getPublisher());
        $this->assertNull($addedOwner->getPublisher());
        $this->assertSame(0, $removedOwner->getSaveCount());
        $this->assertSame(0, $addedOwner->getSaveCount());

        $subscriber->onSaved(new DataObjectEvent($element));

        $this->assertNull($removedOwner->getPublisher());
        $this->assertSame($element, $addedOwner->getPublisher());
        $this->assertSame(1, $removedOwner->getSaveCount());
        $this->assertSame(1, $addedOwner->getSaveCount());
    }

    /**
     * @throws Exception
     */
    public function testRefusedSaveOfTheEditedObjectLeavesTheOwnersUnchanged(): void
    {
        $element = $this->makeElement();
        $removedOwner = $this->makeOwner($this->makeManyToOne(mandatory: false), $element);
        $addedOwner = $this->makeOwner($this->makeManyToOne(mandatory: false), null, id: self::OWNER_ID + 1);

        $subscriber = $this->callAdapter(
            $element,
            [$removedOwner, $addedOwner],
            remainingRelations: [['id' => self::OWNER_ID + 1]],
            elementSaved: false
        );
        $subscriber->onSaveFailed(new DataObjectEvent($element));
        // a later save of the same instance must not write what the refused edit planned
        $subscriber->onSaved(new DataObjectEvent($element));

        $this->assertSame($element, $removedOwner->getPublisher());
        $this->assertNull($addedOwner->getPublisher());
        $this->assertSame(0, $removedOwner->getSaveCount());
        $this->assertSame(0, $addedOwner->getSaveCount());
    }

    public function testOwnerWritesFollowTheSaveEventsOfTheEditedObject(): void
    {
        $this->assertSame(
            [
                DataObjectEvents::POST_ADD => ['onSaved', 10],
                DataObjectEvents::POST_UPDATE => ['onSaved', 10],
                DataObjectEvents::POST_ADD_FAILURE => 'onSaveFailed',
                DataObjectEvents::POST_UPDATE_FAILURE => 'onSaveFailed',
            ],
            OwnerWriteSubscriber::getSubscribedEvents()
        );
    }

    /**
     * @throws Exception
     */
    public function testRemovingFromOptionalManyToOneClearsAndSavesOwner(): void
    {
        $element = $this->makeElement();
        $owner = $this->makeOwner($this->makeManyToOne(mandatory: false), $element);

        $this->callAdapter($element, $owner, remainingRelations: []);

        $this->assertNull($owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * @throws Exception
     */
    public function testRemovingLastEntryFromMandatoryManyToManyRaisesValidationError(): void
    {
        $element = $this->makeElement();
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: true), [$element]);

        $this->expectException(ValidationException::class);

        try {
            $this->callAdapter($element, $owner, remainingRelations: []);
        } finally {
            $this->assertSame([$element], $owner->getPublisher());
            $this->assertSame(0, $owner->getSaveCount());
        }
    }

    /**
     * @throws Exception
     */
    public function testRemovingOneOfSeveralEntriesFromMandatoryManyToManyIsAllowed(): void
    {
        $element = $this->makeElement();
        $other = $this->makeEmpty(Concrete::class, ['getId' => 99]);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: true), [$element, $other]);

        $this->callAdapter($element, $owner, remainingRelations: []);

        $this->assertSame([$other], array_values($owner->getPublisher()));
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * The owners are written after the edited object's save was committed: an owner whose save still fails is
     * logged and the request is not reported as refused, and the other owners of the edit are still written.
     *
     * @throws Exception
     */
    public function testOwnerSaveFailingAfterTheEditedObjectIsSavedIsLoggedAndTheOtherOwnersAreWritten(): void
    {
        $element = $this->makeElement();
        $failingOwner = new class() extends ReverseRelationOwnerTestObject {
            public function save(array $parameters = []): static
            {
                throw new ValidationException('Validation failed: some other rule');
            }
        };
        $failingOwner->setId(self::OWNER_ID);
        $failingOwner->setPublished(true);
        $failingOwner->setClassName(self::OWNER_CLASS);
        $failingOwner->setClass($this->makeOwnerClass($this->makeManyToOne(mandatory: false)));
        $failingOwner->setPublisher($element);
        $addedOwner = $this->makeOwner($this->makeManyToOne(mandatory: false), null, id: self::OWNER_ID + 1);
        $logged = [];
        $logger = $this->makeEmpty(LoggerInterface::class, [
            'error' => static function (string $message, array $context = []) use (&$logged): void {
                $logged[] = [$message, $context['exception'] ?? null];
            },
        ]);

        $this->callAdapter(
            $element,
            [$failingOwner, $addedOwner],
            remainingRelations: [['id' => self::OWNER_ID + 1]],
            logger: $logger
        );

        $this->assertCount(1, $logged);
        $this->assertStringContainsString('[ ' . self::OWNER_ID . ' ]', $logged[0][0]);
        $this->assertInstanceOf(ValidationException::class, $logged[0][1]);
        $this->assertSame($element, $addedOwner->getPublisher());
        $this->assertSame(1, $addedOwner->getSaveCount());
    }

    /**
     * The owner field's own validation runs on the planned value before the edited object is saved, so an
     * owner that would refuse the entry refuses the edit while nothing is written yet.
     *
     * @throws Exception
     */
    public function testAdditionTheOwnerFieldRefusesIsRefusedBeforeTheEditedObjectIsSaved(): void
    {
        $element = $this->makeElement(ownerIds: [self::OWNER_ID]);
        $removedOwner = $this->makeOwner($this->makeManyToOne(mandatory: false), $element);
        $held = $this->makeEmpty(Concrete::class, ['getId' => 99]);
        $fullOwner = $this->makeOwner(
            $this->makeManyToMany(mandatory: false)->setMaxItems(1),
            [$held],
            id: self::OWNER_ID + 1
        );

        try {
            $this->callAdapter(
                $element,
                [$removedOwner, $fullOwner],
                remainingRelations: [['id' => self::OWNER_ID + 1]],
                elementSaved: false
            );
            $this->fail('Expected the owner field to refuse the addition');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('owner object [ ' . (self::OWNER_ID + 1) . ' ]', $e->getMessage());
            $this->assertStringContainsString('exceeded (max. 1)', $e->getMessage());
        }

        $this->assertSame([$held], $fullOwner->getPublisher());
        $this->assertSame($element, $removedOwner->getPublisher());
        $this->assertSame(0, $fullOwner->getSaveCount());
        $this->assertSame(0, $removedOwner->getSaveCount());
    }

    /**
     * An owner field that does not accept the edited object's class refuses the addition up front too.
     *
     * @throws Exception
     */
    public function testAdditionOfAClassTheOwnerFieldDoesNotAllowIsRefused(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner(
            $this->makeManyToMany(mandatory: false)->setClasses([['classes' => 'SomeOtherClass']]),
            []
        );

        try {
            $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]], elementSaved: false);
            $this->fail('Expected the owner field to refuse the addition');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Invalid object relation', $e->getMessage());
        }

        $this->assertSame([], $owner->getPublisher());
        $this->assertSame(0, $owner->getSaveCount());
    }

    /**
     * Without the owner field's definition there is no validation to run ahead; the owner is written as before.
     *
     * @throws Exception
     */
    public function testAdditionToAnOwnerWithoutTheFieldDefinitionIsWritten(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToOne(mandatory: false), null);
        $owner->setClass((new ClassDefinition())->setId('owner'));

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]]);

        $this->assertSame($element, $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * Core validates every field of an owner when it is saved, which now happens after the edited object's commit:
     * an owner whose save would be refused for another field refuses the edit up front, while nothing is written.
     *
     * @throws Exception
     */
    public function testAdditionToAnOwnerWhoseOtherMandatoryFieldIsEmptyIsRefusedBeforeAnySave(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $owner->getClass()->addFieldDefinition('title', $this->makeMandatoryTitle());

        try {
            $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]], elementSaved: false);
            $this->fail('Expected the owner\'s empty mandatory field to refuse the addition');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Cannot add the relation to object [ ' . self::ELEMENT_ID . ' ]', $e->getMessage());
            $this->assertStringContainsString('field [ title ] of the owner object [ ' . self::OWNER_ID . ' ]', $e->getMessage());
            $this->assertStringContainsString('Empty mandatory field', $e->getMessage());
        }

        $this->assertSame([], $owner->getPublisher());
        $this->assertSame(0, $owner->getSaveCount());
    }

    /**
     * Core validates the owner's other fields with the owner field already holding the edit, so a field whose
     * value depends on the relation is judged with its planned value.
     *
     * @throws Exception
     */
    public function testOtherFieldsOfTheOwnerAreValidatedWithThePlannedOwnerValue(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = new ReverseRelationOwnerWithDerivedTitleTestObject();
        $owner->setId(self::OWNER_ID);
        $owner->setPublished(true);
        $owner->setClassName(self::OWNER_CLASS);
        $owner->setClass($this->makeOwnerClass($this->makeManyToMany(mandatory: false)));
        $owner->setPublisher([]);
        $owner->getClass()->addFieldDefinition('title', $this->makeMandatoryTitle());

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]]);

        $this->assertSame([$element], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * @throws Exception
     */
    public function testRemovalFromAnOwnerWhoseOtherMandatoryFieldIsEmptyIsRefusedBeforeAnySave(): void
    {
        $element = $this->makeElement(ownerIds: [self::OWNER_ID, self::OWNER_ID + 1]);
        $validOwner = $this->makeOwner($this->makeManyToOne(mandatory: false), $element);
        $invalidOwner = $this->makeOwner($this->makeManyToOne(mandatory: false), $element, id: self::OWNER_ID + 1);
        $invalidOwner->getClass()->addFieldDefinition('title', $this->makeMandatoryTitle());

        try {
            $this->callAdapter($element, [$validOwner, $invalidOwner], remainingRelations: [], elementSaved: false);
            $this->fail('Expected the owner\'s empty mandatory field to refuse the removal');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Cannot remove the relation', $e->getMessage());
            $this->assertStringContainsString('owner object [ ' . (self::OWNER_ID + 1) . ' ]', $e->getMessage());
        }

        $this->assertSame($element, $validOwner->getPublisher());
        $this->assertSame($element, $invalidOwner->getPublisher());
        $this->assertSame(0, $validOwner->getSaveCount());
        $this->assertSame(0, $invalidOwner->getSaveCount());
    }

    /**
     * As on core's save, a listener of PRE_UPDATE_VALIDATION_EXCEPTION may drop the refusal of an owner's field,
     * then the owner is written as its own save would have accepted it.
     *
     * @throws Exception
     */
    public function testAListenerThatDropsTheOwnersRefusalLetsTheOwnerBeWritten(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $owner->getClass()->addFieldDefinition('title', $this->makeMandatoryTitle());
        $dispatcher = new EventDispatcher();
        $judged = [];
        $dispatcher->addListener(
            DataObjectEvents::PRE_UPDATE_VALIDATION_EXCEPTION,
            static function (DataObjectEvent $event) use (&$judged): void {
                $judged[] = [$event->getObject(), count($event->getArgument('validationExceptions'))];
                $event->setArgument('validationExceptions', []);
            }
        );

        $this->callAdapter(
            $element,
            $owner,
            remainingRelations: [['id' => self::OWNER_ID]],
            eventDispatcher: $dispatcher
        );

        $this->assertSame([[$owner, 1]], $judged);
        $this->assertSame([$element], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * Core's save dispatches PRE_UPDATE_VALIDATION_EXCEPTION with the owner field already holding the edit, so the
     * up-front check does too; the owner keeps its own value until it is written.
     *
     * @throws Exception
     */
    public function testListenersJudgeAnAddedOwnerWithItsPlannedValue(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $other = $this->makeEmpty(Concrete::class, ['getId' => self::ELEMENT_ID + 1]);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), [$other]);
        $owner->getClass()->addFieldDefinition('title', $this->makeMandatoryTitle());
        $dispatcher = new EventDispatcher();
        $seen = [];
        $dispatcher->addListener(
            DataObjectEvents::PRE_UPDATE_VALIDATION_EXCEPTION,
            static function (DataObjectEvent $event) use (&$seen): void {
                $seen[] = $event->getObject()->getPublisher();
            }
        );

        try {
            $this->callAdapter(
                $element,
                $owner,
                remainingRelations: [['id' => self::OWNER_ID]],
                elementSaved: false,
                eventDispatcher: $dispatcher
            );
            $this->fail('Expected the owner\'s empty mandatory field to refuse the addition');
        } catch (ValidationException) {
        }

        $this->assertSame([[$other, $element]], $seen);
        $this->assertSame([$other], $owner->getPublisher());
        $this->assertSame(0, $owner->getSaveCount());
    }

    /**
     * @throws Exception
     */
    public function testListenersJudgeARemovedOwnerWithItsPlannedValue(): void
    {
        $element = $this->makeElement();
        $owner = $this->makeOwner($this->makeManyToOne(mandatory: false), $element);
        $dispatcher = new EventDispatcher();
        $seen = [];
        $dispatcher->addListener(
            DataObjectEvents::PRE_UPDATE_VALIDATION_EXCEPTION,
            static function (DataObjectEvent $event) use (&$seen): void {
                $seen[] = $event->getObject()->getPublisher();
            }
        );

        $this->callAdapter($element, $owner, remainingRelations: [], elementSaved: false, eventDispatcher: $dispatcher);

        $this->assertSame([null], $seen);
        $this->assertSame($element, $owner->getPublisher());
        $this->assertSame(0, $owner->getSaveCount());
    }

    /**
     * An owner that no longer holds the edited object keeps its value, so the listeners see that value.
     *
     * @throws Exception
     */
    public function testListenersJudgeAnOwnerThatNoLongerHoldsTheElementWithItsValue(): void
    {
        $element = $this->makeElement();
        $other = $this->makeEmpty(Concrete::class, ['getId' => self::ELEMENT_ID + 1]);
        $owner = $this->makeOwner($this->makeManyToOne(mandatory: false), $other);
        $dispatcher = new EventDispatcher();
        $seen = [];
        $dispatcher->addListener(
            DataObjectEvents::PRE_UPDATE_VALIDATION_EXCEPTION,
            static function (DataObjectEvent $event) use (&$seen): void {
                $seen[] = $event->getObject()->getPublisher();
            }
        );

        $this->callAdapter($element, $owner, remainingRelations: [], eventDispatcher: $dispatcher);

        $this->assertSame([$other], $seen);
        $this->assertSame($other, $owner->getPublisher());
    }

    /**
     * As on save, the listeners run for an owner without refusals too, and a refusal one of them adds refuses the
     * edit before anything is written.
     *
     * @throws Exception
     */
    public function testARefusalAListenerAddsRefusesTheEdit(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            DataObjectEvents::PRE_UPDATE_VALIDATION_EXCEPTION,
            static function (DataObjectEvent $event): void {
                $event->setArgument('validationExceptions', [new ValidationException('refused by a listener')]);
            }
        );

        try {
            $this->callAdapter(
                $element,
                $owner,
                remainingRelations: [['id' => self::OWNER_ID]],
                eventDispatcher: $dispatcher
            );
            $this->fail('Expected the listener\'s refusal to refuse the addition');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(
                'the owner object [ ' . self::OWNER_ID . ' ] refuses its save: refused by a listener',
                $e->getMessage()
            );
            $this->assertStringNotContainsString('field [', $e->getMessage());
        }

        $this->assertSame([], $owner->getPublisher());
        $this->assertSame(0, $owner->getSaveCount());
    }

    /**
     * The refusals a listener keeps still refuse the edit, and only those are named.
     *
     * @throws Exception
     */
    public function testRefusalsAListenerKeepsStillRefuseTheEdit(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $code = (new Input())->setName('code');
        $code->setRegex('^[0-9]+$');
        $owner->getClass()
            ->addFieldDefinition('title', $this->makeMandatoryTitle())
            ->addFieldDefinition('code', $code);
        $owner->setCode('not a number');
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            DataObjectEvents::PRE_UPDATE_VALIDATION_EXCEPTION,
            static function (DataObjectEvent $event): void {
                $exceptions = $event->getArgument('validationExceptions');
                // drops the title's refusal and leaves something that is no refusal, which is ignored
                $event->setArgument('validationExceptions', [$exceptions[1], 'not an exception']);
            }
        );

        try {
            $this->callAdapter(
                $element,
                $owner,
                remainingRelations: [['id' => self::OWNER_ID]],
                elementSaved: false,
                eventDispatcher: $dispatcher
            );
            $this->fail('Expected the kept refusal of the code to refuse the addition');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('field [ code ] of the owner object [ ' . self::OWNER_ID . ' ]', $e->getMessage());
            $this->assertStringNotContainsString('field [ title ]', $e->getMessage());
        }

        $this->assertSame(0, $owner->getSaveCount());
    }

    /**
     * Several refusals of an owner are all named, as core's save names them.
     *
     * @throws Exception
     */
    public function testEveryRefusedFieldOfTheOwnerIsNamed(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $owner->getClass()
            ->addFieldDefinition('title', $this->makeMandatoryTitle())
            ->addFieldDefinition('code', (new Input())->setName('code')->setMandatory(true));

        try {
            $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]], elementSaved: false);
            $this->fail('Expected the empty mandatory fields to refuse the addition');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('field [ title ]', $e->getMessage());
            $this->assertStringContainsString('field [ code ]', $e->getMessage());
        }

        $this->assertSame(0, $owner->getSaveCount());
    }

    /**
     * As on core's save, a lazy loaded relation of the owner that was not read is not loaded only to validate it.
     *
     * @throws Exception
     */
    public function testAnUnloadedLazyRelationOfTheOwnerIsNotRead(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $owner->getClass()->addFieldDefinition('related', $this->makeLazyRelated());

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]]);

        $this->assertSame(0, $owner->getRelatedReads());
        $this->assertSame([$element], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * A relation that was read in this request may have been changed, so it is validated from its value.
     *
     * @throws Exception
     */
    public function testALoadedLazyRelationOfTheOwnerIsValidated(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $owner->getClass()->addFieldDefinition('related', $this->makeLazyRelated()->setMandatory(true));
        $owner->markLazyKeyAsLoaded('related');

        try {
            $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]], elementSaved: false);
            $this->fail('Expected the empty mandatory relation to refuse the addition');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('field [ related ]', $e->getMessage());
        }

        $this->assertSame(1, $owner->getRelatedReads());
        $this->assertSame(0, $owner->getSaveCount());
    }

    /**
     * Outside the admin a pre get value hook may replace the stored relation, so the stored rows cannot tell and
     * the value is read.
     *
     * @throws Exception
     */
    public function testAnUnloadedRelationOfAnOwnerWithAValueHookIsReadOutsideTheAdmin(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwnerWithValueHook();

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]]);

        $this->assertSame(1, $owner->getRelatedReads());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * In the admin, where every Studio API request runs, core's save ignores the hook for an unloaded relation,
     * so the check does not load it either.
     *
     * @throws Exception
     */
    public function testAnUnloadedRelationOfAnOwnerWithAValueHookIsNotReadInTheAdmin(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwnerWithValueHook();

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]], inAdmin: true);

        $this->assertSame(0, $owner->getRelatedReads());
        $this->assertSame([$element], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * A custom relation type may validate differently from the stored rows, so core's save loads it, and so does
     * the check.
     *
     * @throws Exception
     */
    public function testAnUnloadedRelationOfACustomRelationTypeIsRead(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $owner->getClass()->addFieldDefinition(
            'related',
            (new class() extends ManyToManyObjectRelation {
            })->setName('related')
        );

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]], inAdmin: true);

        $this->assertSame(1, $owner->getRelatedReads());
        $this->assertSame(1, $owner->getSaveCount());
    }

    private function makeOwnerWithValueHook(): ReverseRelationOwnerWithHookTestObject
    {
        $owner = new ReverseRelationOwnerWithHookTestObject();
        $owner->setId(self::OWNER_ID);
        $owner->setPublished(true);
        $owner->setClassName(self::OWNER_CLASS);
        $owner->setClass($this->makeOwnerClass($this->makeManyToMany(mandatory: false)));
        $owner->setPublisher([]);
        $owner->getClass()->addFieldDefinition('related', $this->makeLazyRelated());

        return $owner;
    }

    /**
     * Saving only a version of the edited object (the version task) fires its POST_UPDATE too: the owners are
     * written once after it, not before.
     *
     * @throws Exception
     */
    public function testOwnerWritesRunOnceAfterAVersionOnlySave(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);

        $subscriber = $this->callAdapter(
            $element,
            $owner,
            remainingRelations: [['id' => self::OWNER_ID]],
            elementSaved: false
        );
        $this->assertSame(0, $owner->getSaveCount());
        $this->assertSame([], $owner->getPublisher());

        $subscriber->onSaved(new DataObjectEvent($element, ['saveVersionOnly' => true]));
        $subscriber->onSaved(new DataObjectEvent($element, ['saveVersionOnly' => true]));

        $this->assertSame([$element], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * An owner that is not checked for mandatory fields on save (unpublished) is not refused for them up front.
     *
     * @throws Exception
     */
    public function testUnpublishedOwnerWithAnEmptyMandatoryFieldIsWritten(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), [], published: false);
        $owner->getClass()->addFieldDefinition('title', $this->makeMandatoryTitle());

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]]);

        $this->assertSame([$element], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * As on core's save, an empty inheritable field is checked again with the inherited value.
     *
     * @throws Exception
     */
    public function testInheritedValueOfAnotherMandatoryFieldLetsTheOwnerBeWritten(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $owner->getClass()->addFieldDefinition('title', $this->makeMandatoryTitle())->setAllowInherit(true);
        $inheritedLookups = [];
        $resolver = $this->makeEmpty(DataObjectServiceResolverInterface::class, [
            'useInheritedValues' => static function (bool $inherit, callable $fn) use (&$inheritedLookups): mixed {
                $inheritedLookups[] = $inherit;

                // the parent provides the title, so the check with inherited values passes; without inheritance
                // the owner's own value is read
                return $inherit ? null : $fn();
            },
        ]);

        $this->callAdapter(
            $element,
            $owner,
            remainingRelations: [['id' => self::OWNER_ID]],
            dataObjectServiceResolver: $resolver
        );

        // the owner's own value read before the planned one is set, then the title's check with inherited values
        $this->assertSame([false, true], $inheritedLookups);
        $this->assertSame([$element], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * Without inheritance, a field whose value is set but invalid is refused without looking at a parent.
     *
     * @throws Exception
     */
    public function testInvalidValueOfAnotherFieldIsRefusedWithoutAnInheritanceLookup(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $title = (new Input())->setName('title');
        $title->setRegex('^[0-9]+$');
        $owner->getClass()->addFieldDefinition('title', $title)->setAllowInherit(true);
        $owner->setTitle('not a number');
        $resolver = $this->makeEmpty(DataObjectServiceResolverInterface::class, [
            'useInheritedValues' => static function (bool $inherit, callable $fn): mixed {
                if ($inherit) {
                    throw new Exception('no inheritance lookup expected');
                }

                return $fn();
            },
        ]);

        try {
            $this->callAdapter(
                $element,
                $owner,
                remainingRelations: [['id' => self::OWNER_ID]],
                elementSaved: false,
                dataObjectServiceResolver: $resolver
            );
            $this->fail('Expected the invalid title to refuse the addition');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('field [ title ]', $e->getMessage());
        }

        $this->assertSame(0, $owner->getSaveCount());
    }

    /**
     * Fields core does not check on save (a calculated value, an optional reverse relation) and fields the owner
     * has no getter for are not checked up front either.
     *
     * @throws Exception
     */
    public function testFieldsCoreSkipsOnSaveDoNotRefuseTheOwner(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $calculated = new CalculatedValue();
        $calculated->setName('calculated');
        $calculated->setMandatory(true);
        $reverse = new ReverseObjectRelation();
        $reverse->setName('reverseOwners');
        $link = new Link();
        $link->setName('link');
        $owner->getClass()
            ->addFieldDefinition('calculated', $calculated)
            ->addFieldDefinition('reverseOwners', $reverse)
            ->addFieldDefinition('withoutGetter', $this->makeMandatoryTitle()->setName('withoutGetter'))
            ->addFieldDefinition('link', $link);

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]]);

        $this->assertSame([$element], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * An owner that no longer exists is skipped on removal; the other owners are still written.
     *
     * @throws Exception
     */
    public function testRemovalOfAnOwnerThatNoLongerExistsIsSkipped(): void
    {
        $element = $this->makeElement(ownerIds: [self::OWNER_ID, self::OWNER_ID + 1]);
        $owner = $this->makeOwner($this->makeManyToOne(mandatory: false), $element);

        $this->callAdapter($element, $owner, remainingRelations: []);

        $this->assertNull($owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * @throws Exception
     */
    public function testRejectedRemovalLeavesEarlierOwnersUntouched(): void
    {
        $element = $this->makeElement(ownerIds: [self::OWNER_ID, self::OWNER_ID + 1]);
        $other = $this->makeEmpty(Concrete::class, ['getId' => 99]);
        $allowedOwner = $this->makeOwner($this->makeManyToMany(mandatory: true), [$element, $other]);
        $rejectedOwner = $this->makeOwner($this->makeManyToMany(mandatory: true), [$element], id: self::OWNER_ID + 1);

        $this->expectException(ValidationException::class);

        try {
            $this->callAdapter($element, [$allowedOwner, $rejectedOwner], remainingRelations: []);
        } finally {
            $this->assertSame([$element, $other], $allowedOwner->getPublisher());
            $this->assertSame(0, $allowedOwner->getSaveCount());
            $this->assertSame(0, $rejectedOwner->getSaveCount());
        }
    }

    /**
     * Regression: an owner that holds the element more than once (repeated assignments) must lose
     * every occurrence in one write.
     *
     * @throws Exception
     */
    public function testRepeatedOwnerAssignmentsAreAllRemovedAndSavedOnce(): void
    {
        $element = $this->makeElement(ownerIds: [self::OWNER_ID, self::OWNER_ID]);
        $other = $this->makeEmpty(Concrete::class, ['getId' => 99]);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), [$element, $element, $other]);

        $this->callAdapter($element, $owner, remainingRelations: []);

        $this->assertSame([$other], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * An owner named twice in the payload is added once: one planned value is validated and written.
     *
     * @throws Exception
     */
    public function testOwnerNamedTwiceIsAddedOnceAndSavedOnce(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);

        $this->callAdapter(
            $element,
            $owner,
            remainingRelations: [['id' => self::OWNER_ID], ['id' => self::OWNER_ID]]
        );

        $this->assertSame([$element], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * Core validates the owner field's remaining value on the owner's save, so a removal that leaves an invalid
     * value is refused before the edited object is saved.
     *
     * @throws Exception
     */
    public function testRemovalLeavingAnInvalidOwnerValueIsRefusedBeforeAnySave(): void
    {
        $element = $this->makeElement();
        $other = $this->makeEmpty(Concrete::class, ['getId' => 99]);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), [$element, $other, $other]);

        try {
            $this->callAdapter($element, $owner, remainingRelations: [], elementSaved: false);
            $this->fail('Expected the owner field to refuse the remaining value');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('multiple times', $e->getMessage());
        }

        $this->assertSame([$element, $other, $other], $owner->getPublisher());
        $this->assertSame(0, $owner->getSaveCount());
    }

    /**
     * @throws Exception
     */
    public function testRemovingRepeatedLastEntriesFromMandatoryManyToManyRaisesValidationError(): void
    {
        $element = $this->makeElement(ownerIds: [self::OWNER_ID, self::OWNER_ID]);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: true), [$element, $element]);

        $this->expectException(ValidationException::class);

        try {
            $this->callAdapter($element, $owner, remainingRelations: []);
        } finally {
            $this->assertSame([$element, $element], $owner->getPublisher());
            $this->assertSame(0, $owner->getSaveCount());
        }
    }

    /**
     * Core skips the mandatory check for unpublished objects, so the removal must go through.
     *
     * @throws Exception
     */
    public function testUnpublishedOwnerIsNotSubjectToMandatoryCheck(): void
    {
        $element = $this->makeElement();
        $owner = $this->makeOwner($this->makeManyToOne(mandatory: true), $element, published: false);

        $this->callAdapter($element, $owner, remainingRelations: []);

        $this->assertNull($owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * Core accepts an empty inheritable field when the parent provides a value, so must the removal.
     *
     * @throws Exception
     */
    public function testInheritedParentValueSatisfiesMandatoryCheck(): void
    {
        $element = $this->makeElement();
        $owner = $this->makeOwner($this->makeManyToOne(mandatory: true), $element);
        $owner->getClass()->setAllowInherit(true);
        $parent = new ReverseRelationOwnerTestObject();
        $parent->setId(self::OWNER_ID + 5);
        $parent->setPublisher($this->makeEmpty(Concrete::class, ['getId' => 77]));
        $owner->setNextParentForInheritance($parent);

        $this->callAdapter($element, $owner, remainingRelations: []);

        $this->assertNull($owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * @throws Exception
     */
    public function testInheritanceWithoutParentValueStillRejectsMandatoryRemoval(): void
    {
        $element = $this->makeElement();
        $owner = $this->makeOwner($this->makeManyToOne(mandatory: true), $element);
        $owner->getClass()->setAllowInherit(true);
        $parent = new ReverseRelationOwnerTestObject();
        $parent->setId(self::OWNER_ID + 5);
        $owner->setNextParentForInheritance($parent);

        $this->expectException(ValidationException::class);

        $this->callAdapter($element, $owner, remainingRelations: []);
    }

    /**
     * @throws Exception
     */
    public function testAncestorWithoutTheOwnerFieldDoesNotSatisfyMandatoryRemoval(): void
    {
        $element = $this->makeElement();
        $owner = $this->makeOwner($this->makeManyToOne(mandatory: true), $element);
        $owner->getClass()->setAllowInherit(true);
        $owner->setNextParentForInheritance($this->makeEmpty(Concrete::class, ['getId' => self::OWNER_ID + 5]));

        try {
            $this->callAdapter($element, $owner, remainingRelations: []);
            $this->fail('The removal must be refused');
        } catch (ValidationException) {
            $this->assertSame(0, $owner->getSaveCount());
            $this->assertSame($element, $owner->getPublisher());
        }
    }

    /**
     * Relations hold mixed element types; an asset or document sharing the numeric id must stay.
     *
     * @throws Exception
     */
    public function testMixedTypeEntriesWithSameIdOnlyLoseTheDataObject(): void
    {
        $element = $this->makeElement();
        $asset = $this->makeEmpty(Asset::class, ['getId' => self::ELEMENT_ID]);
        $other = $this->makeEmpty(Concrete::class, ['getId' => 99]);
        $owner = $this->makeOwner($this->makeMixedManyToMany(mandatory: true), [$element, $asset, $other]);

        $this->callAdapter($element, $owner, remainingRelations: []);

        $this->assertSame([$asset, $other], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * @throws Exception
     */
    public function testAssetWithSameIdSatisfiesMandatoryCheckAfterRemoval(): void
    {
        $element = $this->makeElement();
        $asset = $this->makeEmpty(Asset::class, ['getId' => self::ELEMENT_ID]);
        $owner = $this->makeOwner($this->makeMixedManyToMany(mandatory: true), [$element, $asset]);

        $this->callAdapter($element, $owner, remainingRelations: []);

        $this->assertSame([$asset], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * Advanced relations wrap their targets in metadata objects; retained entries keep their wrapper.
     *
     * @throws Exception
     */
    public function testMetadataWrappedEntriesKeepTheirMetadata(): void
    {
        $element = $this->makeElement();
        $removed = new ObjectMetadata(self::OWNER_FIELD, ['note'], $element);
        $kept = new ObjectMetadata(self::OWNER_FIELD, ['note'], $this->makeCachedObject(99));
        $owner = $this->makeOwner($this->makeAdvancedObjectRelation()->setMandatory(true), [$removed, $kept]);

        $this->callAdapter($element, $owner, remainingRelations: []);

        $this->assertSame([$kept], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * A parent that loses its own value in the same edit cannot satisfy the child's inherited
     * mandatory field; nothing may be written when the child is rejected, even with the parent first.
     *
     * @throws Exception
     */
    public function testPlannedParentRemovalDoesNotSatisfyChildInheritance(): void
    {
        $parentId = self::OWNER_ID + 5;
        $element = $this->makeElement(ownerIds: [$parentId, self::OWNER_ID]);
        $parent = $this->makeOwner($this->makeManyToMany(mandatory: true), [$element], id: $parentId, published: false);
        $parent->getClass()->setAllowInherit(true);
        $child = $this->makeOwner($this->makeManyToMany(mandatory: true), [$element]);
        $child->getClass()->setAllowInherit(true);
        $child->setNextParentForInheritance($parent);

        $this->expectException(ValidationException::class);

        try {
            $this->callAdapter($element, [$parent, $child], remainingRelations: []);
        } finally {
            $this->assertSame([$element], $parent->getPublisher());
            $this->assertSame(0, $parent->getSaveCount());
            $this->assertSame([$element], $child->getPublisher());
            $this->assertSame(0, $child->getSaveCount());
        }
    }

    /**
     * An advanced many-to-many owner only accepts ObjectMetadata entries; a raw object is rejected by the
     * owner field's own validation.
     *
     * @throws Exception
     */
    public function testAddingToAdvancedManyToManyOwnerWrapsTheObjectInMetadata(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $otherObject = $this->makeEmpty(Concrete::class, ['getId' => 99]);
        $other = new ObjectMetadata(self::OWNER_FIELD, ['note'], $otherObject);
        $owner = $this->makeOwner($this->makeAdvancedObjectRelation(), [$other]);
        RuntimeCache::set('object_99', $otherObject);

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]]);

        $value = $owner->getPublisher();
        $this->assertCount(2, $value);
        $this->assertSame($other, $value[0]);
        $this->assertInstanceOf(ObjectMetadata::class, $value[1]);
        $this->assertSame(self::ELEMENT_ID, $value[1]->getObjectId());
        $this->assertSame(self::OWNER_FIELD, $value[1]->getFieldname());
        $this->assertSame(['note'], $value[1]->getColumns());
        $this->assertSame(1, $owner->getSaveCount());
        $this->assertOwnerAcceptsValue($owner, $element, $otherObject);
    }

    /**
     * @throws Exception
     */
    public function testAddingToEmptyAdvancedManyToManyOwnerAppendsToTheEmptyList(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeAdvancedObjectRelation(), []);

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]]);

        $value = $owner->getPublisher();
        $this->assertCount(1, $value);
        $this->assertInstanceOf(ObjectMetadata::class, $value[0]);
        $this->assertSame(self::ELEMENT_ID, $value[0]->getObjectId());
        $this->assertOwnerAcceptsValue($owner, $element);
    }

    /**
     * @throws Exception
     */
    public function testAddingToAdvancedElementRelationOwnerWrapsTheObjectInElementMetadata(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner(
            (new AdvancedManyToManyRelation())
                ->setName(self::OWNER_FIELD)
                ->setObjectsAllowed(true)
                ->setColumns([['key' => 'note']]),
            []
        );

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]]);

        $value = $owner->getPublisher();
        $this->assertCount(1, $value);
        $this->assertInstanceOf(ElementMetadata::class, $value[0]);
        $this->assertSame(self::ELEMENT_ID, $value[0]->getElementId());
        $this->assertSame('object', $value[0]->getElementType());
        $this->assertSame(['note'], $value[0]->getColumns());
        $this->assertOwnerAcceptsValue($owner, $element);
    }

    /**
     * @throws Exception
     */
    public function testAddingToPlainManyToManyOwnerKeepsStoringTheObject(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);

        $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID]]);

        $this->assertSame([$element], $owner->getPublisher());
    }

    /**
     * @throws Exception
     */
    public function testRemovingFromAdvancedManyToManyOwnerKeepsTheOtherEntries(): void
    {
        $element = $this->makeElement();
        $removed = new ObjectMetadata(self::OWNER_FIELD, ['note'], $element);
        $kept = new ObjectMetadata(self::OWNER_FIELD, ['note'], $this->makeCachedObject(99));
        $owner = $this->makeOwner($this->makeAdvancedObjectRelation(), [$removed, $kept]);

        $this->callAdapter($element, $owner, remainingRelations: []);

        $this->assertSame([$kept], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * Runs the owner field's own validation on the stored value; the metadata entries resolve their target
     * through the runtime cache, so the element is registered there instead of booting Pimcore.
     */
    private function assertOwnerAcceptsValue(
        ReverseRelationOwnerTestObject $owner,
        Concrete $element,
        Concrete ...$others
    ): void {
        RuntimeCache::set(self::ELEMENT_CACHE_KEY, $element);
        foreach ($others as $other) {
            RuntimeCache::set('object_' . $other->getId(), $other);
        }
        $owner->getClass()->getFieldDefinition(self::OWNER_FIELD)->checkValidity($owner->getPublisher());
        $this->addToAssertionCount(1);
    }

    /**
     * @throws Exception
     */
    public function testRefusedOwnerToAddLeavesEveryOwnerUntouched(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $allowedOwner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $refusedOwner = $this->makeOwner($this->makeManyToMany(mandatory: false), [], id: self::OWNER_ID + 1);

        $this->expectException(ForbiddenException::class);

        try {
            $this->callAdapter(
                $element,
                [$allowedOwner, $refusedOwner],
                remainingRelations: [['id' => self::OWNER_ID], ['id' => self::OWNER_ID + 1]],
                securityService: $this->makeSecurityService(denied: [self::OWNER_ID + 1 => ['save']])
            );
        } finally {
            $this->assertSame([], $allowedOwner->getPublisher());
            $this->assertSame(0, $allowedOwner->getSaveCount());
            $this->assertSame([], $refusedOwner->getPublisher());
            $this->assertSame(0, $refusedOwner->getSaveCount());
        }
    }

    /**
     * @throws Exception
     */
    public function testRefusedOwnerToRemoveLeavesEveryOwnerUntouched(): void
    {
        $element = $this->makeElement(ownerIds: [self::OWNER_ID, self::OWNER_ID + 1]);
        $allowedOwner = $this->makeOwner($this->makeManyToMany(mandatory: false), [$element]);
        $refusedOwner = $this->makeOwner($this->makeManyToMany(mandatory: false), [$element], id: self::OWNER_ID + 1);

        $this->expectException(ForbiddenException::class);

        try {
            $this->callAdapter(
                $element,
                [$allowedOwner, $refusedOwner],
                remainingRelations: [],
                securityService: $this->makeSecurityService(denied: [self::OWNER_ID + 1 => ['save']])
            );
        } finally {
            $this->assertSame([$element], $allowedOwner->getPublisher());
            $this->assertSame(0, $allowedOwner->getSaveCount());
            $this->assertSame([$element], $refusedOwner->getPublisher());
            $this->assertSame(0, $refusedOwner->getSaveCount());
        }
    }

    /**
     * Regression: a refused owner to add must also stop the removals of the same edit.
     *
     * @throws Exception
     */
    public function testRefusedOwnerToAddLeavesTheRemovalOfAnotherOwnerUntouched(): void
    {
        $element = $this->makeElement(ownerIds: [self::OWNER_ID]);
        $removedOwner = $this->makeOwner($this->makeManyToMany(mandatory: false), [$element]);
        $refusedOwner = $this->makeOwner($this->makeManyToMany(mandatory: false), [], id: self::OWNER_ID + 1);

        $this->expectException(ForbiddenException::class);

        try {
            $this->callAdapter(
                $element,
                [$removedOwner, $refusedOwner],
                remainingRelations: [['id' => self::OWNER_ID + 1]],
                securityService: $this->makeSecurityService(denied: [self::OWNER_ID + 1 => ['save']])
            );
        } finally {
            $this->assertSame([$element], $removedOwner->getPublisher());
            $this->assertSame(0, $removedOwner->getSaveCount());
            $this->assertSame(0, $refusedOwner->getSaveCount());
        }
    }

    /**
     * @throws Exception
     */
    public function testPublishedOwnerNeedsPublishPermission(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);

        $this->expectException(ForbiddenException::class);

        try {
            $this->callAdapter(
                $element,
                $owner,
                remainingRelations: [['id' => self::OWNER_ID]],
                securityService: $this->makeSecurityService(denied: [self::OWNER_ID => ['publish']])
            );
        } finally {
            $this->assertSame([], $owner->getPublisher());
            $this->assertSame(0, $owner->getSaveCount());
        }
    }

    /**
     * @throws Exception
     */
    public function testUnpublishedOwnerNeedsOnlySavePermission(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), [], published: false);

        $this->callAdapter(
            $element,
            $owner,
            remainingRelations: [['id' => self::OWNER_ID]],
            securityService: $this->makeSecurityService(denied: [self::OWNER_ID => ['publish']])
        );

        $this->assertSame([$element], $owner->getPublisher());
        $this->assertSame(1, $owner->getSaveCount());
    }

    /**
     * Replacing the owner with one which does not exist must not unlink the current owner.
     *
     * @throws Exception
     */
    public function testMissingOwnerToAddIsRefusedAndNoOwnerIsWritten(): void
    {
        $element = $this->makeElement(ownerIds: [self::OWNER_ID]);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), [$element]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The target with ID 21 of field "reverse" cannot be stored');

        try {
            $this->callAdapter($element, $owner, remainingRelations: [['id' => self::OWNER_ID + 1]]);
        } finally {
            $this->assertSame([$element], $owner->getPublisher(), 'the owner must keep its relation');
            $this->assertSame(0, $owner->getSaveCount(), 'the owner must not be saved');
        }
    }

    /**
     * @throws Exception
     */
    public function testPermissionIsCheckedForThePassedUser(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $checks = [];
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'hasElementPermission' => static function (
                mixed $checked,
                UserInterface $user,
                string $permission
            ) use (&$checks, $owner): void {
                $checks[] = [$checked === $owner, $user->getId(), $permission];
            },
        ]);

        $this->callAdapter(
            $element,
            $owner,
            remainingRelations: [['id' => self::OWNER_ID]],
            securityService: $securityService
        );

        $this->assertSame([[true, self::USER_ID, 'save'], [true, self::USER_ID, 'publish']], $checks);
    }

    /**
     * @throws Exception
     */
    public function testOwnerIsSavedAsThePassedUserNotTheCurrentUser(): void
    {
        $element = $this->makeElement(ownerIds: [self::OWNER_ID]);
        $owner = $this->makeOwner($this->makeManyToMany(mandatory: false), [$element]);
        $otherOwner = $this->makeOwner($this->makeManyToMany(mandatory: false), [], self::OWNER_ID + 1);
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => static function (): never {
                throw new UserNotFoundException();
            },
        ]);

        $this->callAdapter(
            $element,
            [$owner, $otherOwner],
            remainingRelations: [['id' => self::OWNER_ID + 1]],
            securityService: $securityService
        );

        $this->assertSame(1, $owner->getSaveCount());
        $this->assertSame(self::USER_ID, $owner->getUserModification());
        $this->assertSame(1, $otherOwner->getSaveCount());
        $this->assertSame(self::USER_ID, $otherOwner->getUserModification());
    }

    public function testAdapterIsMarkedAsRemoteStorage(): void
    {
        $this->assertTrue(
            is_subclass_of(ReverseObjectRelationAdapter::class, RemoteStorageDataInterface::class),
            'select options lookup and draft saves skip the reverse relation only through this marker'
        );
    }

    /**
     * @throws Exception
     */
    public function testObjectOfAnotherClassIsRejectedAndNotWritten(): void
    {
        $element = $this->makeElement(ownerIds: []);
        $otherClassObject = $this->makeOwner($this->makeManyToMany(mandatory: false), []);
        $otherClassObject->setClassName('Other');

        $this->expectException(ValidationException::class);

        try {
            $this->callAdapter(
                $element,
                $otherClassObject,
                remainingRelations: [['id' => self::OWNER_ID]]
            );
        } finally {
            $this->assertSame([], $otherClassObject->getPublisher());
            $this->assertSame(0, $otherClassObject->getSaveCount());
        }
    }

    protected function _after(): void
    {
        RuntimeCache::getInstance()->offsetUnset(self::ELEMENT_CACHE_KEY);
        RuntimeCache::getInstance()->offsetUnset('object_99');
    }

    /**
     * @param array<int, string[]> $denied the permissions refused per owner id
     */
    private function makeSecurityService(array $denied): SecurityServiceInterface
    {
        return $this->makeEmpty(SecurityServiceInterface::class, [
            'hasElementPermission' => static function (
                Concrete $element,
                UserInterface $user,
                string $permission
            ) use ($denied): void {
                if (in_array($permission, $denied[$element->getId()] ?? [], true)) {
                    throw new ForbiddenException();
                }
            },
        ]);
    }

    private function makeAdvancedObjectRelation(): AdvancedManyToManyObjectRelation
    {
        return (new AdvancedManyToManyObjectRelation())
            ->setName(self::OWNER_FIELD)
            ->setColumns([['key' => 'note', 'label' => 'note', 'type' => 'text']]);
    }

    private function makeManyToOne(bool $mandatory): ManyToOneRelation
    {
        return (new ManyToOneRelation())->setName(self::OWNER_FIELD)->setMandatory($mandatory)->setObjectsAllowed(true);
    }

    private function makeManyToMany(bool $mandatory): ManyToManyObjectRelation
    {
        return (new ManyToManyObjectRelation())->setName(self::OWNER_FIELD)->setMandatory($mandatory);
    }

    private function makeMixedManyToMany(bool $mandatory): ManyToManyRelation
    {
        return (new ManyToManyRelation())
            ->setName(self::OWNER_FIELD)
            ->setMandatory($mandatory)
            ->setObjectsAllowed(true)
            ->setAssetsAllowed(true);
    }

    /**
     * The owner field's validation resolves metadata entries through the runtime cache.
     */
    private function makeCachedObject(int $id): Concrete
    {
        $object = $this->makeEmpty(Concrete::class, ['getId' => $id]);
        RuntimeCache::set('object_' . $id, $object);

        return $object;
    }

    private function makeLazyRelated(): ManyToManyObjectRelation
    {
        return (new ManyToManyObjectRelation())->setName('related');
    }

    private function makeMandatoryTitle(): Input
    {
        return (new Input())->setName('title')->setMandatory(true);
    }

    private function makeOwnerClass(Data $ownerField): ClassDefinition
    {
        return (new ClassDefinition())->setId('owner')->addFieldDefinition(self::OWNER_FIELD, $ownerField);
    }

    /**
     * @throws Exception
     */
    /**
     * @param int[] $ownerIds
     */
    private function makeElement(array $ownerIds = [self::OWNER_ID]): Concrete
    {
        return $this->makeEmpty(Concrete::class, [
            'getId' => self::ELEMENT_ID,
            'getRelationData' => array_map(static fn (int $id): array => ['dest_id' => $id, 'id' => $id], $ownerIds),
        ]);
    }

    private function makeOwner(
        Data $ownerField,
        mixed $currentValue,
        int $id = self::OWNER_ID,
        bool $published = true
    ): ReverseRelationOwnerTestObject {
        $owner = new ReverseRelationOwnerTestObject();
        $owner->setId($id);
        $owner->setPublished($published);
        $owner->setClassName(self::OWNER_CLASS);
        $owner->setClass($this->makeOwnerClass($ownerField));
        $owner->setPublisher($currentValue);

        return $owner;
    }

    /**
     * @param array<int, array{id: int}> $remainingRelations the reverse relation entries after the edit
     *
     * @throws Exception
     */
    private function callAdapter(
        Concrete $element,
        Concrete|array $owners,
        array $remainingRelations,
        ?SecurityServiceInterface $securityService = null,
        bool $elementSaved = true,
        ?LoggerInterface $logger = null,
        ?DataObjectServiceResolverInterface $dataObjectServiceResolver = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        bool $inAdmin = false
    ): OwnerWriteSubscriber {
        $owners = is_array($owners) ? $owners : [$owners];
        $ownersById = [];
        foreach ($owners as $owner) {
            $ownersById[$owner->getId()] = $owner;
        }

        $concreteObjectResolver = $this->makeEmpty(ConcreteObjectResolverInterface::class, [
            'getById' => static fn (int $id): ?Concrete => $ownersById[$id] ?? null,
        ]);
        $dataObjectServiceResolver ??= $this->makeEmpty(DataObjectServiceResolverInterface::class, [
            'useInheritedValues' => static fn (bool $inherit, callable $fn, array $args = []): mixed
                => $fn(...$args),
        ]);
        $adapter = new ReverseObjectRelationAdapter(
            $this->makeEmpty(ClassDefinitionResolverInterface::class, ['getByName' => $owners[0]->getClass()]),
            $concreteObjectResolver,
            $logger ?? $this->makeEmpty(LoggerInterface::class),
            $this->makeEmpty(RelationDataServiceInterface::class, ['getSetterData' => $remainingRelations]),
            $ownerWriteQueue = new OwnerWriteQueue(),
            new OwnerSaveValidator(
                $concreteObjectResolver,
                $dataObjectServiceResolver,
                $eventDispatcher ?? new EventDispatcher(),
                $this->makeEmpty(PimcoreResolverInterface::class, ['inAdmin' => $inAdmin]),
                $securityService ?? $this->makeEmpty(SecurityServiceInterface::class, [
                    'getCurrentUser' => $this->makeEmpty(UserInterface::class, ['getId' => 1]),
                ])
            ),
            new TargetRefusalService()
        );
        $subscriber = new OwnerWriteSubscriber($ownerWriteQueue);

        // the owner field's validation resolves metadata entries through the runtime cache
        RuntimeCache::set(self::ELEMENT_CACHE_KEY, $element);

        $fieldDefinition = (new ReverseObjectRelation())
            ->setName('reverse')
            ->setOwnerClassName(self::OWNER_CLASS)
            ->setOwnerFieldName(self::OWNER_FIELD);

        $adapter->getDataForSetter(
            $element,
            $fieldDefinition,
            'reverse',
            ['reverse' => $remainingRelations],
            $this->makeEmpty(UserInterface::class, ['getId' => self::USER_ID])
        );
        if ($elementSaved) {
            $subscriber->onSaved(new DataObjectEvent($element));
        }

        return $subscriber;
    }
}
