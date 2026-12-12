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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Generator;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use function array_chunk;
use function array_fill;
use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function bin2hex;
use function count;
use function hash;
use function implode;
use function json_encode;
use function mb_strtolower;
use function random_bytes;
use function sprintf;

/**
 * The spill on a `TEMPORARY` table of the application's own connection: it is private to the session,
 * so nothing else reads it and nothing has to clean up after a process that died.
 *
 * An entry is addressed by a SHA-256 digest of its section and key, written through `UNHEX(?)` as the
 * primary key. A key column would not do: a `VARCHAR(190)` silently cuts what is longer and the
 * collation of the table folds `Height` into `height` and `Länge` into `Lange`, so two entries the
 * file declares apart would be one row. The name index is a digest too, of the name lowercased in PHP
 * rather than by the collation. Neither a key nor a name reaches a statement as anything but a bound
 * parameter.
 *
 * `ordinal` is the order the file declares the entries in, which is what the first-wins of the name
 * index and the order of the unclaimed entries are read from.
 *
 * @internal
 */
final class TemporaryTableArtifactEntryStore implements ArtifactEntryStoreInterface
{
    private const int CHUNK_SIZE = 200;

    private const string TABLE_PREFIX = 'studio_artifact_spill_';

    private const string LEDGER_SUFFIX = '_ledger';

    private bool $closed = false;

    private bool $repeated = false;

    private ?ArtifactSection $pendingSection = null;

    /**
     * @var array<string, list<string|null>>
     */
    private array $pending = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly ?string $table = null,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function open(): ArtifactEntryStoreInterface
    {
        $spill = new self($this->connection, self::TABLE_PREFIX . bin2hex(random_bytes(8)));

        try {
            $spill->connection->executeStatement(sprintf(
                'CREATE TEMPORARY TABLE %s ('
                . '`entryDigest` BINARY(32) NOT NULL, '
                . '`ordinal` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
                . '`section` VARCHAR(32) CHARACTER SET ascii NOT NULL, '
                . '`nameDigest` BINARY(32) NULL, '
                . '`claimedBy` BIGINT NULL, '
                . '`entryKey` LONGBLOB NOT NULL, '
                . '`entry` LONGBLOB NOT NULL, '
                . 'PRIMARY KEY (`entryDigest`), '
                . 'KEY `byOrdinal` (`ordinal`), '
                . 'KEY `bySection` (`section`, `ordinal`), '
                . 'KEY `byName` (`nameDigest`))',
                $spill->quotedTable()
            ));

            $spill->connection->executeStatement(sprintf(
                'CREATE TEMPORARY TABLE %s ('
                . '`ledgerDigest` BINARY(32) NOT NULL, '
                . '`ledgerValue` LONGBLOB NOT NULL, '
                . 'PRIMARY KEY (`ledgerDigest`))',
                $spill->quotedLedger()
            ));
        } catch (DBALException $e) {
            // whichever of the two tables was created is dropped: the spill is not handed back
            $spill->close();

            throw new DatabaseException(
                'The configuration could not be applied: the database connection cannot create the temporary '
                . 'table the apply reads the file through. It needs the CREATE TEMPORARY TABLES privilege.',
                $e
            );
        }

        return $spill;
    }

