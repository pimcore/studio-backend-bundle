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
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\ParameterType;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelDetail;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\EntityLabelReader;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use function array_keys;
use function sprintf;
use function str_contains;

/**
 * The one read behind the language-column grid, asserted on the statement that reaches the database
 * rather than on rows a stub hands back.
 *
 * What is part of its contract and not observable from the service above it: it is ONE statement
 * for a whole page (asking per row is what this endpoint exists to replace), it is driven from the
 * table that scopes an entity to its store, so an entity of another store is not answered, and the
 * join is an outer one, so an entity carrying no label is still answered - which is every entity of
 * a store that holds no labels at all.
 *
 * @internal
 */
final class EntityLabelReaderTest extends Unit
{
    private const int STORE_ID = 7;

    private const string LABELS_TABLE = 'classificationstore_labels';

    private const string KEYS_TABLE = 'classificationstore_keys';

    private const string LANGUAGE_DE = 'de';

    private const string LANGUAGE_EN = 'en';

    /**
     * Every statement the reader ran, in order.
     *
     * @var list<array{query: string, parameters: array<int, mixed>, types: array<int, mixed>}>
     */
    private array $statements = [];

    protected function _before(): void
    {
        $this->statements = [];
    }

    /**
     * @return array<string, array{0: LabelEntityType, 1: string}>
     */
    public static function listedLevels(): array
    {
        return [
            'collections' => [LabelEntityType::Collection, 'classificationstore_collections'],
            'groups' => [LabelEntityType::Group, 'classificationstore_groups'],
            'sub groups' => [LabelEntityType::SubGroup, 'classificationstore_subgroups'],
            'keys' => [LabelEntityType::Key, self::KEYS_TABLE],
        ];
    }

    /**
     * @dataProvider listedLevels
     */
    public function testEveryListedLevelIsDrivenFromTheTableThatScopesItToTheStore(
        LabelEntityType $entityType,
        string $table
    ): void {
        $this->read([], [1], $entityType);

        $query = $this->getSingleStatement()['query'];
        $this->assertTrue(str_contains($query, sprintf('FROM `%s` `e`', $table)), $query);
        $this->assertTrue(str_contains($query, 'WHERE `e`.`storeId` = ? AND `e`.`id` IN (?)'), $query);
    }

    public function testThePageIsOneStatementThatBindsTheTypeTheStoreAndTheIdsAsAList(): void
    {
        $this->read([], [11, 12, 13]);

        $statement = $this->getSingleStatement();
        $this->assertSame([LabelEntityType::Key->value, self::STORE_ID, [11, 12, 13]], $statement['parameters']);
        $this->assertSame(
            [ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::INTEGER],
            $statement['types']
        );
    }

    public function testTheLabelsAreReachedThroughTheLeadingPartOfTheirPrimaryKey(): void
    {
        $this->read([], [1]);

        $query = $this->getSingleStatement()['query'];
        $this->assertTrue(
            str_contains(
                $query,
                sprintf(
                    'LEFT JOIN `%s` `l` ON `l`.`entityType` = ? AND `l`.`entityId` = `e`.`id`',
                    self::LABELS_TABLE
                )
            ),
            $query
        );
        $this->assertTrue(str_contains($query, 'ORDER BY `e`.`id` ASC, `l`.`language` ASC'), $query);
    }

    /**
     * The blocker this endpoint was added for: a store holding no labels still answers a list per
     * entity, so the grid draws every row and every cell is there to be filled in.
     */
    public function testAnEntityCarryingNoLabelIsAnsweredWithAnEmptyList(): void
    {
        $labels = $this->read([
            ['entityId' => 11, 'language' => null, 'title' => null, 'description' => null],
            ['entityId' => 12, 'language' => null, 'title' => null, 'description' => null],
        ], [11, 12]);

        $this->assertSame([11 => [], 12 => []], $labels);
    }

    public function testEachEntityKeepsItsOwnLabelsInTheOrderTheDatabaseAnsweredThem(): void
    {
        $labels = $this->read([
            ['entityId' => 11, 'language' => self::LANGUAGE_DE, 'title' => 'Gewicht', 'description' => 'in kg'],
            ['entityId' => 11, 'language' => self::LANGUAGE_EN, 'title' => 'Weight', 'description' => null],
            ['entityId' => 12, 'language' => null, 'title' => null, 'description' => null],
        ], [11, 12]);

        $this->assertSame([11, 12], array_keys($labels));
        $this->assertCount(2, $labels[11]);
        $this->assertSame(self::LANGUAGE_DE, $labels[11][0]->getLanguage());
        $this->assertSame('Gewicht', $labels[11][0]->getTitle());
        $this->assertSame('in kg', $labels[11][0]->getDescription());
        $this->assertSame(self::LANGUAGE_EN, $labels[11][1]->getLanguage());
        $this->assertNull($labels[11][1]->getDescription());
        $this->assertSame([], $labels[12]);
    }

    public function testNoIdsRunNoStatementAtAll(): void
    {
        $this->assertSame([], $this->read([], []));
        $this->assertSame([], $this->statements);
    }

    public function testADatabaseFailureIsWrapped(): void
    {
        $failure = $this->createMock(DBALException::class);
        $connection = $this->makeEmpty(Connection::class, [
            'fetchAllAssociative' => static function () use ($failure): array {
                throw $failure;
            },
        ]);

        $this->expectException(DatabaseException::class);

        (new EntityLabelReader($connection))->getByEntities(self::STORE_ID, LabelEntityType::Key, [1]);
    }

    /**
     * @param list<array<string, mixed>> $rows the rows the statement answers with
     * @param int[] $entityIds
     *
     * @return array<int, LabelDetail[]>
     */
    private function read(array $rows, array $entityIds, LabelEntityType $entityType = LabelEntityType::Key): array
    {
        return (new EntityLabelReader($this->createConnection($rows)))
            ->getByEntities(self::STORE_ID, $entityType, $entityIds);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function createConnection(array $rows): Connection
    {
        return $this->makeEmpty(Connection::class, [
            'fetchAllAssociative' => function (
                string $query,
                array $parameters = [],
                array $types = []
            ) use ($rows): array {
                $this->statements[] = ['query' => $query, 'parameters' => $parameters, 'types' => $types];

                return $rows;
            },
        ]);
    }

    /**
     * @return array{query: string, parameters: array<int, mixed>, types: array<int, mixed>}
     */
    private function getSingleStatement(): array
    {
        $this->assertCount(1, $this->statements, 'Expected the page to be read in a single statement.');

        return $this->statements[0];
    }
}
