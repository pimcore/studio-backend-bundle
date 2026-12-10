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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Label;

use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\StoreLanguageStorage;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use function sprintf;
use function str_contains;
use function substr_count;

/**
 * The one read behind the editor's language pickers, asserted on the statement that reaches the
 * database rather than on rows a stub hands back.
 *
 * Three things are part of its contract and none of them is observable from the service above it:
 * it is ONE statement whatever the store holds (a real ETIM store has thousands of keys, so a
 * statement per entity is not a slower version of this - it is a different endpoint), it is scoped
 * to the store it was asked for at every level, and it leaves the store level out, because the
 * store entry stopped being a localized level and a label row addressing it belongs to no store
 * this read can see.
 *
 * There is no database in the unit suite, so the scoping and the exclusion are asserted where they
 * live, which is the statement: no stub can leave out rows a real statement would never return.
 *
 * @internal
 */
final class StoreLanguageStorageTest extends Unit
{
    private const int STORE_ID = 7;

    private const string LABELS_TABLE = 'classificationstore_labels';

    private const string COLLECTIONS_TABLE = 'classificationstore_collections';

    private const string GROUPS_TABLE = 'classificationstore_groups';

    private const string SUB_GROUPS_TABLE = 'classificationstore_subgroups';

    private const string KEYS_TABLE = 'classificationstore_keys';

    private const string STORES_TABLE = 'classificationstore_stores';

    /**
     * Every statement the storage ran, in order.
     *
     * @var list<array{query: string, parameters: array<int, mixed>}>
     */
    private array $statements = [];

    protected function _before(): void
    {
        $this->statements = [];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function localizedLevels(): array
    {
        return [
            'collections' => ['collection', self::COLLECTIONS_TABLE],
            'groups' => ['group', self::GROUPS_TABLE],
            'sub groups' => ['subgroup', self::SUB_GROUPS_TABLE],
            'keys' => ['key', self::KEYS_TABLE],
        ];
    }

    /**
     * @dataProvider localizedLevels
     */
    public function testEveryLocalizedLevelIsReadAndScopedToTheStore(string $level, string $table): void
    {
        $this->read([]);

        $query = $this->getSingleStatement()['query'];
        $this->assertTrue(
            str_contains($query, sprintf('SELECT \'%s\' AS `entityType`, `id` FROM `%s` WHERE `storeId` = ?', $level, $table)),
            $query
        );
    }

    public function testTheStoreLevelIsNotRead(): void
    {
        $this->read([]);

        $query = $this->getSingleStatement()['query'];
        $this->assertFalse(str_contains($query, self::STORES_TABLE), $query);
        $this->assertFalse(str_contains($query, '\'store\''), $query);
    }

    public function testTheWholeReadIsOneStatementAndBindsTheStoreOncePerLevel(): void
    {
        $this->read([]);

        $statement = $this->getSingleStatement();
        $this->assertSame(
            [self::STORE_ID, self::STORE_ID, self::STORE_ID, self::STORE_ID],
            $statement['parameters']
        );
        $this->assertSame(4, substr_count($statement['query'], 'UNION ALL') + 1, $statement['query']);
    }

    public function testTheLabelsAreReachedThroughTheirPrimaryKeyDistinctlyAndOrdered(): void
    {
        $this->read([]);

        $query = $this->getSingleStatement()['query'];
        $this->assertTrue(str_contains($query, 'SELECT DISTINCT `l`.`language`'), $query);
        $this->assertTrue(str_contains($query, sprintf('FROM `%s` `l`', self::LABELS_TABLE)), $query);
        $this->assertTrue(
            str_contains($query, 'ON `e`.`entityType` = `l`.`entityType` AND `e`.`id` = `l`.`entityId`'),
            $query
        );
        $this->assertTrue(str_contains($query, 'ORDER BY `l`.`language`'), $query);
    }

    public function testTheLanguagesAreHandedOnAsTheDatabaseOrderedThem(): void
    {
        $this->assertSame(['de', 'en', 'fr'], $this->read(['de', 'en', 'fr']));
    }

    /**
     * A language column holding nothing is not a locale; it would reach a picker as a nameless
     * option and, picked, write label rows under the empty language.
     */
    public function testARowThatIsNotALocaleIsLeftOut(): void
    {
        $this->assertSame(['de'], $this->read(['de', '', null]));
    }

    public function testADatabaseFailureIsWrapped(): void
    {
        $failure = $this->createMock(DBALException::class);
        $connection = $this->makeEmpty(Connection::class, [
            'fetchFirstColumn' => static function () use ($failure): array {
                throw $failure;
            },
        ]);

        $this->expectException(DatabaseException::class);

        (new StoreLanguageStorage($connection))->getLanguages(self::STORE_ID);
    }

    /**
     * @param list<mixed> $rows the column the statement answers with
     *
     * @return string[]
     */
    private function read(array $rows): array
    {
        return (new StoreLanguageStorage($this->createConnection($rows)))->getLanguages(self::STORE_ID);
    }

    /**
     * @param list<mixed> $rows
     */
    private function createConnection(array $rows): Connection
    {
        return $this->makeEmpty(Connection::class, [
            'fetchFirstColumn' => function (string $query, array $parameters = []) use ($rows): array {
                $this->statements[] = ['query' => $query, 'parameters' => $parameters];

                return $rows;
            },
        ]);
    }

    /**
     * @return array{query: string, parameters: array<int, mixed>}
     */
    private function getSingleStatement(): array
    {
        $this->assertCount(1, $this->statements, 'Expected the read to run a single statement.');

        return $this->statements[0];
    }
}