    /**
     * {@inheritdoc}
     *
     * The entries are buffered and written a chunk at a time: one statement per entry is ~176,000
     * round trips at the ETIM shape. A repeat inside the chunk is known at once; one against an entry
     * written before is known when the chunk is written, which answers false for the add that wrote it
     * and is remembered for {@see self::flush()}.
     */
    public function add(ArtifactSection $section, string $entryKey, ?string $name, array $entry): bool
    {
        if ($this->pending !== [] && $this->pendingSection !== $section) {
            $this->writePending();
        }

        $digest = ArtifactSpillCodec::digest($section, $entryKey);

        if (isset($this->pending[$digest])) {
            return false;
        }

        $this->pendingSection = $section;
        $this->pending[$digest] = [
            $digest,
            $section->value,
            $name === null ? null : ArtifactSpillCodec::digest($section, mb_strtolower($name)),
            $entryKey,
            json_encode($entry, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ];

        if (count($this->pending) >= self::CHUNK_SIZE) {
            return $this->writePending();
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function flush(): bool
    {
        $this->writePending();
        $repeated = $this->repeated;
        $this->repeated = false;

        return !$repeated;
    }

    /**
     * Writes the buffered chunk as one multi-row statement. Where the statement is refused for a key
     * it already holds, nothing of it was written, and it is written a row at a time so that the repeat
     * is found and the rest are kept.
     *
     * @return bool false where the chunk held an entry already written
     */
    private function writePending(): bool
    {
        $rows = array_values($this->pending);
        $this->pending = [];

        if ($rows === []) {
            return true;
        }

        $row = '(UNHEX(?), ?, UNHEX(?), ?, ?)';

        try {
            $this->connection->executeStatement(
                sprintf(
                    'INSERT INTO %s (`entryDigest`, `section`, `nameDigest`, `entryKey`, `entry`) VALUES %s',
                    $this->quotedTable(),
                    implode(', ', array_fill(0, count($rows), $row))
                ),
                array_merge(...$rows)
            );

            return true;
        } catch (UniqueConstraintViolationException) {
            // fall through to the row by row write
        } catch (DBALException $e) {
            throw $this->failed($e);
        }

        foreach ($rows as $values) {
            try {
                $this->connection->executeStatement(
                    sprintf(
                        'INSERT INTO %s (`entryDigest`, `section`, `nameDigest`, `entryKey`, `entry`) '
                        . 'VALUES (UNHEX(?), ?, UNHEX(?), ?, ?)',
                        $this->quotedTable()
                    ),
                    $values
                );
            } catch (UniqueConstraintViolationException) {
                $this->repeated = true;
            } catch (DBALException $e) {
                throw $this->failed($e);
            }
        }

        return !$this->repeated;
    }

    private function failed(DBALException $e): DatabaseException
    {
        return new DatabaseException(
            'The configuration could not be read through the temporary table: ' . $e->getMessage(),
            $e
        );
    }

    /**
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     *
     * @throws DatabaseException
     */
    private function wrap(callable $call): mixed
    {
        try {
            return $call();
        } catch (DBALException $e) {
            throw $this->failed($e);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function clearSection(ArtifactSection $section): void
    {
        $this->writePending();
        $this->repeated = false;

        $this->wrap(fn () => $this->connection->executeStatement(
            sprintf('DELETE FROM %s WHERE `section` = ?', $this->quotedTable()),
            [$section->value]
        ));
    }

    /**
     * {@inheritdoc}
     */
    public function findByKeys(ArtifactSection $section, array $entryKeys): array
    {
        $this->writePending();
        $digests = array_map(fn (string $key): string => ArtifactSpillCodec::digest($section, $key), $entryKeys);
        $found = [];

        foreach ($this->read('`entryDigest`', $digests) as $row) {
            $found[(string) $row['entryKey']] = $this->hydrate($row);
        }

        return $found;
    }

    /**
     * {@inheritdoc}
     */
    public function findByNames(ArtifactSection $section, array $names): array
    {
        $this->writePending();
        $namesByDigest = [];
        foreach ($names as $name) {
            $namesByDigest[ArtifactSpillCodec::digest($section, mb_strtolower($name))][] = $name;
        }

        $first = [];
        // the earliest entry of each name is chosen in SQL, so that a name carried by many keys does not
        // bring all of their payloads into PHP: the first pass reads two small columns, the second
        // reads the payloads of the chosen entries only
        foreach (array_chunk(array_keys($namesByDigest), self::CHUNK_SIZE) as $chunk) {
            $ordinals = $this->wrap(fn () => $this->connection->fetchFirstColumn(
                sprintf(
                    'SELECT MIN(`ordinal`) FROM %s WHERE `nameDigest` IN (%s) GROUP BY `nameDigest`',
                    $this->quotedTable(),
                    ArtifactSpillCodec::placeholders(count($chunk))
                ),
                $chunk
            ));

            if ($ordinals === []) {
                continue;
            }

            $rows = $this->wrap(fn () => $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT LOWER(HEX(`nameDigest`)) AS `digest`, `entryKey`, `claimedBy`, `entry` FROM %s '
                    . 'WHERE `ordinal` IN (%s)',
                    $this->quotedTable(),
                    implode(', ', array_fill(0, count($ordinals), '?'))
                ),
                $ordinals
            ));

            foreach ($rows as $row) {
                $first[(string) $row['digest']] = $this->hydrate($row);
            }
        }

        $found = [];
        foreach ($first as $digest => $entry) {
            foreach ($namesByDigest[$digest] as $name) {
                $found[$name] = $entry;
            }
        }

        return $found;
    }

    /**
     * {@inheritdoc}
     */
    public function claim(ArtifactSection $section, array $claims): void
    {
        if ($claims === []) {
            return;
        }

        $when = [];
        $parameters = [];
        $digests = [];
        foreach ($claims as $entryKey => $claimedBy) {
            $digest = ArtifactSpillCodec::digest($section, (string) $entryKey);
            $when[] = 'WHEN UNHEX(?) THEN ?';
            $parameters[] = $digest;
            $parameters[] = $claimedBy;
            $digests[] = $digest;
        }

        $this->writePending();
        $this->wrap(fn () => $this->connection->executeStatement(
            sprintf(
                'UPDATE %s SET `claimedBy` = CASE `entryDigest` %s END WHERE `entryDigest` IN (%s)',
                $this->quotedTable(),
                implode(' ', $when),
                ArtifactSpillCodec::placeholders(count($digests))
            ),
            [...$parameters, ...$digests]
        ));
    }

    /**
     * {@inheritdoc}
     */
    public function remember(array $values): void
    {
        foreach (array_chunk($values, self::CHUNK_SIZE, true) as $chunk) {
            $parameters = [];
            foreach ($chunk as $key => $value) {
                $parameters[] = hash('sha256', (string) $key);
                $parameters[] = $value;
            }

            $this->wrap(fn () => $this->connection->executeStatement(
                sprintf(
                    'INSERT INTO %s (`ledgerDigest`, `ledgerValue`) VALUES %s '
                    . 'ON DUPLICATE KEY UPDATE `ledgerValue` = VALUES(`ledgerValue`)',
                    $this->quotedLedger(),
                    implode(', ', array_fill(0, count($chunk), '(UNHEX(?), ?)'))
                ),
                $parameters
            ));
        }
    }

    /**
     * {@inheritdoc}
     */
    public function recall(array $keys): array
    {
        $keysByDigest = [];
        foreach ($keys as $key) {
            $keysByDigest[hash('sha256', $key)] = $key;
        }

        $found = [];
        foreach (array_chunk(array_keys($keysByDigest), self::CHUNK_SIZE) as $chunk) {
            $rows = $this->wrap(fn () => $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT LOWER(HEX(`ledgerDigest`)) AS `digest`, `ledgerValue` FROM %s '
                    . 'WHERE `ledgerDigest` IN (%s)',
                    $this->quotedLedger(),
                    ArtifactSpillCodec::placeholders(count($chunk))
                ),
                $chunk
            ));

            foreach ($rows as $row) {
                $found[$keysByDigest[(string) $row['digest']]] = (string) $row['ledgerValue'];
            }
        }

        return $found;
    }

    /**
     * {@inheritdoc}
     */
    public function entries(ArtifactSection $section): Generator
    {
        yield from $this->cursor($section, '');
    }

    /**
     * {@inheritdoc}
     */
    public function unclaimed(ArtifactSection $section): Generator
    {
        yield from $this->cursor($section, ' AND `claimedBy` IS NULL');
    }

    /**
     * {@inheritdoc}
     */
    public function close(): void
    {
        if ($this->closed || $this->table === null) {
            return;
        }

        $this->closed = true;
        $this->pending = [];

        try {
            $this->connection->executeStatement(
                sprintf('DROP TEMPORARY TABLE IF EXISTS %s, %s', $this->quotedTable(), $this->quotedLedger())
            );
        } catch (DBALException) {
            // a temporary table belongs to its session: where the DROP cannot be run the connection is
            // gone and the table with it, and close() runs in a finally after the commit, where a throw
            // would report a committed apply as failed or replace the writer's own exception
        }
    }

    /**
     * The entries of a section a chunk at a time, after the ordinal of the last one handed back: a
     * result read whole is the artifact in PHP again, and an offset would skip what a claim moved.
     *
     * @return Generator<string, array<string, mixed>>
     */
    private function cursor(ArtifactSection $section, string $condition): Generator
    {
        $after = 0;
        $this->writePending();

        do {
            $rows = $this->wrap(fn () => $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT `ordinal`, `entryKey`, `entry` FROM %s WHERE `section` = ?%s AND `ordinal` > ? '
                    . 'ORDER BY `ordinal` LIMIT %d',
                    $this->quotedTable(),
                    $condition,
                    self::CHUNK_SIZE
                ),
                [$section->value, $after]
            ));

            foreach ($rows as $row) {
                $after = (int) $row['ordinal'];

                yield (string) $row['entryKey'] => ArtifactSpillCodec::decode($row['entry']);
            }
        } while (count($rows) === self::CHUNK_SIZE);
    }

    /**
     * The rows of one digest column that match the digests, in the file's order.
     *
     * @param list<string> $digests
     *
     * @return list<array<string, mixed>>
     */
    private function read(string $column, array $digests): array
    {
        $digests = array_values(array_unique($digests));
        $rows = [];

        foreach (array_chunk($digests, self::CHUNK_SIZE) as $chunk) {
            $rows = [...$rows, ...$this->wrap(fn () => $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT LOWER(HEX(%1$s)) AS `digest`, `entryKey`, `claimedBy`, `entry` FROM %2$s '
                    . 'WHERE %1$s IN (%3$s) ORDER BY `ordinal`',
                    $column,
                    $this->quotedTable(),
                    ArtifactSpillCodec::placeholders(count($chunk))
                ),
                $chunk
            ))];
        }

        return $rows;
    }

    private function quotedTable(): string
    {
        return $this->connection->quoteIdentifier((string) $this->table);
    }

    private function quotedLedger(): string
    {
        return $this->connection->quoteIdentifier($this->table . self::LEDGER_SUFFIX);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ArtifactStoredEntry
    {
        return new ArtifactStoredEntry(
            (string) $row['entryKey'],
            $row['claimedBy'] === null ? null : (int) $row['claimedBy'],
            ArtifactSpillCodec::decode($row['entry'])
        );
    }
}
