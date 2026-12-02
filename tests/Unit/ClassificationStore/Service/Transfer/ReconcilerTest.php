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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Transfer;

use const JSON_THROW_ON_ERROR;
use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\CollectionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\CollRelationRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\GroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyGroupRelationRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyWriteResult;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\LabelLocaleMapRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\StoreRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\SubGroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Configuration\ImportReport;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Configuration\ImportReportLabelColumn;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Configuration\ImportReportLabelProposal;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyRelationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyTypeEngineFitResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\SearchIndexRemapTriggerInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyDiagnostics;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyRefusals;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyReport;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactAssignmentEntry;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactBuilderInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactDocument;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactDuplicator;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactEntryMapper;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactEntryWriter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactKeyEntry;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactLabelWriter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactLabelWriterInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactParser;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactRelationWriter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactTargetMatcher;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\IdentifierGeneratorInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnBinder;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnBinderInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnBinding;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnBindings;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnInference;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelPersisterInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\Reconciler;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ScopedCollectionRelation;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ScopedKeyAssignment;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\StoreMemberPurger;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\StoreTransferService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ApplyOutcome;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactField;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ConflictException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\InMemoryKeyLocalizationResolver;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\CollectionGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use ReflectionMethod;
use ReflectionParameter;
use function array_filter;
use function array_intersect;
use function array_map;
use function array_values;
use function implode;
use function json_encode;
use function mb_strtolower;
use function sprintf;

/**
 * Apply creates, updates and adopts, and never deletes. The repositories are mocked, so what each
 * test asserts on is the set of writes the reconciler asked for - a write that was not asked for is
 * one no model ever saw.
 *
 * @internal
 */
final class ReconcilerTest extends Unit
{
    private const int STORE_ID = 1;

    private const int GROUP_ID = 41;

    private const int KEY_ID = 51;

    private const int COLLECTION_ID = 31;

    private const string STORE_IDENTIFIER = '01STORE';

    private const string GROUP_IDENTIFIER = '01GROUP';

    private const string KEY_IDENTIFIER = '01KEY';

    private const string SUB_GROUP_IDENTIFIER = '01SUBGROUP';

    private const string COLLECTION_IDENTIFIER = '01COLLECTION';

    private const string GROUP_NAME = 'Measurements';

    private const string GROUP_ENTRY_LABEL = 'group "Measurements"';

    /**
     * The identifier of a store that is not the one the fixture file describes, which is what makes
     * an import of that file into it a duplicate.
     */
    private const string FOREIGN_STORE_IDENTIFIER = '01ELSEWHERE';

    private const string GENERATED_IDENTIFIER = '01GENERATED%d';

    private const string OTHER_GROUP_NAME = 'Logistics';

    private const string OTHER_GROUP_LABEL = 'group "Logistics"';

    private const string DELETE = 'delete';

    private const string KEY_NAME = 'weight';

    private const string GROUP_WRITE = 'group:%s:%s';

    private const string ASSIGNMENT_WRITE = 'assignment:%s:%s';

    private const string INDEXED_MEMBER = 'indexed';

    private const string KEY_DEFINITION = '{"fieldtype":"input","title":"Weight"}';

    private const string BOUND_LABEL_COLUMN = 'DESCRIPTION_DE';

    private const string FOREIGN_LABEL_COLUMN = 'Spalte 4';

    private const string GERMAN_GROUP_TITLE = 'Abmessungen';

    /**
     * The mark the trigger answers the apply with, non-zero so that a test can tell the apply took
     * its notes back to the mark it read rather than to the beginning of the request.
     */
    private const int NOTE_MARK = 7;

    /**
     * @var list<string>
     */
    private array $writes = [];

    /**
     * The label rows the apply wrote, as entity type, row id, language and title.
     *
     * @var list<string>
     */
    private array $labelWrites = [];

    /**
     * @var list<KeyGroupRelation>
     */
    private array $savedAssignments = [];

    /**
     * The writes and the locks in the order the apply reached them, so that a test can assert which
     * came first. `$writes` stays what was written; the locks are not writes.
     *
     * @var list<string>
     */
    private array $steps = [];

    /**
     * Whether each probe of the groups a key is assigned to was asked for under a lock.
     *
     * @var list<bool>
     */
    private array $disableProbesHeld = [];

    /**
     * What the apply asked of the search index remap trigger, in order, so that a test can assert
     * whether it took its own notes back and what mark it took them back to.
     *
     * @var list<string>
     */
    private array $noteCalls = [];

    /**
     * Whether a transaction is open on the connection, which is both what tells the apply whose
     * transaction it is and what tells it there is still one to roll back.
     */
    private bool $transactionActive = false;

