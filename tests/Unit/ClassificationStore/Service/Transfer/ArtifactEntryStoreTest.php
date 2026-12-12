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

use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactEntryStoreInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\TemporaryTableArtifactEntryStore;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use function array_chunk;
use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function hash;
use function in_array;
use function iterator_to_array;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function usort;

/**
 * Both spills answer to one contract, and the one that matters most is that two entries the file
 * declares apart are never one entry. The six keys are the crafted ones of the threat model: a
 * case fold, an accent fold, and two keys that share their first 190 characters, which is where a
 * `VARCHAR(190)` key column silently cuts.
 *
 * The temporary table is run against a connection that behaves the way the table does for the
 * statements it issues - a primary key on the digest - and records every one of them. What the
 * database's own collation does with the column is a MariaDB property, which the rig run exercises.
 *
 * @internal
 */
final class ArtifactEntryStoreTest extends Unit
{
    private const string MEMORY = 'memory';

    private const string TABLE = 'table';

    private const SECTION = ArtifactSection::KEYS;

    /**
     * @var list<array{0: string, 1: array<int, mixed>}>
     */
    private array $statements = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $rows = [];

    /**
     * @var array<string, string>
     */
    private array $ledger = [];

    /**
     * @dataProvider implementationProvider
     */
    public function testTheSixCraftedKeysAreSixEntries(string $kind): void
    {
        $store = $this->createStore($kind);

        foreach (self::craftedKeys() as $key) {
            $this->assertTrue($store->add(self::SECTION, $key, $key, ['identifier' => $key]), $key);
        }

        $found = $store->findByKeys(self::SECTION, array_values(self::craftedKeys()));

        $this->assertCount(6, $found);
        foreach (self::craftedKeys() as $key) {
            $this->assertSame($key, $found[$key]->getEntryKey());
            $this->assertSame(['identifier' => $key], $found[$key]->getEntry());
        }
    }

    /**
     * @dataProvider implementationProvider
     */
    public function testTheSixCraftedKeysApplyAsSixSeparateDecisions(string $kind): void
    {
        $store = $this->createStore($kind);

        foreach (self::craftedKeys() as $key) {
            $store->add(self::SECTION, $key, null, ['identifier' => $key]);
        }

        // a claim on one of the six leaves the other five unclaimed, in the file's order
        $store->claim(self::SECTION, [self::craftedKeys()[1] => 7]);
        $remaining = array_keys(iterator_to_array($store->unclaimed(self::SECTION)));

        $this->assertSame(
            array_values(array_map(
                static fn (int $i): string => self::craftedKeys()[$i],
                [0, 2, 3, 4, 5]
            )),
            $remaining
        );
        $this->assertSame(6, count(iterator_to_array($store->entries(self::SECTION))));
    }

    /**
     * @dataProvider implementationProvider
     */
    public function testTheLedgerKeepsTheSixCraftedKeysApartAndTakesTheLastValue(string $kind): void
    {
        $store = $this->createStore($kind);
        $values = [];
        foreach (self::craftedKeys() as $position => $key) {
            $values[$key] = 'value' . $position;
        }

        $store->remember($values);
        $store->remember([self::craftedKeys()[0] => 'again']);
        $recalled = $store->recall([...array_keys($values), 'never noted']);

        $this->assertSame(['value1', 'value2', 'value3', 'value4', 'value5'], array_values(array_slice($recalled, 1)));
        $this->assertSame('again', $recalled[self::craftedKeys()[0]]);
        $this->assertArrayNotHasKey('never noted', $recalled);
    }

    public function testTheLedgerStatementsCarryTheKeysAsParametersOnly(): void
    {
        $store = $this->createStore(self::TABLE);

        $store->remember(['Height' => 'a']);
        $store->recall(['Height']);

        foreach ($this->statements as [$sql]) {
            $this->assertStringNotContainsString('Height', $sql);
        }
    }

    /**
     * @dataProvider implementationProvider
     */
    public function testANameKeyIsAddedOnceAndTheSecondIsRefused(string $kind): void
    {
        $store = $this->createStore($kind);

        $this->assertTrue($store->add(self::SECTION, 'K', 'a', ['identifier' => 'K']));
        $this->assertFalse($store->add(self::SECTION, 'K', 'b', ['identifier' => 'K']));
        // the same key in another section is another entry
        $this->assertTrue($store->add(ArtifactSection::GROUPS, 'K', 'a', ['identifier' => 'K']));
    }

    /**
     * @dataProvider implementationProvider
     */
    public function testANameAnswersWithTheFirstEntryOfItWhateverItsCase(string $kind): void
    {
        $store = $this->createStore($kind);
        $store->add(self::SECTION, 'one', 'Measurements', ['identifier' => 'one']);
        $store->add(self::SECTION, 'two', 'MEASUREMENTS', ['identifier' => 'two']);

        $found = $store->findByNames(self::SECTION, ['measurements', 'Absent']);

        $this->assertSame(['measurements'], array_keys($found));
        $this->assertSame('one', $found['measurements']->getEntryKey());
    }

    public function testNoKeyAndNoNameReachesAStatementOtherThanAsAParameter(): void
    {
        $store = $this->createStore(self::TABLE);

        foreach (self::craftedKeys() as $key) {
            $store->add(self::SECTION, $key, $key, ['identifier' => $key]);
        }

        $store->findByKeys(self::SECTION, array_values(self::craftedKeys()));
        $store->findByNames(self::SECTION, array_values(self::craftedKeys()));
        $store->claim(self::SECTION, [self::craftedKeys()[0] => 3]);
        iterator_to_array($store->unclaimed(self::SECTION));
        $store->close();

        $this->assertNotSame([], $this->statements);
        foreach ($this->statements as [$sql, $parameters]) {
            foreach (self::craftedKeys() as $key) {
                $this->assertFalse(str_contains($sql, $key), $sql);
            }
        }

        $inserts = array_values(array_filter(
            $this->statements,
            static fn (array $statement): bool => str_starts_with($statement[0], 'INSERT')
        ));
        // the six are one statement, not six round trips
        $this->assertCount(1, $inserts);
        [$sql, $parameters] = $inserts[0];
        $this->assertStringContainsString('UNHEX(?)', $sql);
        $this->assertCount(6, array_chunk($parameters, 5));
        foreach (array_chunk($parameters, 5) as $row) {
            $this->assertContains(hash('sha256', 'keys' . "\0" . $row[3]), $row);
        }
    }

    /**
     * A repeat of an entry written in an earlier chunk is found when the chunk is written; the entries
     * around it are still kept.
     */
    public function testARepeatAgainstAnEarlierChunkIsFoundAtTheFlush(): void
    {
        $store = $this->createStore(self::TABLE);

        $this->assertTrue($store->add(self::SECTION, 'A', null, ['identifier' => 'A']));
        $store->findByKeys(self::SECTION, ['A']);
        $this->assertTrue($store->add(self::SECTION, 'B', null, ['identifier' => 'B']));
        $this->assertTrue($store->add(self::SECTION, 'A', null, ['identifier' => 'A']));

        $this->assertFalse($store->flush());
        $this->assertTrue($store->flush());
        $this->assertCount(2, $store->findByKeys(self::SECTION, ['A', 'B']));
    }

    /**
     * A statement the database refuses mid-parse leaves the spill as the bundle's own refusal.
     */
    public function testAStatementTheDatabaseRefusesIsTheBundlesOwnException(): void
    {
        $connection = $this->makeEmpty(Connection::class, [
            'quoteIdentifier' => static fn (string $identifier): string => '`' . $identifier . '`',
            'executeStatement' => function (): int {
                throw new \Doctrine\DBAL\Exception\DriverException(
                    $this->createStub(DriverException::class),
                    null
                );
            },
        ]);
        $store = new TemporaryTableArtifactEntryStore($connection, 'spill');
        $store->add(self::SECTION, 'A', null, ['identifier' => 'A']);

        $this->expectException(DatabaseException::class);
        $store->flush();
    }

    public function testAConnectionThatCannotCreateTheTableFailsNamingWhatItCouldNotDo(): void
    {
        $connection = $this->makeEmpty(Connection::class, [
            'quoteIdentifier' => static fn (string $identifier): string => '`' . $identifier . '`',
            'executeStatement' => function (): int {
                throw new ConnectionException($this->createStub(DriverException::class), null);
            },
        ]);

        try {
            (new TemporaryTableArtifactEntryStore($connection))->open();
            $this->fail('An apply without the privilege has to fail.');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('CREATE TEMPORARY TABLES', $e->getMessage());
        }
    }

    /**
     * close() runs in a finally after the commit: a DROP the connection refuses must not turn a
     * committed apply into a thrown one, nor replace the exception of a writer.
     */
    public function testADropTheConnectionRefusesIsNotThrownOutOfClose(): void
    {
        $connection = $this->makeEmpty(Connection::class, [
            'quoteIdentifier' => static fn (string $identifier): string => '`' . $identifier . '`',
            'executeStatement' => function (string $sql): int {
                if (str_starts_with($sql, 'DROP TEMPORARY TABLE')) {
                    throw new ConnectionException($this->createStub(DriverException::class), null);
                }

                return 0;
            },
        ]);
        $store = new TemporaryTableArtifactEntryStore($connection, 'spill');

        $store->close();
        $store->close();

        $this->addToAssertionCount(1);
    }