    /**
     * The identifier is what matches, so a renamed row is updated rather than duplicated.
     */
    public function testAnIdentifierHitUpdatesTheRowItNames(): void
    {
        $reconciler = $this->createReconciler(
            groups: [$this->createGroup(self::GROUP_IDENTIFIER, 'Old name')]
        );

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), false);

        $this->assertSame(1, $report->getCount(ApplyOutcome::UPDATED));
        $this->assertSame(0, $report->getCount(ApplyOutcome::ADOPTED));
        $this->assertSame(
            [sprintf('group "%s"', self::GROUP_NAME)],
            $report->getNamed(ApplyOutcome::UPDATED)
        );
        $this->assertContains(
            sprintf(self::GROUP_WRITE, self::GROUP_IDENTIFIER, self::GROUP_NAME),
            $this->writes
        );
    }

    /**
     * A row that carries no identifier is the only row a name may match, and the file's identifier
     * is stamped onto it. That is the third category beside created and updated.
     */
    public function testANullIdentifierNameHitAdoptsTheRow(): void
    {
        $reconciler = $this->createReconciler(
            groups: [$this->createGroup(null, self::GROUP_NAME)]
        );

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), false);

        $this->assertSame(1, $report->getCount(ApplyOutcome::ADOPTED));
        $this->assertSame(0, $report->getCount(ApplyOutcome::UPDATED));
        $this->assertSame([sprintf('group "%s"', self::GROUP_NAME)], $report->getNamed(ApplyOutcome::ADOPTED));
        $this->assertContains(
            sprintf(self::GROUP_WRITE, self::GROUP_IDENTIFIER, self::GROUP_NAME),
            $this->writes
        );
    }

    public function testAnEntryTheTargetDoesNotCarryIsCreated(): void
    {
        $reconciler = $this->createReconciler();

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), false);

        // the group, the key and the assignment between them; the store already matched
        $this->assertSame(3, $report->getCount(ApplyOutcome::CREATED));
        $this->assertContains(
            sprintf(self::GROUP_WRITE, self::GROUP_IDENTIFIER, self::GROUP_NAME),
            $this->writes
        );
        $this->assertContains(
            sprintf('key:%s:%s', self::KEY_IDENTIFIER, self::KEY_NAME),
            $this->writes
        );
    }

    /**
     * Create or update, never delete: a group and an assignment the store carries and the file does
     * not are named in the report and nothing is written for them.
     */
    public function testWhatTheStoreCarriesAndTheFileDoesNotIsNamedAndLeftInPlace(): void
    {
        $extraGroup = $this->createGroup('01OTHERGROUP', self::OTHER_GROUP_NAME, id: 42);
        $extraAssignment = $this->createAssignment('01OTHERGROUP', '01OTHERKEY', groupId: 42, keyId: 52);

        $reconciler = $this->createReconciler(
            groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME), $extraGroup],
            keyAssignments: [$extraAssignment]
        );

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), false);

        $this->assertSame(2, $report->getCount(ApplyOutcome::TARGET_ONLY));
        $this->assertSame(
            [self::OTHER_GROUP_LABEL, 'key assignment "01OTHERGROUP -> 01OTHERKEY"'],
            $report->getNamed(ApplyOutcome::TARGET_ONLY)
        );
        $this->assertNotContains('group:01OTHERGROUP:Logistics', $this->writes);
    }

    /**
     * The name of a row that already carries another identifier is not adoptable, and writing a
     * sibling beside it would be a guess: the entry is skipped and named, the stored row is left
     * exactly as it was, an assignment naming the skipped group is skipped with it, and everything
     * else commits. None of it is a conflict.
     */
    public function testANameTakenByARowWithAnotherIdentifierIsSkippedAndTheRestCommits(): void
    {
        $stored = $this->createGroup('01DIFFERENT', self::GROUP_NAME);
        $reconciler = $this->createReconciler(
            groups: [$stored],
            connection: $this->createConnection(false)
        );

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), false);

        $this->assertFalse($report->hasConflicts(), implode(' ', $report->getNamed(ApplyOutcome::CONFLICT)));
        $this->assertSame(
            [
                'group "Measurements": the target holds the name under another identifier than the file gives it',
                'key assignment "01GROUP -> 01KEY": it names "01GROUP", which this apply skipped',
            ],
            $report->getNamed(ApplyOutcome::SKIPPED)
        );
        $this->assertSame(['key:01KEY:weight'], $this->writes);
        $this->assertSame('01DIFFERENT', $stored->getIdentifier());
        $this->assertSame(['beginTransaction', 'holdGroups:1', 'key:01KEY:weight', 'commit'], $this->steps);
    }

    /**
     * An entry whose identifier the target does not carry is new and is created at every level, by
     * identifier and by name: nothing is reported as skipped for being absent.
     */
    public function testAnEntryWhoseIdentifierIsAbsentFromTheTargetIsCreated(): void
    {
        $report = $this->createReconciler(
            groups: [$this->createGroup('01UNRELATED', self::OTHER_GROUP_NAME)],
            subGroups: [$this->createSubGroup('01UNRELATEDSUB', 'Other')],
            collections: [$this->createCollection('01UNRELATEDCOLLECTION', 'Elsewhere')]
        )->apply(
            $this->createDocument([
                'subGroups' => [
                    ['identifier' => self::SUB_GROUP_IDENTIFIER, 'name' => 'Dimensions', 'description' => null],
                ],
                'collections' => [
                    ['identifier' => self::COLLECTION_IDENTIFIER, 'name' => 'Tools', 'description' => null],
                ],
            ]),
            $this->createStore(),
            false
        );

        $this->assertSame(0, $report->getCount(ApplyOutcome::SKIPPED));
        $this->assertFalse($report->hasConflicts());
        $this->assertContains(sprintf(self::GROUP_WRITE, self::GROUP_IDENTIFIER, self::GROUP_NAME), $this->writes);
        $this->assertContains('subGroup:' . self::SUB_GROUP_IDENTIFIER . ':Dimensions', $this->writes);
        $this->assertContains('collection:' . self::COLLECTION_IDENTIFIER . ':Tools', $this->writes);
    }

    /**
     * Keys are outside the skip rule: key names are not unique per store, so a file key whose
     * identifier is absent is created beside a stored key of the same name, which is target only.
     */
    public function testAKeyOfTheSameNameUnderAnotherIdentifierIsCreatedBesideTheStoredOne(): void
    {
        $report = $this->createReconciler(
            enabledKeys: [$this->createKey('01OTHERKEY', self::KEY_NAME, true, id: 99)],
            groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME)]
        )->apply($this->createDocument(), $this->createStore(), false);

        $this->assertSame(0, $report->getCount(ApplyOutcome::SKIPPED));
        $this->assertContains('key:' . self::KEY_IDENTIFIER . ':' . self::KEY_NAME, $this->writes);
        $this->assertContains('assignment:' . self::GROUP_IDENTIFIER . ':' . self::KEY_IDENTIFIER, $this->writes);
        $this->assertSame(['key "weight"'], $report->getNamed(ApplyOutcome::TARGET_ONLY));
    }

    /**
     * A file naming one name under two identifiers is a broken file, not target drift: still a
     * conflict, and the apply rolls back.
     */
    public function testAFileNamingTwoGroupsTheSameWayIsStillAConflictAndRollsBack(): void
    {
        $document = $this->createDocument([
            'groups' => [
                ['identifier' => self::GROUP_IDENTIFIER, 'name' => self::GROUP_NAME, 'description' => null],
                ['identifier' => '01OTHERGROUP', 'name' => 'measurements', 'description' => null],
            ],
        ]);

        $report = $this->createReconciler(connection: $this->createConnection(false))
            ->apply($document, $this->createStore(), false);

        $this->assertSame(1, $report->getCount(ApplyOutcome::CONFLICT));
        $this->assertSame(0, $report->getCount(ApplyOutcome::SKIPPED));
        $this->assertContains('rollBack', $this->steps);
        $this->assertNotContains('commit', $this->steps);
    }

    /**
     * An endpoint that exists in neither the file nor the store stays a conflict, skipped endpoints
     * being the only ones a relation is let go of.
     */
    public function testAnAssignmentNamingAnEndpointOfNeitherFileNorStoreIsStillAConflict(): void
    {
        $document = $this->createDocument([
            'keyGroupRelations' => [$this->createAssignmentEntry(['group' => '01MISSING'])],
        ]);

        $report = $this->createReconciler()->apply($document, $this->createStore(), false);

        $this->assertSame(1, $report->getCount(ApplyOutcome::CONFLICT));
        $this->assertSame(0, $report->getCount(ApplyOutcome::SKIPPED));
    }

    /**
     * A store this apply creates holds no row that predates it, so nothing is skipped in it and
     * every row is written with the identifier the file gives it.
     */
    public function testIntoAStoreThisApplyCreatesNothingIsSkippedAndEveryIdentifierIsTheFiles(): void
    {
        $report = $this->createReconciler(groups: [$this->createGroup('01DIFFERENT', self::GROUP_NAME)])->apply(
            $this->createDocument([
                'subGroups' => [
                    ['identifier' => self::SUB_GROUP_IDENTIFIER, 'name' => 'Dimensions', 'description' => null],
                ],
                'collections' => [
                    ['identifier' => self::COLLECTION_IDENTIFIER, 'name' => 'Tools', 'description' => null],
                ],
            ]),
            null,
            false
        );

        $this->assertSame(0, $report->getCount(ApplyOutcome::SKIPPED));
        $this->assertFalse($report->hasConflicts());
        $this->assertSame(
            [
                'store:01STORE:ETIM:The ETIM classification',
                'subGroup:' . self::SUB_GROUP_IDENTIFIER . ':Dimensions',
                'collection:' . self::COLLECTION_IDENTIFIER . ':Tools',
                'group:' . self::GROUP_IDENTIFIER . ':' . self::GROUP_NAME,
                'key:' . self::KEY_IDENTIFIER . ':' . self::KEY_NAME,
                'assignment:' . self::GROUP_IDENTIFIER . ':' . self::KEY_IDENTIFIER,
            ],
            $this->writes
        );
    }

    /**
     * One rule, both doors: the store-scoped import of a file describing its own store and the
     * console apply reach the one reconciler, and the one mode its signature carries is off for
     * both, so one document over one target state is decided identically through them.
     */
    public function testBothDoorsTakeTheSameDecisionsWithTheOneModeOff(): void
    {
        $this->assertSame(
            ['document', 'store', 'dryRun', 'replace', 'onDecision'],
            array_map(
                static fn (ReflectionParameter $parameter): string => $parameter->getName(),
                (new ReflectionMethod(Reconciler::class, 'apply'))->getParameters()
            )
        );

        $json = json_encode($this->createArtifact(), JSON_THROW_ON_ERROR);
        $counts = [];
        foreach ([true, false] as $storeScoped) {
            $this->writes = [];
            $service = $this->createTransferService(
                $this->createReconciler(groups: [$this->createGroup('01DIFFERENT', self::GROUP_NAME)])
            );

            if ($storeScoped) {
                $report = $service->importStore(self::STORE_ID, $json);
                $counts[] = [
                    $report->getCreated(),
                    $report->getSkipped(),
                    $report->getSkippedEntries(),
                    $report->isReplaced(),
                ];

                continue;
            }

            $report = $service->applyArtifact($json, false);
            $counts[] = [
                $report->getCount(ApplyOutcome::CREATED),
                $report->getCount(ApplyOutcome::SKIPPED),
                $report->getNamed(ApplyOutcome::SKIPPED),
                false,
            ];
        }

        $this->assertSame($counts[0], $counts[1]);
        $this->assertSame(2, $counts[0][1]);
    }

    /**
     * A file describing another store is imported as a duplicate: the target is emptied, every
     * member is created under an identifier this installation handed out, and the file's own
     * identifiers appear nowhere in what was written.
     */
    public function testAFileFromAnotherStoreIsDuplicatedIntoTheTargetAndReplacesIt(): void
    {
        $json = json_encode($this->createArtifact(), JSON_THROW_ON_ERROR);
        $service = $this->createTransferService(
            $this->createReconciler(groups: [$this->createGroup('01DIFFERENT', self::OTHER_GROUP_NAME)]),
            $this->createStore(self::FOREIGN_STORE_IDENTIFIER)
        );

        $report = $service->importStore(self::STORE_ID, $json);

        $this->assertTrue($report->isReplaced());
        $this->assertSame(1, $report->getRemoved());
        $this->assertSame([self::OTHER_GROUP_LABEL], $report->getRemovedEntries());
        // the replaced row is removed, not left in place, so nothing is target only any more
        $this->assertSame([], $report->getTargetOnlyEntries());
        $this->assertContains(self::GROUP_ENTRY_LABEL, $report->getCreatedEntries());
        $this->assertContains(sprintf('groupDelete:%d', self::GROUP_ID), $this->writes);
        $this->assertNotContains(
            sprintf(self::GROUP_WRITE, self::GROUP_IDENTIFIER, self::GROUP_NAME),
            $this->writes
        );
        $this->assertContains(
            sprintf(self::GROUP_WRITE, sprintf(self::GENERATED_IDENTIFIER, 1), self::GROUP_NAME),
            $this->writes
        );
    }

    /**
     * The same file applied twice gives the same store: the second run takes out what the first one
     * wrote and writes it again, rather than leaving two copies of every entry.
     */
    public function testImportingTheSameForeignFileTwiceGivesTheSameStore(): void
    {
        $json = json_encode($this->createArtifact(), JSON_THROW_ON_ERROR);
        $reports = [];

        foreach ([[], [$this->createGroup('01FIRSTRUN', self::GROUP_NAME)]] as $groups) {
            $this->writes = [];
            $service = $this->createTransferService(
                $this->createReconciler(groups: $groups),
                $this->createStore(self::FOREIGN_STORE_IDENTIFIER)
            );
            $reports[] = $service->importStore(self::STORE_ID, $json);
        }

        $this->assertSame($reports[0]->getCreatedEntries(), $reports[1]->getCreatedEntries());
        $this->assertSame(0, $reports[0]->getRemoved());
        $this->assertSame(1, $reports[1]->getRemoved());
        $this->assertSame(0, $reports[1]->getSkipped());
    }

    /**
     * A dry run of a replace reports every row it would take out and writes none of it, which is
     * what the warning in front of the operator is built from.
     */
    public function testADryRunOfAReplaceReportsWhatWouldBeRemovedAndWritesNothing(): void
    {
        $json = json_encode($this->createArtifact(), JSON_THROW_ON_ERROR);
        $service = $this->createTransferService(
            $this->createReconciler(groups: [$this->createGroup('01DIFFERENT', self::OTHER_GROUP_NAME)]),
            $this->createStore(self::FOREIGN_STORE_IDENTIFIER)
        );

        $report = $service->importStore(self::STORE_ID, $json, true);

        $this->assertTrue($report->isReplaced());
        $this->assertSame(1, $report->getRemoved());
        $this->assertSame([self::OTHER_GROUP_LABEL], $report->getRemovedEntries());
        $this->assertContains(self::GROUP_ENTRY_LABEL, $report->getCreatedEntries());
        $this->assertSame([], $this->writes);
    }

    /**
     * A key whose type the engine cannot hold is refused as a reported conflict, so the apply
     * answers 409 and never reaches the key save that would raise it as a failed save - a real run
     * rolls its transaction back, and a dry run answers the same.
     */
    public function testAKeyTypeTheEngineCannotHoldIsRefusedAsAConflictInBothModes(): void
    {
        foreach ([false, true] as $dryRun) {
            $this->writes = [];
            $connection = $this->createMock(Connection::class);
            $connection->method('isTransactionActive')->willReturn(false);
            $connection->expects($dryRun ? $this->never() : $this->once())->method('rollBack');
            $connection->expects($this->never())->method('commit');

            $entry = $this->createKeyEntry(enabled: true);
            $entry['type'] = 'geopoint';
            $entry['definition'] = ['fieldtype' => 'geopoint'];
            $json = json_encode($this->createArtifact(['keys' => [$entry]]), JSON_THROW_ON_ERROR);
            $service = $this->createTransferService(
                $this->createReconciler(connection: $connection, keyTypeEngineFit: $this->createEngineFit('eav')),
                $this->createStore()
            );

            try {
                $service->importStore(self::STORE_ID, $json, $dryRun);
                $this->fail('A key the engine cannot hold must be refused.');
            } catch (ConflictException $e) {
                $this->assertSame(409, $e->getStatusCode());
                $this->assertStringContainsString('key "weight"', $e->getMessage());
                $this->assertStringContainsString('geopoint', $e->getMessage());
                $this->assertStringContainsString('eav', $e->getMessage());
            }

            // the sections before the keys were written inside the transaction the rollback took back
            $this->assertNotContains(sprintf('key:%s:%s', self::KEY_IDENTIFIER, self::KEY_NAME), $this->writes);
        }
    }

    /**
     * A key of a withdrawn type, or wrapping a delegate no key is defined with, is refused as a
     * reported conflict before the engine is asked: 409 in both modes, one rollback, no key write.
     */
    public function testAWithdrawnKeyTypeAndAnUnacceptableDelegateAreRefusedAsConflictsInBothModes(): void
    {
        $cases = [
            'withdrawn' => ['consent', [], 'withdrawn as a key type'],
            'delegate' => ['encryptedField', ['delegateDatatype' => 'urlSlug'], 'urlSlug'],
        ];

        foreach ($cases as [$type, $extraDefinition, $expected]) {
            foreach ([false, true] as $dryRun) {
                $this->writes = [];
                $connection = $this->createMock(Connection::class);
                $connection->method('isTransactionActive')->willReturn(false);
                $connection->expects($dryRun ? $this->never() : $this->once())->method('rollBack');
                $connection->expects($this->never())->method('commit');

                $entry = $this->createKeyEntry(enabled: true);
                $entry['type'] = $type;
                $entry['definition'] = ['fieldtype' => $type] + $extraDefinition;
                $json = json_encode($this->createArtifact(['keys' => [$entry]]), JSON_THROW_ON_ERROR);
                $service = $this->createTransferService(
                    $this->createReconciler(connection: $connection, keyTypeEngineFit: $this->createTypeFit()),
                    $this->createStore()
                );

                try {
                    $service->importStore(self::STORE_ID, $json, $dryRun);
                    $this->fail('A key the type rules refuse must be refused.');
                } catch (ConflictException $e) {
                    $this->assertSame(409, $e->getStatusCode());
                    $this->assertStringContainsString('key "weight"', $e->getMessage());
                    $this->assertStringContainsString($expected, $e->getMessage());
                }

                $this->assertNotContains(sprintf('key:%s:%s', self::KEY_IDENTIFIER, self::KEY_NAME), $this->writes);
            }
        }
    }

    /**
     * The type rules answer for the fixture's names: `consent` is withdrawn and `urlSlug` is no delegate.
     */
    private function createTypeFit(): KeyTypeEngineFitResolverInterface
    {
        return $this->makeEmpty(KeyTypeEngineFitResolverInterface::class, [
            'findWithdrawnTypes' => static fn (array $types): array => array_values(
                array_intersect($types, ['consent'])
            ),
            'findDelegateThatIsNotAKeyType' => static fn (?string $delegate): ?string => $delegate === 'urlSlug'
                ? $delegate
                : null,
        ]);
    }

    /**
     * What the operator is shown before the import is what the import then does: the dry run and the
     * real apply of one file into one store answer the same four statements about a replace.
     */
    public function testADryRunAndARealReplaceAnswerTheSameStatementsAboutTheRemoval(): void
    {
        $json = json_encode($this->createArtifact(), JSON_THROW_ON_ERROR);
        $reports = [];

        foreach ([true, false] as $dryRun) {
            $service = $this->createTransferService(
                $this->createReconciler(groups: [$this->createGroup('01DIFFERENT', self::OTHER_GROUP_NAME)]),
                $this->createStore(self::FOREIGN_STORE_IDENTIFIER)
            );
            $reports[] = $service->importStore(self::STORE_ID, $json, $dryRun);
        }

        [$dry, $real] = $reports;
        $this->assertSame($real->isReplaced(), $dry->isReplaced());
        $this->assertSame($real->getRemoved(), $dry->getRemoved());
        $this->assertSame($real->getRemovedEntries(), $dry->getRemovedEntries());
        $this->assertSame($real->isStoredValuesRemoved(), $dry->isStoredValuesRemoved());
        $this->assertTrue($real->isStoredValuesRemoved());
    }

    /**
     * The engine answers for the one type of the fixture and for no other.
     */
    private function createEngineFit(string $engine): KeyTypeEngineFitResolverInterface
    {
        return $this->makeEmpty(KeyTypeEngineFitResolverInterface::class, [
            'findRefusingEngine' => static fn (string $type): ?string => $type === 'geopoint' ? $engine : null,
        ]);
    }

    /**
     * The file's store entry is advisory in a duplicate: the target keeps its name, so a file whose
     * store is called something else renames nothing.
     */
    public function testAForeignFilesStoreNameDoesNotRenameTheTarget(): void
    {
        $artifact = $this->createArtifact();
        $artifact['store']['name'] = 'Something Else';
        $service = $this->createTransferService(
            $this->createReconciler(),
            $this->createStore(self::FOREIGN_STORE_IDENTIFIER)
        );

        $service->importStore(self::STORE_ID, (string) json_encode($artifact, JSON_THROW_ON_ERROR));

        foreach ($this->writes as $write) {
            $this->assertStringStartsNotWith('store:', $write);
        }
    }

    /**
     * A dry run decides what a real run decides, names it in the same lines and writes nothing.
     */
    public function testADryRunAndARealRunDecideTheSameAndTheDryRunWritesNothing(): void
    {
        $runs = [];
        foreach ([true, false] as $dryRun) {
            $this->writes = [];
            $lines = [];
            $report = $this->createReconciler(groups: [$this->createGroup('01DIFFERENT', self::GROUP_NAME)])->apply(
                $this->createDocument(),
                $this->createStore(),
                $dryRun,
                onDecision: static function (string $line) use (&$lines): void {
                    $lines[] = $line;
                }
            );
            $runs[] = [$report->getCounts(), $lines, $this->writes];
        }

        $this->assertSame($runs[0][0], $runs[1][0]);
        $this->assertSame($runs[0][1], $runs[1][1]);
        $this->assertSame([], $runs[0][2]);
        $this->assertNotSame([], $runs[1][2]);
    }

    /**
     * The same two rows the other way round. Whether a namesake is a refusal or a target-only row
     * turns on whether some other row of the level answers for the entry it shares a name with -
     * which is a fact about the level, not about the row the chunked walk reaches first. Two groups
     * called `Measurements` carrying `01GROUP` and `01DIFFERENT`, a file naming only `01GROUP`:
     * `01GROUP` is matched and the namesake is left in place, whichever of the two has the lower row
     * id. Read mid-walk, the row order alone decided it, and an unchanged import failed on the one
     * ordering.
     *
     * @dataProvider namesakeRowOrders
     */
    public function testANamesakeIsLeftInPlaceWhateverOrderTheRowsComeBackIn(bool $ownerFirst): void
    {
        $owner = $this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME, id: self::GROUP_ID);
        $namesake = $this->createGroup('01DIFFERENT', self::GROUP_NAME, id: self::GROUP_ID + 1);

        $report = $this->createReconciler(groups: $ownerFirst ? [$owner, $namesake] : [$namesake, $owner])
            ->apply($this->createDocument(), $this->createStore(), false);

        $this->assertFalse(
            $report->hasConflicts(),
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
        $this->assertSame(
            [sprintf('group "%s"', self::GROUP_NAME)],
            $report->getNamed(ApplyOutcome::TARGET_ONLY)
        );
    }

    /**
     * The same, at the collection level: the level is walked by the one shared path, so a collection
     * namesake is answered for the same way a group's is.
     *
     * @dataProvider namesakeRowOrders
     */
    public function testACollectionNamesakeIsLeftInPlaceWhateverOrderTheRowsComeBackIn(bool $ownerFirst): void
    {
        $owner = $this->createCollection(self::COLLECTION_IDENTIFIER, 'Lighting', id: self::COLLECTION_ID);
        $namesake = $this->createCollection('01DIFFERENT', 'Lighting', id: self::COLLECTION_ID + 1);

        $document = $this->createDocument([
            'collections' => [
                ['identifier' => self::COLLECTION_IDENTIFIER, 'name' => 'Lighting', 'description' => null],
            ],
        ]);

        $report = $this
            ->createReconciler(collections: $ownerFirst ? [$owner, $namesake] : [$namesake, $owner])
            ->apply($document, $this->createStore(), false);

        $this->assertFalse(
            $report->hasConflicts(),
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
        $this->assertContains('collection "Lighting"', $report->getNamed(ApplyOutcome::TARGET_ONLY));
    }

    /**
     * The owner of the file's identifier on the lower row id, and on the higher one.
     *
     * @return iterable<string, array{bool}>
     */
    public static function namesakeRowOrders(): iterable
    {
        yield 'the owner first' => [true];
        yield 'the namesake first' => [false];
    }

    /**
     * Writing `enabled = 0` deletes every assignment of the key, so a file that disables a key and
     * assigns it in the same breath is refused rather than left to drop the row it just wrote.
     */
    public function testAKeyTheFileDisablesAndAlsoAssignsIsRefused(): void
    {
        $document = $this->createDocument(['keys' => [$this->createKeyEntry(enabled: false)]]);
        $reconciler = $this->createReconciler();

        $report = $reconciler->apply($document, $this->createStore(), false);

        $this->assertTrue($report->hasConflicts());
        $this->assertStringContainsString(
            'disabled by the file and assigned by it as well',
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
    }

    /**
     * The same hazard from the other side: the file disables a key the store still assigns, and the
     * refusal names the groups that would lose it.
     */
    public function testAKeyTheFileDisablesThatTheStoreStillAssignsIsRefused(): void
    {
        $document = $this->createDocument([
            'keys' => [$this->createKeyEntry(enabled: false)],
            'keyGroupRelations' => [],
        ]);

        $reconciler = $this->createReconciler(
            enabledKeys: [$this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: true)],
            groupNamesByKeyId: [self::GROUP_NAME]
        );

        $report = $reconciler->apply($document, $this->createStore(), false);

        $this->assertTrue($report->hasConflicts());
        $this->assertStringContainsString(
            sprintf('still assigned to the group(s) "%s"', self::GROUP_NAME),
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
        $this->assertNotContains(
            sprintf('key:%s:%s', self::KEY_IDENTIFIER, self::KEY_NAME),
            $this->writes
        );
    }

    /**
     * The realistic trigger: a file that assigns a key it does not describe, applied to a target
     * where that key is soft deleted. The target row stays resolvable so the relation can name it,
     * and naming it is exactly what is refused - core's disable fires on the transition only, so
     * the row this would write is one nothing cleans up again.
     */
    public function testAnAssignmentNamingAKeyTheTargetCarriesDisabledIsRefused(): void
    {
        $document = $this->createDocument(['keys' => []]);

        $report = $this->createReconciler(
            disabledKeys: [$this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: false)]
        )->apply($document, $this->createStore(), false);

        $this->assertTrue($report->hasConflicts());
        $this->assertStringContainsString(
            'disabled in the target and the file does not enable it',
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
        $this->assertNotContains(
            sprintf(self::ASSIGNMENT_WRITE, self::GROUP_IDENTIFIER, self::KEY_IDENTIFIER),
            $this->writes
        );
    }

    /**
     * The negative case: the same file against a target whose key is enabled applies the assignment
     * as it always did, key section or no key section.
     */
    public function testAnAssignmentNamingAnEnabledKeyTheFileOmitsIsStillApplied(): void
    {
        $document = $this->createDocument(['keys' => []]);

        $report = $this->createReconciler(
            enabledKeys: [$this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: true)]
        )->apply($document, $this->createStore(), false);

        $this->assertFalse($report->hasConflicts());
        $this->assertContains(
            sprintf(self::ASSIGNMENT_WRITE, self::GROUP_IDENTIFIER, self::KEY_IDENTIFIER),
            $this->writes
        );
    }

    /**
     * A key the target carries disabled and the file enables is written enabled before the
     * assignment section is reached, so the assignment is not refused for the state the apply is
     * about to leave behind.
     */
    public function testAnAssignmentOfAKeyTheFileReEnablesIsApplied(): void
    {
        $report = $this->createReconciler(
            disabledKeys: [$this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: false)]
        )->apply($this->createDocument(), $this->createStore(), false);

        $this->assertFalse($report->hasConflicts());
        $this->assertContains(
            sprintf(self::ASSIGNMENT_WRITE, self::GROUP_IDENTIFIER, self::KEY_IDENTIFIER),
            $this->writes
        );
    }

    /**
     * An assignment may narrow the options and the units of a key, and nothing else - above all not
     * what the key stores.
     */
    public function testADefinitionOverrideOutsideTheClosedListIsRefused(): void
    {
        $document = $this->createDocument([
            'keyGroupRelations' => [
                $this->createAssignmentEntry(['definitionOverride' => ['fieldtype' => 'select']]),
            ],
        ]);

        $report = $this->createReconciler()->apply($document, $this->createStore(), false);

        $this->assertTrue($report->hasConflicts());
        $this->assertStringContainsString(
            '"fieldtype" cannot be overridden per key assignment',
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
    }

    /**
     * The sub group vocabulary is the store's own, and an assignment may only name an entry of it.
     */
    public function testASubGroupNeitherTheFileNorTheStoreCarriesIsRefused(): void
    {
        $document = $this->createDocument([
            'keyGroupRelations' => [$this->createAssignmentEntry(['subGroup' => '01MISSING'])],
        ]);

        $report = $this->createReconciler()->apply($document, $this->createStore(), false);

        $this->assertTrue($report->hasConflicts());
        $this->assertStringContainsString(
            'the sub group "01MISSING" exists neither in the file nor in the store',
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
    }

    /**
     * Every conflict is named, not the first one, and the transaction is rolled back - a file that
     * is refused leaves the store exactly as it was.
     */
    public function testTwoConflictsAreBothNamedAndNothingIsWritten(): void
    {
        $document = $this->createDocument([
            'keys' => [$this->createKeyEntry(enabled: false)],
            'keyGroupRelations' => [
                $this->createAssignmentEntry(['definitionOverride' => ['fieldtype' => 'select']]),
            ],
        ]);

        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');
        $connection->expects($this->never())->method('commit');

        $reconciler = $this->createReconciler(
            groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME)],
            disabledKeys: [$this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: false)],
            connection: $connection
        );

        $report = $reconciler->apply($document, $this->createStore(), false);

        $this->assertSame(2, $report->getCount(ApplyOutcome::CONFLICT));
        $this->assertSame([], $this->writes, 'A refused file must not ask for a single write.');
    }

    /**
     * The console command applies a configuration to an installation that does not carry the store
     * yet, which is what makes one file enough to set one up.
     */
    public function testACommandRunCreatesTheStoreTheFileNames(): void
    {
        $reconciler = $this->createReconciler();

        $report = $reconciler->apply($this->createDocument(), null, false);

        $this->assertContains(
            sprintf('store:%s:ETIM:The ETIM classification', self::STORE_IDENTIFIER),
            $this->writes
        );
        // the store itself, and then the group, the key and the assignment between them
        $this->assertSame(4, $report->getCount(ApplyOutcome::CREATED));
    }

    /**
     * A store rename survives a round trip: the file's name and description are written onto the
     * store it is applied to.
     */
    public function testTheStoreNameAndDescriptionAreWrittenFromTheFile(): void
    {
        $store = $this->createStore();
        $store->setName('Old name');

        $this->createReconciler()->apply($this->createDocument(), $store, false);

        $this->assertContains(
            sprintf('store:%s:ETIM:The ETIM classification', self::STORE_IDENTIFIER),
            $this->writes
        );
    }

    /**
     * The second run of the same file writes nothing. The comparison is required rather than an
     * optimisation: a key save stamps the modification date on every call and re-issues the
     * relation delete of a disabled key, so a blind re-write would churn rows a deploy is supposed
     * to leave alone.
     */
    public function testApplyingTheSameFileToItsOwnContentsWritesNothing(): void
    {
        $reconciler = $this->createReconciler(
            groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME)],
            enabledKeys: [$this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: true)],
            keyAssignments: [$this->createAssignment(self::GROUP_IDENTIFIER, self::KEY_IDENTIFIER)]
        );

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), false);

        $this->assertSame(0, $report->getCount(ApplyOutcome::CREATED));
        $this->assertSame(0, $report->getCount(ApplyOutcome::UPDATED));
        $this->assertSame(0, $report->getCount(ApplyOutcome::ADOPTED));
        $this->assertSame(4, $report->getCount(ApplyOutcome::MATCHED_UNCHANGED));
        $this->assertSame([], $this->writes);
    }

    /**
     * A dry run resolves no id, because it writes nothing. An entry the file itself declares is
     * still a valid reference, so the assignment that names a sub group and endpoints the file
     * creates is the creation it would be - not a refusal over entries that are right there.
     */
    public function testADryRunAcceptsAReferenceToAnEntryTheFileDeclares(): void
    {
        $document = $this->createDocument([
            'subGroups' => [
                ['identifier' => self::SUB_GROUP_IDENTIFIER, 'name' => 'Dimensions', 'description' => null],
            ],
            'keyGroupRelations' => [
                $this->createAssignmentEntry(['subGroup' => self::SUB_GROUP_IDENTIFIER]),
            ],
        ]);

        $report = $this->createReconciler()->apply($document, $this->createStore(), true);

        $this->assertFalse($report->hasConflicts(), implode(' ', $report->getNamed(ApplyOutcome::CONFLICT)));
        // the sub group, the group, the key and the assignment between them
        $this->assertSame(4, $report->getCount(ApplyOutcome::CREATED));
        $this->assertSame([], $this->writes);
    }

    /**
     * The other half of the same question: an endpoint that is in neither the file nor the store is
     * refused in a dry run as well, rather than reported as a creation no later run could make.
     */
    public function testADryRunRefusesAReferenceNothingDeclares(): void
    {
        $document = $this->createDocument([
            'keyGroupRelations' => [$this->createAssignmentEntry(['group' => '01ABSENT'])],
        ]);

        $report = $this->createReconciler()->apply($document, $this->createStore(), true);

        $this->assertTrue($report->hasConflicts());
        $this->assertStringContainsString(
            'it names "01ABSENT", which exists neither in the file nor in the store',
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
    }

    /**
     * The store's name is another store's to carry: renaming onto it is refused where
     * `StoreRepository::update()` refuses it, and reported as a conflict of the reconcile rather
     * than left to arrive as a failed save.
     */
    public function testAStoreNameAnotherStoreCarriesIsRefused(): void
    {
        $store = $this->createStore();
        $store->setName('Old name');

        $reconciler = $this->createReconciler(storeNameIsTaken: true);

        $report = $reconciler->apply($this->createDocument(), $store, false);

        $this->assertTrue($report->hasConflicts());
        $this->assertStringContainsString(
            'the name is already another store\'s',
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
        $this->assertNotContains(
            sprintf('store:%s:ETIM:The ETIM classification', self::STORE_IDENTIFIER),
            $this->writes
        );
    }

    /**
     * And the same for a sub group, whose name is unique per store: the file does not get to write
     * a second row under a name the store already carries under another identifier, and is skipped.
     */
    public function testASubGroupNameTheStoreAlreadyCarriesIsSkipped(): void
    {
        $document = $this->createDocument([
            'subGroups' => [
                ['identifier' => self::SUB_GROUP_IDENTIFIER, 'name' => 'Dimensions', 'description' => null],
            ],
        ]);

        $reconciler = $this->createReconciler(subGroupNameIsTaken: true);

        $report = $reconciler->apply($document, $this->createStore(), false);

        $this->assertFalse($report->hasConflicts());
        $this->assertStringContainsString(
            'sub group "Dimensions": the target holds the name under another identifier',
            implode(' ', $report->getNamed(ApplyOutcome::SKIPPED))
        );
        $this->assertNotContains(
            sprintf('subGroup:%s:Dimensions', self::SUB_GROUP_IDENTIFIER),
            $this->writes,
            'The entry whose name is taken must not be written.'
        );
    }

    /**
     * Two identifiers of one file under one name are the same collision seen from inside the file.
     * A real run finds the second one in the row the first one left; a dry run writes nothing, so
     * it is the run's own answer that has to refuse it - in both modes, before the apply.
     */
    public function testAFileNamingTwoSubGroupsTheSameWayIsRefused(): void
    {
        $document = $this->createDocument([
            'subGroups' => [
                ['identifier' => self::SUB_GROUP_IDENTIFIER, 'name' => 'Dimensions', 'description' => null],
                ['identifier' => '01OTHERSUBGROUP', 'name' => 'dimensions', 'description' => null],
            ],
        ]);

        $report = $this->createReconciler()->apply($document, $this->createStore(), true);

        $this->assertTrue($report->hasConflicts());
        $this->assertStringContainsString(
            'sub group "dimensions": the name is already another entry\'s in this store',
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
    }

    /**
     * A dry run reports what it would do and asks for nothing.
     */
    public function testADryRunReportsWithoutWriting(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('beginTransaction');

        $reconciler = $this->createReconciler(connection: $connection);

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), true);

        $this->assertSame(3, $report->getCount(ApplyOutcome::CREATED));
        $this->assertSame([], $this->writes);
    }

    /**
     * An assignment that leaves a per assignment field out does not write it: the model's own
     * guards gate the write on the field having been set, and the mapper sets only what the entry
     * supplies.
     */
    public function testAnOmittedPerAssignmentFieldIsNotSetOnTheRelationThatIsSaved(): void
    {
        $document = $this->createDocument([
            'keyGroupRelations' => [
                [
                    'group' => self::GROUP_IDENTIFIER,
                    'key' => self::KEY_IDENTIFIER,
                    'sorter' => 1,
                    'mandatory' => false,
                ],
            ],
        ]);

        $this->createReconciler()->apply($document, $this->createStore(), false);

        $this->assertCount(1, $this->savedAssignments);
        $this->assertFalse($this->savedAssignments[0]->isMetadataInitialized());
        $this->assertFalse($this->savedAssignments[0]->isDefinitionOverrideInitialized());
        $this->assertFalse($this->savedAssignments[0]->isSubGroupInitialized());
    }

    /**
     * An assignment the file creates seeds nothing from its key, not even under a key whose own
     * definition excludes it from the search index: `metadata` is a free-form column the entry owns
     * whole, so the explicit `metadata: null` the export writes for a NULL column stays NULL.
     *
     * @dataProvider unseededAssignmentEntryProvider
     *
     * @param array<string, mixed> $overrides
     * @param array<string, mixed>|null $expected
     */
    public function testACreatedAssignmentSeedsNothingFromItsKey(array $overrides, ?array $expected): void
    {
        $document = $this->createDocument([
            'keys' => [$this->createKeyEntryCarryingTheFlag()],
            'keyGroupRelations' => [$this->createAssignmentEntry($overrides)],
        ]);

        $this
            ->createReconciler()
            ->apply($document, $this->createStore(), false);

        $this->assertCount(1, $this->savedAssignments);
        $this->assertSame($expected, $this->savedAssignments[0]->getMetadata());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>|null}>
     */
    public static function unseededAssignmentEntryProvider(): array
    {
        return [
            'an entry the export wrote with a null metadata' => [
                ['metadata' => null],
                null,
            ],
            'an entry naming other members only' => [
                ['metadata' => ['source' => 'etim']],
                ['source' => 'etim'],
            ],
        ];
    }

    /**
     * An entry that names `indexed` stores it verbatim as the ordinary free-form member it is, and
     * it is neither refused nor stripped - which is what keeps a file exported before the member
     * stopped being reserved applying afterwards.
     *
     * @dataProvider storedVerbatimMetadataProvider
     *
     * @param array<string, mixed> $metadata
     */
    public function testAnEntryNamingTheMemberStoresItVerbatim(array $metadata): void
    {
        $document = $this->createDocument([
            'keys' => [$this->createKeyEntryCarryingTheFlag()],
            'keyGroupRelations' => [$this->createAssignmentEntry(['metadata' => $metadata])],
        ]);

        $this
            ->createReconciler()
            ->apply($document, $this->createStore(), false);

        $this->assertCount(1, $this->savedAssignments);
        $this->assertSame($metadata, $this->savedAssignments[0]->getMetadata());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function storedVerbatimMetadataProvider(): array
    {
        return [
            'the member alone' => [[self::INDEXED_MEMBER => true]],
            'the member beside another' => [['source' => 'etim', self::INDEXED_MEMBER => false]],
        ];
    }

    /**
     * An assignment the file updates writes nothing into the column either when the entry leaves
     * `metadata` out.
     */
    public function testAnUpdatedAssignmentIsNotSeeded(): void
    {
        $document = $this->createDocument([
            'keyGroupRelations' => [
                [
                    'group' => self::GROUP_IDENTIFIER,
                    'key' => self::KEY_IDENTIFIER,
                    'sorter' => 2,
                    'mandatory' => false,
                ],
            ],
        ]);

        $this
            ->createReconciler(
                groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME)],
                enabledKeys: [$this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: true)],
                keyAssignments: [$this->createAssignment(self::GROUP_IDENTIFIER, self::KEY_IDENTIFIER)]
            )
            ->apply($document, $this->createStore(), false);

        $this->assertCount(1, $this->savedAssignments);
        $this->assertFalse($this->savedAssignments[0]->isMetadataInitialized());
    }

    /**
     * A dry run writes nothing, so it seeds nothing either, and the outcome it reports is the one it
     * reported before the flag existed.
     */
    public function testADryRunSeedsNothingAndReportsTheSameOutcome(): void
    {
        $document = $this->createDocument([
            'keys' => [$this->createKeyEntryCarryingTheFlag()],
            'keyGroupRelations' => [$this->createAssignmentEntry(['metadata' => null])],
        ]);

        $report = $this
            ->createReconciler()
            ->apply($document, $this->createStore(), true);

        $this->assertSame([], $this->writes);
        $this->assertSame([], $this->savedAssignments);
        $this->assertSame(3, $report->getCount(ApplyOutcome::CREATED));
    }

    public function testAPerAssignmentFieldSuppliedAsNullIsSetOnTheRelationThatIsSaved(): void
    {
        $document = $this->createDocument([
            'keyGroupRelations' => [$this->createAssignmentEntry(['metadata' => null])],
        ]);

        $this->createReconciler()->apply($document, $this->createStore(), false);

        $this->assertCount(1, $this->savedAssignments);
        $this->assertTrue($this->savedAssignments[0]->isMetadataInitialized());
        $this->assertNull($this->savedAssignments[0]->getMetadata());
    }

    /**
     * A name is not an identity. An identifierless key called `weight` and the key that owns the
     * file's `weight` entry can both exist, so identifier ownership is resolved across the level
     * before a name may adopt anything: the owner is updated and the namesake stays target only.
     * Adopting the namesake instead would write the file's identifier onto the wrong row and skip
     * the row that already carries it.
     */
    public function testAnIdentifierlessNamesakeDoesNotTakeTheEntryOfTheRowThatOwnsItsIdentifier(): void
    {
        $owner = $this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: true);
        $owner->setTitle('Old title');
        $namesake = $this->createKey(null, self::KEY_NAME, enabled: true, id: 52);

        $reconciler = $this->createReconciler(
            groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME)],
            enabledKeys: [$owner, $namesake]
        );

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), false);

        $this->assertSame(0, $report->getCount(ApplyOutcome::ADOPTED), 'The namesake must not be adopted.');
        $this->assertSame(1, $report->getCount(ApplyOutcome::UPDATED));
        $this->assertSame([sprintf('key "%s"', self::KEY_NAME)], $report->getNamed(ApplyOutcome::UPDATED));
        $this->assertSame([sprintf('key "%s"', self::KEY_NAME)], $report->getNamed(ApplyOutcome::TARGET_ONLY));
    }

    /**
     * Key names are deliberately non-unique, so the second key of a store called `weight` is the
     * target-only row it is - not a conflict that rolls the whole import back. The refusal of a
     * name the file reuses under another identifier holds for the levels whose name is unique per
     * store, and keys are not one of them.
     */
    public function testASecondKeyUnderTheSameNameIsLeftInPlaceRatherThanRefused(): void
    {
        $reconciler = $this->createReconciler(
            groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME)],
            enabledKeys: [
                $this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: true),
                $this->createKey('01OTHERKEY', self::KEY_NAME, enabled: true, id: 52),
            ]
        );

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), false);

        $this->assertFalse(
            $report->hasConflicts(),
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
        $this->assertSame([sprintf('key "%s"', self::KEY_NAME)], $report->getNamed(ApplyOutcome::TARGET_ONLY));
    }

    /**
     * A definition the file leaves out is stored as `[]`, so the apply after it has to read `[]` as
     * the absent definition it wrote rather than as a change. Without that, deploying one file twice
     * never becomes a no-op: every run reports the key updated and saves it again.
     */
    public function testAKeyWhoseDefinitionTheFileLeavesOutIsUnchangedOnTheApplyAfterIt(): void
    {
        $entry = $this->createKeyEntry(enabled: true);
        unset($entry[ArtifactField::DEFINITION->value]);

        $stored = $this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: true);
        // what the first apply wrote for a definition the file did not carry
        $stored->setDefinition('[]');

        $reconciler = $this->createReconciler(
            groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME)],
            enabledKeys: [$stored],
            keyAssignments: [$this->createAssignment(self::GROUP_IDENTIFIER, self::KEY_IDENTIFIER)]
        );

        $report = $reconciler->apply(
            $this->createDocument(['keys' => [$entry]]),
            $this->createStore(),
            false
        );

        $this->assertSame(0, $report->getCount(ApplyOutcome::UPDATED));
        $this->assertSame(4, $report->getCount(ApplyOutcome::MATCHED_UNCHANGED));
        $this->assertSame([], $this->writes);
    }

    /**
     * A dry run decides an adoption without writing it, so the row it adopted still carries no
     * identifier while the run has already settled what its identifier is. A relation of the store
     * is matched through what the run resolved, not through the row - otherwise an assignment the
     * store already carries reads as target only and the file's entry for it as a creation.
     */
    public function testADryRunMatchesAnAssignmentWhoseEndpointItHasOnlyJustAdopted(): void
    {
        $reconciler = $this->createReconciler(
            groups: [$this->createGroup(null, self::GROUP_NAME)],
            enabledKeys: [$this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: true)],
            // the row's group identifier is still NULL, because the adoption has not been written
            keyAssignments: [$this->createAssignment('', self::KEY_IDENTIFIER)]
        );

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), true);

        $this->assertSame(0, $report->getCount(ApplyOutcome::TARGET_ONLY));
        $this->assertSame(0, $report->getCount(ApplyOutcome::CREATED));
        $this->assertSame(1, $report->getCount(ApplyOutcome::ADOPTED));
        // the store, the key and the assignment between the adopted group and that key
        $this->assertSame(3, $report->getCount(ApplyOutcome::MATCHED_UNCHANGED));
    }

    /**
     * The same for the other relation kind.
     */
    public function testADryRunMatchesACollectionRelationWhoseEndpointItHasOnlyJustAdopted(): void
    {
        $document = $this->createDocument([
            'collections' => [
                ['identifier' => self::COLLECTION_IDENTIFIER, 'name' => 'Fasteners', 'description' => null],
            ],
            'collectionGroupRelations' => [
                [
                    'collection' => self::COLLECTION_IDENTIFIER,
                    'group' => self::GROUP_IDENTIFIER,
                    'sorter' => 1,
                ],
            ],
        ]);

        $reconciler = $this->createReconciler(
            groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME)],
            collections: [$this->createCollection(null, 'Fasteners')],
            collectionRelations: [$this->createCollectionRelation('', self::GROUP_IDENTIFIER)]
        );

        $report = $reconciler->apply($document, $this->createStore(), true);

        $this->assertSame(0, $report->getCount(ApplyOutcome::TARGET_ONLY));
        $this->assertSame(1, $report->getCount(ApplyOutcome::ADOPTED));
        $this->assertContains(
            'collection group relation "01COLLECTION -> 01GROUP"',
            $report->getNamed(ApplyOutcome::MATCHED_UNCHANGED)
        );
    }

    /**
     * Groups before sub groups before relations is the order every writer of this family takes these
     * three tables in. An apply writes sub groups first, so it has to reach the group rows before
     * that write - otherwise it holds a sub group while waiting for a group that a concurrent sub
     * group deletion already holds, and InnoDB aborts one of the two.
     */
    public function testTheGroupsOfTheStoreAreHeldBeforeTheFirstSubGroupIsWritten(): void
    {
        $document = $this->createDocument([
            'subGroups' => [
                ['identifier' => self::SUB_GROUP_IDENTIFIER, 'name' => 'Dimensions', 'description' => null],
            ],
        ]);

        $this->createReconciler()->apply($document, $this->createStore(), false);

        $this->assertSame(sprintf('holdGroups:%d', self::STORE_ID), $this->steps[0] ?? null);
        $this->assertContains(sprintf('subGroup:%s:Dimensions', self::SUB_GROUP_IDENTIFIER), $this->steps);
    }

    /**
     * A dry run holds nothing: it writes nothing to protect, and it opens no transaction for a lock
     * to live in.
     */
    public function testADryRunHoldsNoGroups(): void
    {
        $this->createReconciler()->apply($this->createDocument(), $this->createStore(), true);

        $this->assertSame([], $this->steps);
    }

    /**
     * The probe that refuses a disable is read under a lock in a real run and then written under
     * that answer. A plain read answers from a view that can predate an assignment a competing
     * writer has already committed, and the disable would then drop the very row the refusal exists
     * to protect.
     */
    public function testTheProbeRefusingADisableIsHeldInARealRunAndNotInADryRun(): void
    {
        $document = $this->createDocument([
            'keys' => [$this->createKeyEntry(enabled: false)],
            'keyGroupRelations' => [],
        ]);

        $this->createReconciler(
            enabledKeys: [$this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: true)],
            groupNamesByKeyId: [self::GROUP_NAME]
        )->apply($document, $this->createStore(), false);

        $this->assertSame([true], $this->disableProbesHeld);

        $this->disableProbesHeld = [];

        $this->createReconciler(
            enabledKeys: [$this->createKey(self::KEY_IDENTIFIER, self::KEY_NAME, enabled: true)],
            groupNamesByKeyId: [self::GROUP_NAME]
        )->apply($document, $this->createStore(), true);

        $this->assertSame([false], $this->disableProbesHeld);
    }

    /**
     * A refused apply that owns its transaction rolls back, so the search index remap notes its own
     * key writes left are taken back with the rows they were about - and back to the mark it read
     * before its first section, never further. The notes it found already there belong to writes it
     * did not make: one request reaches the key endpoint and an apply alike, and their notes sit in
     * one map keyed by store.
     */
    public function testARefusedApplyTakesItsOwnNotesBackWhenItRollsBack(): void
    {
        $store = $this->createStore();
        $store->setName('Old name');

        $report = $this
            ->createReconciler(connection: $this->createConnection(false), storeNameIsTaken: true)
            ->apply($this->createDocument(), $store, false);

        $this->assertTrue($report->hasConflicts());
        $this->assertContains('rollBack', $this->steps);
        $this->assertSame(
            ['mark', sprintf('discardSince:%d', self::NOTE_MARK)],
            $this->noteCalls,
            'A refused apply takes back the notes it took itself, to the mark it read.'
        );
    }

    /**
     * And one that joined a transaction a caller owns takes nothing back, because it rolled nothing
     * back: whether the keys it wrote survive is the caller's to decide. A note dropped on the
     * guess that they did not is the stale mapping - the documented answer where nothing can see
     * how that transaction ended is to hand the remap over and pay for one superfluous re-index.
     */
    public function testARefusedApplyInsideACallersTransactionTakesNoNoteBack(): void
    {
        $store = $this->createStore();
        $store->setName('Old name');

        $report = $this
            ->createReconciler(connection: $this->createConnection(true), storeNameIsTaken: true)
            ->apply($this->createDocument(), $store, false);

        $this->assertTrue($report->hasConflicts());
        $this->assertNotContains('rollBack', $this->steps);
        $this->assertSame(['mark'], $this->noteCalls);
    }

    /**
     * A replace takes the store's keys out of the rows the class mappings were built from, and no
     * pair of definitions can say so - the keys it writes back are created ones, which change no
     * mapping. So the purge notes the store's mapping as stale, and the remap it earns is handed
     * over with the rest of the apply's.
     */
    public function testAReplaceNotesTheEmptiedStoresMappingAsStale(): void
    {
        $this->createReconciler(
            groups: [$this->createGroup('01DIFFERENT', self::OTHER_GROUP_NAME)],
            connection: $this->createConnection(false)
        )->apply($this->createDocument(), $this->createStore(), false, true);

        $this->assertSame(
            ['mark', sprintf('noteMappingStale:%d', self::STORE_ID)],
            $this->noteCalls
        );
    }

    /**
     * And it is taken inside the window the apply marked, so a replace that rolls its own writes
     * back takes it back with the rows: the keys are still there, and a remap of a store nothing
     * happened to is a whole class re-indexed for nothing.
     */
    public function testAFailingReplaceTakesItsStaleNoteBackWhenItRollsBack(): void
    {
        $reconciler = $this->createReconciler(
            groups: [$this->createGroup('01DIFFERENT', self::OTHER_GROUP_NAME)],
            connection: $this->createConnection(false),
            failingSubGroupWrite: true
        );
        $document = $this->createDocument([
            'subGroups' => [
                ['identifier' => self::SUB_GROUP_IDENTIFIER, 'name' => 'Dimensions', 'description' => null],
            ],
        ]);

        try {
            $reconciler->apply($document, $this->createStore(), false, true);
            $this->fail('A failing apply cannot answer with a report.');
        } catch (ElementSavingFailedException) {
            // the failure is the caller's; what it must not leave behind is the note
        }

        $this->assertContains('rollBack', $this->steps);
        $this->assertSame(
            [
                'mark',
                sprintf('noteMappingStale:%d', self::STORE_ID),
                sprintf('discardSince:%d', self::NOTE_MARK),
            ],
            $this->noteCalls
        );
    }

    /**
     * A dry run of a replace deletes none of what it reports, so there is nothing stale to converge
     * to and nothing is noted.
     */
    public function testADryRunOfAReplaceNotesNothing(): void
    {
        $this->createReconciler(
            groups: [$this->createGroup('01DIFFERENT', self::OTHER_GROUP_NAME)]
        )->apply($this->createDocument(), $this->createStore(), true, true);

        $this->assertSame(['mark'], $this->noteCalls);
    }

    /**
     * An apply that fails part way through is the same answer: it rolled its own transaction back,
     * so it takes its own notes back with it.
     */
    public function testAnApplyThatFailsTakesItsOwnNotesBackWhenItRollsBack(): void
    {
        $reconciler = $this->createReconciler(
            connection: $this->createConnection(false),
            failingSubGroupWrite: true
        );
        $document = $this->createDocument([
            'subGroups' => [
                ['identifier' => self::SUB_GROUP_IDENTIFIER, 'name' => 'Dimensions', 'description' => null],
            ],
        ]);

        try {
            $reconciler->apply($document, $this->createStore(), false);
            $this->fail('A failing apply cannot answer with a report.');
        } catch (ElementSavingFailedException) {
            // the failure is the caller's to handle; what it must not leave behind is the note
        }

        $this->assertContains('rollBack', $this->steps);
        $this->assertSame(['mark', sprintf('discardSince:%d', self::NOTE_MARK)], $this->noteCalls);
    }

    /**
     * The same shape one level up. A group whose name the file reuses under another identifier is a
     * genuine refusal - applying the file would have to write two rows under one name. A group that
     * merely shares a name with an entry the file's own identifier owner has already answered for
     * is not: it is the target-only row it is, and refusing it rolls the import back over nothing.
     */
    public function testAGroupSharingANameWithAnAlreadyAnsweredEntryIsLeftInPlace(): void
    {
        $reconciler = $this->createReconciler(
            groups: [
                $this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME),
                $this->createGroup('01OTHERGROUP', self::GROUP_NAME, id: 42),
            ]
        );

        $report = $reconciler->apply($this->createDocument(), $this->createStore(), false);

        $this->assertFalse(
            $report->hasConflicts(),
            implode(' ', $report->getNamed(ApplyOutcome::CONFLICT))
        );
        $this->assertSame([sprintf('group "%s"', self::GROUP_NAME)], $report->getNamed(ApplyOutcome::TARGET_ONLY));
    }

    /**
     * The dry run names every label column of the file before anything is written: the confirmed
     * one by the language it writes, the ambiguous one by the readings a person is choosing
     * between, and the unreadable one as unmapped. It writes no label.
     */
    public function testADryRunReportsEveryLabelColumnAndWritesNone(): void
    {
        $report = $this->importWithLabels(dryRun: true);

        $this->assertSame(1, $report->getLabelBound());
        $this->assertSame(
            ['label column "DESCRIPTION_DE" -> language "de"'],
            $report->getLabelColumnsBound()
        );
        $this->assertSame(1, $report->getLabelAmbiguous());
        $this->assertSame(
            [
                'label column "BE": proposes language "be" (language subtag), language "nl_BE" (region code);'
                . ' none is confirmed, so the column is skipped',
            ],
            $report->getLabelColumnsAmbiguous()
        );
        $this->assertSame(1, $report->getLabelUnmapped());
        $this->assertSame(
            ['label column "Spalte 4": no system language is confirmed for it, and none is proposed'],
            $report->getLabelColumnsUnmapped()
        );
        $this->assertSame([], $this->labelWrites);
    }

    /**
     * The same three decisions as fields, which is what a screen reads: the column as the file
     * spells it, the state, the language a bound column writes, and the readings a proposal offers.
     * Nothing here has to be taken back out of a sentence.
     */
    public function testTheDryRunReportsEveryLabelColumnAsFieldsBesideTheSentences(): void
    {
        $report = $this->importWithLabels(dryRun: true);

        $this->assertSame(
            [
                [self::BOUND_LABEL_COLUMN, 'bound', 'de', []],
                [self::FOREIGN_LABEL_COLUMN, 'unmapped', null, []],
                ['BE', 'ambiguous', null, [['be', 'language subtag'], ['nl_BE', 'region code']]],
            ],
            $this->readLabelColumns($report)
        );
    }

    /**
     * The structured member is additive: the lists the report already published say exactly what
     * they said before it.
     */
    public function testTheSentenceListsAreUnchangedByTheStructuredMember(): void
    {
        $report = $this->importWithLabels(dryRun: true);

        $this->assertSame(
            ['label column "DESCRIPTION_DE" -> language "de"'],
            $report->getLabelColumnsBound()
        );
        $this->assertSame(
            ['label column "Spalte 4": no system language is confirmed for it, and none is proposed'],
            $report->getLabelColumnsUnmapped()
        );
        $this->assertSame(3, $report->getLabelBound() + $report->getLabelAmbiguous() + $report->getLabelUnmapped());
    }

    /**
     * @return list<array{0: string, 1: string, 2: string|null, 3: list<array{0: string, 1: string}>}>
     */
    private function readLabelColumns(ImportReport $report): array
    {
        return array_map(
            static fn (ImportReportLabelColumn $column): array => [
                $column->getSourceColumn(),
                $column->getState(),
                $column->getLanguage(),
                array_map(
                    static fn (ImportReportLabelProposal $proposal): array => [
                        $proposal->getLanguage(),
                        $proposal->getReading(),
                    ],
                    $column->getProposals()
                ),
            ],
            $report->getLabelColumns() ?? []
        );
    }

    /**
     * The apply writes the column the map binds, at the levels the file carries it, and leaves the
     * two it does not bind alone.
     */
    public function testAnApplyWritesTheBoundColumnAndNoOther(): void
    {
        $this->importWithLabels(dryRun: false);

        $this->assertSame(
            [
                'store:' . self::STORE_ID . ':de:ETIM DE',
                'group:' . self::GROUP_ID . ':de:' . self::GERMAN_GROUP_TITLE,
            ],
            $this->labelWrites
        );
    }

    /**
     * A file whose store identifier is not the target's is duplicated before it is applied. The
     * duplicate used to carry neither the label columns nor the store entry, so the apply bound
     * nothing, wrote no label and named no column: every translation in the file was dropped and
     * the report read like a file that carried none.
     */
    public function testADuplicateReportsEveryLabelColumnOfTheFile(): void
    {
        $report = $this->importWithLabels(dryRun: true, store: $this->createStore(self::FOREIGN_STORE_IDENTIFIER));

        $this->assertTrue($report->isReplaced());
        $this->assertSame(
            ['label column "DESCRIPTION_DE" -> language "de"'],
            $report->getLabelColumnsBound()
        );
        $this->assertSame(
            3,
            $report->getLabelBound() + $report->getLabelAmbiguous() + $report->getLabelUnmapped()
        );
    }

    /**
     * And writes them: the group the duplicate creates carries the German title the file gives it.
     */
    public function testADuplicateWritesTheLabelsOfItsMembers(): void
    {
        $this->importWithLabels(dryRun: false, store: $this->createStore(self::FOREIGN_STORE_IDENTIFIER));

        $this->assertContains(
            'group:' . self::GROUP_ID . ':de:' . self::GERMAN_GROUP_TITLE,
            $this->labelWrites
        );
    }

    /**
     * The target of a duplicate keeps its own name and description, so the file's store labels -
     * translations of the source store's - are not written over the target's own.
     */
    public function testADuplicateDoesNotWriteTheFilesStoreLabels(): void
    {
        $this->importWithLabels(dryRun: false, store: $this->createStore(self::FOREIGN_STORE_IDENTIFIER));

        foreach ($this->labelWrites as $write) {
            $this->assertStringStartsNotWith('store:', $write);
        }
    }

    /**
     * A document whose entries carry a column it does not declare binds nothing for it and writes
     * none of its labels. That is reported as the unmapped column it is rather than left out of the
     * report, which is the one way a file's labels could go missing without a word.
     */
    public function testALabelColumnTheDocumentDoesNotDeclareIsReportedUnmapped(): void
    {
        $report = $this->applyWithoutDeclaredLabelColumns();

        $this->assertSame(1, $report->getCount(ApplyOutcome::LABEL_UNMAPPED));
        $this->assertSame(
            [
                'label column "DESCRIPTION_DE": the document carries labels under it but does not name'
                . ' it among its label columns, so nothing was decided for it and its labels are skipped',
            ],
            $report->getNamed(ApplyOutcome::LABEL_UNMAPPED)
        );
        $this->assertSame(
            [self::BOUND_LABEL_COLUMN],
            array_map(
                static fn (LabelColumnBinding $binding): string => $binding->getSourceColumn(),
                $report->getLabelColumns()
            )
        );
    }

    /**
     * The report is the whole of it: an undeclared column is named, never quietly bound behind the
     * document's back, so nothing is written under a language nothing confirmed.
     */
    public function testAnUndeclaredLabelColumnIsReportedAndStillWritesNoLabel(): void
    {
        $this->applyWithoutDeclaredLabelColumns();

        $this->assertSame([], $this->labelWrites);
    }

    /**
     * The labelled fixture as a document that declares no label column at all, which is the shape a
     * transform that rebuilds a document can leave behind.
     */
    private function applyWithoutDeclaredLabelColumns(): ApplyReport
    {
        $this->labelWrites = [];
        $artifact = $this->createArtifact();
        $artifact['groups'][0]['labels'] = [
            self::BOUND_LABEL_COLUMN => ['title' => self::GERMAN_GROUP_TITLE],
        ];
        $parsed = (new ArtifactParser())->parse((string) json_encode($artifact, JSON_THROW_ON_ERROR));

        $sections = [];
        foreach (ArtifactSection::cases() as $section) {
            if ($section !== ArtifactSection::STORE) {
                $sections[$section->value] = $parsed->getEntries($section);
            }
        }

        return $this->createReconciler(
            groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME, id: self::GROUP_ID)],
            labelColumnBinder: $this->createLabelColumnBinder(),
            labelWriter: new ArtifactLabelWriter(new ArtifactParser(), $this->createLabelPersister())
        )->apply(
            new ArtifactDocument(
                $parsed->getStoreIdentifier(),
                $parsed->getStoreName(),
                $parsed->getStoreDescription(),
                $sections
            ),
            $this->createStore(),
            false
        );
    }

    private function importWithLabels(bool $dryRun, ?StoreConfig $store = null): ImportReport
    {
        $this->labelWrites = [];
        $json = (string) json_encode($this->createArtifactWithLabels(), JSON_THROW_ON_ERROR);

        $service = $this->createTransferService(
            $this->createReconciler(
                groups: [$this->createGroup(self::GROUP_IDENTIFIER, self::GROUP_NAME, id: self::GROUP_ID)],
                labelColumnBinder: $this->createLabelColumnBinder(),
                labelWriter: new ArtifactLabelWriter(new ArtifactParser(), $this->createLabelPersister())
            ),
            $store
        );

        return $service->importStore(self::STORE_ID, $json, $dryRun);
    }

    /**
     * One store of three label columns: one the map binds, one two letter column that is a language
     * and a region at once, and one nothing reads.
     *
     * @return array<string, mixed>
     */
    private function createArtifactWithLabels(): array
    {
        $artifact = $this->createArtifact();
        $artifact['store']['labels'] = [
            self::BOUND_LABEL_COLUMN => ['title' => 'ETIM DE'],
            self::FOREIGN_LABEL_COLUMN => ['title' => 'ETIM ??'],
        ];
        $artifact['groups'][0]['labels'] = [
            self::BOUND_LABEL_COLUMN => ['title' => self::GERMAN_GROUP_TITLE],
            'BE' => ['title' => 'Belarusian or Belgian'],
        ];

        return $artifact;
    }

    private function createLabelColumnBinder(): LabelColumnBinderInterface
    {
        return new LabelColumnBinder(
            new LabelColumnInference(),
            $this->makeEmpty(LabelLocaleMapRepositoryInterface::class, [
                'getMap' => ['description_de' => 'de'],
            ]),
            $this->makeEmpty(ToolResolverInterface::class, [
                'getValidLanguages' => ['en', 'de', 'be', 'nl_BE'],
            ])
        );
    }

    private function createLabelPersister(): LabelPersisterInterface
    {
        return $this->makeEmpty(LabelPersisterInterface::class, [
            'persist' => function (
                LabelEntityType $entityType,
                int $entityId,
                string $language,
                ?string $title,
            ): void {
                $this->labelWrites[] = sprintf(
                    '%s:%d:%s:%s',
                    $entityType->value,
                    $entityId,
                    $language,
                    (string) $title
                );
            },
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createDocument(array $overrides = []): ArtifactDocument
    {
        return (new ArtifactParser())->parse(
            json_encode($this->createArtifact($overrides), JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function createArtifact(array $overrides = []): array
    {
        $artifact = [
            'store' => [
                'identifier' => self::STORE_IDENTIFIER,
                'name' => 'ETIM',
                'description' => 'The ETIM classification',
            ],
            'subGroups' => [],
            'collections' => [],
            'groups' => [
                ['identifier' => self::GROUP_IDENTIFIER, 'name' => self::GROUP_NAME, 'description' => null],
            ],
            'keys' => [$this->createKeyEntry(enabled: true)],
            'collectionGroupRelations' => [],
            'keyGroupRelations' => [$this->createAssignmentEntry()],
        ];

        return [...$artifact, ...$overrides];
    }

    /**
     * @return array<string, mixed>
     */
    private function createKeyEntry(bool $enabled): array
    {
        return [
            'identifier' => self::KEY_IDENTIFIER,
            'name' => self::KEY_NAME,
            'title' => 'Weight',
            'description' => null,
            'type' => 'input',
            'definition' => ['fieldtype' => 'input', 'title' => 'Weight'],
            'enabled' => $enabled,
        ];
    }

    /**
     * The file's key entry stating the search index flag as the default its own assignments take.
     *
     * @return array<string, mixed>
     */
    private function createKeyEntryCarryingTheFlag(): array
    {
        $entry = $this->createKeyEntry(enabled: true);
        $entry['definition'][self::INDEXED_MEMBER] = false;

        return $entry;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function createAssignmentEntry(array $overrides = []): array
    {
        return [
            'group' => self::GROUP_IDENTIFIER,
            'key' => self::KEY_IDENTIFIER,
            'sorter' => 1,
            'mandatory' => false,
            ...$overrides,
        ];
    }

    /**
     * @param GroupConfig[] $groups
     * @param SubGroupConfig[] $subGroups
     * @param CollectionConfig[] $collections
     * @param KeyConfig[] $enabledKeys
     * @param KeyConfig[] $disabledKeys
     * @param ScopedKeyAssignment[] $keyAssignments
     * @param ScopedCollectionRelation[] $collectionRelations
     * @param string[] $groupNamesByKeyId
     */
    private function createReconciler(
        array $groups = [],
        array $subGroups = [],
        array $collections = [],
        array $enabledKeys = [],
        array $disabledKeys = [],
        array $keyAssignments = [],
        array $collectionRelations = [],
        array $groupNamesByKeyId = [],
        ?Connection $connection = null,
        bool $storeNameIsTaken = false,
        bool $subGroupNameIsTaken = false,
        bool $failingSubGroupWrite = false,
        ?KeyTypeEngineFitResolverInterface $keyTypeEngineFit = null,
        ?LabelColumnBinderInterface $labelColumnBinder = null,
        ?ArtifactLabelWriterInterface $labelWriter = null,
    ): Reconciler {
        $storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $storeRepository->method('isNameTaken')->willReturn($storeNameIsTaken);
        $storeRepository->method('saveFromArtifact')->willReturnCallback(
            function (
                ?StoreConfig $config,
                string $identifier,
                string $name,
                ?string $description
            ): StoreConfig {
                $this->recordWrite(sprintf('store:%s:%s:%s', $identifier, $name, $description ?? ''));
                $saved = $config ?? $this->createStore();

                return $saved;
            }
        );

        $subGroupRepository = $this->createMock(SubGroupRepositoryInterface::class);
        $subGroupRepository->method('getChunkAfterId')->willReturnCallback(
            static fn (int $storeId, int $afterId, int $limit, ?bool $withIdentifier = null): array
                => self::inIdentifierPhase($subGroups, $withIdentifier)
        );
        $subGroupRepository->method('isNameTaken')->willReturnCallback(
            static fn (int $storeId, string $name, ?int $exceptId = null): bool => $subGroupNameIsTaken
                || self::rowsCarryName($subGroups, $name, $exceptId)
        );
        $subGroupRepository->method(self::DELETE)->willReturnCallback(
            function (int $id): void {
                $this->recordWrite(sprintf('subGroupDelete:%d', $id));
            }
        );
        $subGroupRepository->method('saveFromArtifact')->willReturnCallback(
            function (
                ?SubGroupConfig $config,
                int $storeId,
                string $identifier,
                string $name
            ) use ($failingSubGroupWrite): SubGroupConfig {
                if ($failingSubGroupWrite) {
                    throw new ElementSavingFailedException(null, 'the sub group row is gone');
                }

                $this->recordWrite(sprintf('subGroup:%s:%s', $identifier, $name));

                return $config ?? $this->createSubGroup($identifier, $name);
            }
        );

        $collectionRepository = $this->createMock(CollectionRepositoryInterface::class);
        $collectionRepository->method('getChunkAfterId')->willReturnCallback(
            static fn (int $storeId, int $afterId, int $limit, ?bool $withIdentifier = null): array
                => self::inIdentifierPhase($collections, $withIdentifier)
        );
        $collectionRepository->method('isNameTaken')->willReturnCallback(
            static fn (int $storeId, string $name, ?int $exceptId = null): bool
                => self::rowsCarryName($collections, $name, $exceptId)
        );
        $collectionRepository->method(self::DELETE)->willReturnCallback(
            function (int $id): void {
                $this->recordWrite(sprintf('collectionDelete:%d', $id));
            }
        );
        $collectionRepository->method('saveFromArtifact')->willReturnCallback(
            function (?CollectionConfig $config, int $storeId, string $identifier, string $name): CollectionConfig {
                $this->recordWrite(sprintf('collection:%s:%s', $identifier, $name));
                $saved = $config ?? new CollectionConfig();
                $saved->setId(31);

                return $saved;
            }
        );

        $groupRepository = $this->createMock(GroupRepositoryInterface::class);
        $groupRepository->method('holdGroupsOfStore')->willReturnCallback(
            function (int $storeId): void {
                // not a write, so it is recorded in the step log only
                $this->steps[] = sprintf('holdGroups:%d', $storeId);
            }
        );
        $groupRepository->method('getChunkAfterId')->willReturnCallback(
            static fn (int $storeId, int $afterId, int $limit, ?bool $withIdentifier = null): array
                => self::inIdentifierPhase($groups, $withIdentifier)
        );
        $groupRepository->method('isNameTaken')->willReturnCallback(
            static fn (int $storeId, string $name, ?int $exceptId = null): bool
                => self::rowsCarryName($groups, $name, $exceptId)
        );
        $groupRepository->method(self::DELETE)->willReturnCallback(
            function (int $id): void {
                $this->recordWrite(sprintf('groupDelete:%d', $id));
            }
        );
        $groupRepository->method('saveFromArtifact')->willReturnCallback(
            function (?GroupConfig $config, int $storeId, string $identifier, string $name): GroupConfig {
                $this->recordWrite(sprintf('group:%s:%s', $identifier, $name));
                $saved = $config ?? new GroupConfig();
                $saved->setId(self::GROUP_ID);

                return $saved;
            }
        );

        $keyRepository = $this->createMock(KeyRepositoryInterface::class);
        $keyRepository->method('getChunkAfterId')->willReturnCallback(
            static fn (
                int $storeId,
                bool $disabledOnly,
                int $afterId,
                int $limit,
                ?bool $withIdentifier = null
            ): array => self::inIdentifierPhase($disabledOnly ? $disabledKeys : $enabledKeys, $withIdentifier)
        );
        $keyRepository->method(self::DELETE)->willReturnCallback(
            function (int $id): void {
                $this->recordWrite(sprintf('keyDelete:%d', $id));
            }
        );
        $keyRepository->method('saveFromArtifact')->willReturnCallback(
            function (?KeyConfig $config, int $storeId, ArtifactKeyEntry $entry): KeyWriteResult {
                $this->recordWrite(sprintf('key:%s:%s', $entry->getIdentifier(), $entry->getName()));
                $saved = $config ?? new KeyConfig();
                $saved->setId(self::KEY_ID);
                // the definition the row carried when the write took its lock, which is what the
                // repository reports back for the flag comparison
                $definitionBefore = $config?->getDefinition();
                // the column the write leaves behind, encoded the way the repository encodes it
                $saved->setDefinition((string) json_encode($entry->getDefinition() ?? []));

                return new KeyWriteResult($saved, $definitionBefore);
            }
        );
        $keyGroupRelationRepository = $this->createMock(KeyGroupRelationRepositoryInterface::class);
        $keyGroupRelationRepository->method('getChunkAfter')->willReturn($keyAssignments);
        $keyGroupRelationRepository->method('getGroupNamesByKeyId')->willReturnCallback(
            function (int $keyId, bool $hold) use ($groupNamesByKeyId): array {
                $this->disableProbesHeld[] = $hold;

                return $groupNamesByKeyId;
            }
        );
        $keyGroupRelationRepository->method('createOrUpdateFromArtifact')->willReturnCallback(
            function (ArtifactAssignmentEntry $entry, int $keyId, int $groupId): KeyGroupRelation {
                $this->recordWrite(
                    sprintf(
                        self::ASSIGNMENT_WRITE,
                        $entry->getGroupIdentifier(),
                        $entry->getKeyIdentifier()
                    )
                );
                $mapper = new ArtifactEntryMapper(new InMemoryKeyLocalizationResolver());
                $relation = $mapper->mapToAssignment($entry, $keyId, $groupId);
                $this->savedAssignments[] = $relation;

                return $relation;
            }
        );

        $collectionRelationRepository = $this->createMock(CollRelationRepositoryInterface::class);
        $collectionRelationRepository->method('getChunkAfter')->willReturn($collectionRelations);
        $collectionRelationRepository->method('createOrUpdate')->willReturnCallback(
            function (int $colId, int $groupId, int $sorter): CollectionGroupRelation {
                $this->recordWrite(sprintf('collectionRelation:%d:%d:%d', $colId, $groupId, $sorter));

                $relation = new CollectionGroupRelation();
                $relation->setColId($colId);
                $relation->setGroupId($groupId);
                $relation->setSorter($sorter);

                return $relation;
            }
        );

        $parser = new ArtifactParser();
        $matcher = new ArtifactTargetMatcher(new InMemoryKeyLocalizationResolver());
        $diagnostics = new ApplyDiagnostics();
        $refusals = new ApplyRefusals(
            $collectionRepository,
            $groupRepository,
            $keyGroupRelationRepository,
            $keyTypeEngineFit ?? $this->makeEmpty(KeyTypeEngineFitResolverInterface::class),
            $subGroupRepository
        );

        // the same trigger the writer notes into and the apply takes its own notes back on
        $remapTrigger = $this->createRemapTrigger();

        return new Reconciler(
            $matcher,
            new ArtifactEntryWriter(
                $parser,
                $matcher,
                $diagnostics,
                $refusals,
                new ArtifactRelationWriter(
                    $parser,
                    $matcher,
                    $diagnostics,
                    $refusals,
                    $collectionRelationRepository,
                    $keyGroupRelationRepository
                ),
                $labelWriter ??= $this->makeEmpty(ArtifactLabelWriterInterface::class),
                $keyRepository,
                $remapTrigger
            ),
            $diagnostics,
            $labelWriter,
            $labelColumnBinder ?? $this->stubLabelColumnBinder(),
            $collectionRepository,
            $connection ?? $this->makeEmpty(Connection::class),
            $groupRepository,
            $keyRepository,
            $remapTrigger,
            new StoreMemberPurger(
                $diagnostics,
                $collectionRepository,
                $collectionRelationRepository,
                $groupRepository,
                $keyGroupRelationRepository,
                $keyRepository,
                $remapTrigger,
                $subGroupRepository
            ),
            $storeRepository,
            $subGroupRepository
        );
    }

    /**
     * A binder that answers every file with no bindings at all, which is what a store with no
     * confirmed locale map has and what the apply tests here are about.
     */
    private function stubLabelColumnBinder(): LabelColumnBinderInterface
    {
        return $this->makeEmpty(LabelColumnBinderInterface::class, [
            'bind' => new LabelColumnBindings(new LabelColumnInference()),
        ]);
    }

    /**
     * The trigger the apply's key writes note into, recording what was asked of it: the apply reads
     * a mark before its first section and takes the notes since that mark back only where it rolls
     * back itself.
     */
    private function createRemapTrigger(): SearchIndexRemapTriggerInterface
    {
        return $this->makeEmpty(SearchIndexRemapTriggerInterface::class, [
            'mark' => function (): int {
                $this->noteCalls[] = 'mark';

                return self::NOTE_MARK;
            },
            'noteMappingStale' => function (int $storeId): void {
                $this->noteCalls[] = sprintf('noteMappingStale:%d', $storeId);
            },
            'discardSince' => function (int $mark): void {
                $this->noteCalls[] = sprintf('discardSince:%d', $mark);
            },
            'discard' => function (): void {
                $this->noteCalls[] = 'discard';
            },
        ]);
    }

    /**
     * A connection whose transaction state the apply reads the way it does in a request: active is
     * a caller that opened one of its own, which the apply joins and neither commits nor rolls back.
     */
    private function createConnection(bool $callerOwnsOne): Connection
    {
        $this->transactionActive = $callerOwnsOne;

        return $this->makeEmpty(Connection::class, [
            'isTransactionActive' => fn (): bool => $this->transactionActive,
            'beginTransaction' => function (): void {
                $this->transactionActive = true;
                $this->steps[] = 'beginTransaction';
            },
            'commit' => function (): void {
                $this->transactionActive = false;
                $this->steps[] = 'commit';
            },
            'rollBack' => function (): void {
                $this->transactionActive = false;
                $this->steps[] = 'rollBack';
            },
        ]);
    }

    /**
     * The rows of one identifier phase, the way the listing's own condition narrows them. An apply
     * walks the rows that carry an identifier before the rows that do not, so that the row owning
     * an entry's identifier claims it before an identifierless namesake can; a stub answering with
     * every row in both phases would reach each row twice and is not what the repository does.
     *
     * @param list<SubGroupConfig|CollectionConfig|GroupConfig|KeyConfig> $rows
     *
     * @return list<SubGroupConfig|CollectionConfig|GroupConfig|KeyConfig>
     */
    private static function inIdentifierPhase(array $rows, ?bool $withIdentifier): array
    {
        if ($withIdentifier === null) {
            return $rows;
        }

        return array_values(
            array_filter(
                $rows,
                static fn (object $row): bool => ($row->getIdentifier() !== null) === $withIdentifier
            )
        );
    }

    /**
     * Whether a stored row carries the name, which is the question the repositories answer from the
     * table: the case-insensitive compare of the name column, the row being renamed excepted.
     *
     * @param list<SubGroupConfig|CollectionConfig|GroupConfig|KeyConfig> $rows
     */
    private static function rowsCarryName(array $rows, string $name, ?int $exceptId = null): bool
    {
        foreach ($rows as $row) {
            if ($row->getId() !== $exceptId && mb_strtolower($row->getName()) === mb_strtolower($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The service in front of the real reconciler, with the store of the route behind it. The
     * identifier that store carries is what decides whether an import of the fixture file is a
     * restore or a duplicate, and nothing else about the service is stubbed.
     */
    private function createTransferService(
        Reconciler $reconciler,
        ?StoreConfig $store = null,
    ): StoreTransferService {
        $store ??= $this->createStore();
        $storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $storeRepository->method('getById')->willReturn($store);
        $storeRepository->method('getByIdentifier')->willReturn($this->createStore());

        return new StoreTransferService(
            $this->makeEmpty(ArtifactBuilderInterface::class),
            new ArtifactDuplicator($this->createIdentifierGenerator()),
            new ArtifactParser(),
            $this->makeEmpty(KeyRelationResolverInterface::class),
            $reconciler,
            $this->makeEmpty(SearchIndexRemapTriggerInterface::class),
            $storeRepository
        );
    }

    /**
     * Identifiers that are this installation's to hand out, counted rather than random so that a
     * test can name the one an entry was written under.
     */
    private function createIdentifierGenerator(): IdentifierGeneratorInterface
    {
        $handed = 0;

        return $this->makeEmpty(IdentifierGeneratorInterface::class, [
            'generate' => static function () use (&$handed): string {
                ++$handed;

                return sprintf(self::GENERATED_IDENTIFIER, $handed);
            },
        ]);
    }

    private function createStore(string $identifier = self::STORE_IDENTIFIER): StoreConfig
    {
        $store = new StoreConfig();
        $store->setId(self::STORE_ID);
        $store->setIdentifier($identifier);
        $store->setName('ETIM');
        $store->setDescription('The ETIM classification');

        return $store;
    }

    private function createSubGroup(string $identifier, string $name): SubGroupConfig
    {
        $config = new SubGroupConfig();
        $config->setId(21);
        $config->setStoreId(self::STORE_ID);
        $config->setIdentifier($identifier);
        $config->setName($name);

        return $config;
    }

    private function createCollection(
        ?string $identifier,
        string $name,
        int $id = self::COLLECTION_ID,
    ): CollectionConfig {
        $config = new CollectionConfig();
        $config->setId($id);
        $config->setStoreId(self::STORE_ID);
        $config->setName($name);

        if ($identifier !== null) {
            $config->setIdentifier($identifier);
        }

        return $config;
    }

    private function createCollectionRelation(
        string $collectionIdentifier,
        string $groupIdentifier,
        int $sorter = 1,
    ): ScopedCollectionRelation {
        $relation = new CollectionGroupRelation();
        $relation->setColId(self::COLLECTION_ID);
        $relation->setGroupId(self::GROUP_ID);
        $relation->setSorter($sorter);

        return new ScopedCollectionRelation($relation, $collectionIdentifier, $groupIdentifier);
    }

    private function createGroup(?string $identifier, string $name, int $id = self::GROUP_ID): GroupConfig
    {
        $config = new GroupConfig();
        $config->setId($id);
        $config->setStoreId(self::STORE_ID);
        $config->setName($name);

        if ($identifier !== null) {
            $config->setIdentifier($identifier);
        }

        return $config;
    }

    private function createKey(
        ?string $identifier,
        string $name,
        bool $enabled,
        int $id = self::KEY_ID,
    ): KeyConfig {
        $config = new KeyConfig();
        $config->setId($id);
        $config->setStoreId(self::STORE_ID);

        if ($identifier !== null) {
            $config->setIdentifier($identifier);
        }

        $config->setName($name);
        $config->setTitle('Weight');
        $config->setType('input');
        $config->setDefinition(self::KEY_DEFINITION);
        $config->setEnabled($enabled);

        return $config;
    }

    private function createAssignment(
        string $groupIdentifier,
        string $keyIdentifier,
        int $groupId = self::GROUP_ID,
        int $keyId = self::KEY_ID,
    ): ScopedKeyAssignment {
        $relation = new KeyGroupRelation();
        $relation->setGroupId($groupId);
        $relation->setKeyId($keyId);
        $relation->setSorter(1);
        $relation->setMandatory(false);

        return new ScopedKeyAssignment($relation, $groupIdentifier, $keyIdentifier);
    }

    private function recordWrite(string $write): void
    {
        $this->writes[] = $write;
        $this->steps[] = $write;
    }

    protected function _after(): void
    {
        $this->writes = [];
        $this->savedAssignments = [];
        $this->steps = [];
        $this->disableProbesHeld = [];
    }
}