    public function testClosingTwiceDropsTheTableOnce(): void
    {
        $store = $this->createStore(self::TABLE);

        $store->close();
        $store->close();

        $drops = array_filter(
            $this->statements,
            static fn (array $statement): bool => str_starts_with($statement[0], 'DROP TEMPORARY TABLE')
        );
        $this->assertCount(1, $drops);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function implementationProvider(): array
    {
        return [self::MEMORY => [self::MEMORY], self::TABLE => [self::TABLE]];
    }

    /**
     * @return list<string>
     */
    private static function craftedKeys(): array
    {
        $prefix = str_repeat('a', 190);

        return ['Height', 'height', 'Länge', 'Lange', $prefix . '_alpha', $prefix . '_omega'];
    }

    private function createStore(string $kind): ArtifactEntryStoreInterface
    {
        if ($kind === self::MEMORY) {
            return (new InMemoryArtifactEntryStore())->open();
        }

        return (new TemporaryTableArtifactEntryStore($this->createConnection()))->open();
    }

    /**
     * A connection that holds the rows of the one table the way it would: keyed by the digest, in
     * the order they arrive, and answering a digest lookup with the rows it names.
     */
    private function createConnection(): Connection
    {
        $this->statements = [];
        $this->rows = [];
        $this->ledger = [];
        $ordinal = 0;

        return $this->makeEmpty(Connection::class, [
            'quoteIdentifier' => static fn (string $identifier): string => '`' . $identifier . '`',
            'executeStatement' => function (string $sql, array $parameters = []) use (&$ordinal): int {
                $this->statements[] = [$sql, $parameters];

                if (str_starts_with($sql, 'INSERT') && str_contains($sql, '_ledger')) {
                    foreach (array_chunk($parameters, 2) as [$digest, $value]) {
                        $this->ledger[$digest] = $value;
                    }

                    return 1;
                }

                if (str_starts_with($sql, 'UPDATE')) {
                    // the pairs of the CASE come first, then the digests of the WHERE
                    for ($i = 0; $i < count($parameters) / 3; ++$i) {
                        $this->rows[$parameters[2 * $i]]['claimedBy'] = $parameters[2 * $i + 1];
                    }

                    return 1;
                }

                if (!str_starts_with($sql, 'INSERT')) {
                    return 0;
                }

                // a multi-row statement is atomic: one refused row writes none of them
                $groups = array_chunk($parameters, 5);
                $digests = array_map(static fn (array $group): string => $group[0], $groups);

                foreach ($digests as $digest) {
                    if (isset($this->rows[$digest]) || count(array_keys($digests, $digest, true)) > 1) {
                        throw new UniqueConstraintViolationException($this->createStub(DriverException::class), null);
                    }
                }

                foreach ($groups as $group) {
                    $this->rows[$group[0]] = [
                        'ordinal' => ++$ordinal,
                        'section' => $group[1],
                        'nameDigest' => $group[2],
                        'entryKey' => $group[3],
                        'entry' => $group[4],
                        'claimedBy' => null,
                    ];
                }

                return 1;
            },
            'fetchFirstColumn' => function (string $sql, array $parameters = []): array {
                $this->statements[] = [$sql, $parameters];

                // the earliest ordinal of every name asked for
                $first = [];
                foreach ($this->rows as $row) {
                    if (in_array($row['nameDigest'], $parameters, true)) {
                        $first[$row['nameDigest']] = min($first[$row['nameDigest']] ?? PHP_INT_MAX, $row['ordinal']);
                    }
                }

                return array_values($first);
            },
            'fetchAllAssociative' => function (string $sql, array $parameters = []): array {
                $this->statements[] = [$sql, $parameters];

                if (str_contains($sql, '`ordinal` IN')) {
                    $answer = [];
                    foreach ($this->rows as $row) {
                        if (in_array($row['ordinal'], $parameters, true)) {
                            $answer[] = [...$row, 'digest' => $row['nameDigest']];
                        }
                    }

                    return $answer;
                }

                if (str_contains($sql, '_ledger')) {
                    $answer = [];
                    foreach ($parameters as $digest) {
                        if (isset($this->ledger[$digest])) {
                            $answer[] = ['digest' => $digest, 'ledgerValue' => $this->ledger[$digest]];
                        }
                    }

                    return $answer;
                }

                $byName = str_contains($sql, 'IN') && str_contains($sql, '`nameDigest` IN');
                $found = [];

                foreach ($this->rows as $digest => $row) {
                    $matches = $byName ? $row['nameDigest'] : $digest;

                    if (str_contains($sql, ' IN (') && in_array($matches, $parameters, true)) {
                        $found[] = [...$row, 'digest' => $matches];
                    }
                }

                if (str_contains($sql, '`ordinal` > ?')) {
                    foreach ($this->rows as $row) {
                        if ($row['section'] === $parameters[0] && $row['ordinal'] > $parameters[1]
                            && (!str_contains($sql, 'IS NULL') || $row['claimedBy'] === null)) {
                            $found[] = $row;
                        }
                    }
                }

                usort($found, static fn (array $a, array $b): int => $a['ordinal'] <=> $b['ordinal']);

                return $found;
            },
        ]);
    }
}
