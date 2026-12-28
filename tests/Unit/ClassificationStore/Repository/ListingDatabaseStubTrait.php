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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Repository;

use Doctrine\DBAL\Connection;
use Pimcore;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The repositories build their listings with `new Listing()`, so a listing cannot be injected.
 * This stands in for the connection a listing resolves through `Pimcore\Db`, which lets a test call
 * the repository's public entry point and assert on the statement that reaches the database, and on
 * the rows the repository hands back. There is no database in the unit suite, so the stub returns
 * its rows verbatim: the ORDER BY is the observable part of the ordering contract, the row order is
 * what proves the repository passes the result through unsorted.
 *
 * @internal
 */
trait ListingDatabaseStubTrait
{
    private const string CONNECTION_SERVICE_ID = 'doctrine.dbal.default_connection';

    /**
     * @var list<string>
     */
    private array $executedQueries = [];

    /**
     * @var list<string>
     */
    private array $executedCountQueries = [];

    /**
     * @var list<array<mixed>>
     */
    private array $executedParameters = [];

    /**
     * @var list<array<mixed>>
     */
    private array $executedCountParameters = [];

    private ?KernelInterface $kernelBeforeStub = null;

    private bool $kernelStubbed = false;

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function stubDatabaseReturning(array $rows, int $totalCount = 0): void
    {
        $connection = $this->makeEmpty(Connection::class, [
            'quoteIdentifier' => static fn (string $identifier): string => '`' . $identifier . '`',
            'quote' => static fn (string $value): string => "'" . $value . "'",
            'fetchAllAssociative' => function (string $query, array $parameters = []) use ($rows): array {
                $this->executedQueries[] = $query;
                $this->executedParameters[] = $parameters;

                return $rows;
            },
            // the COUNT(*) a listing answers getTotalCount() with
            'fetchOne' => function (string $query, array $parameters = []) use ($totalCount): int {
                $this->executedCountQueries[] = $query;
                $this->executedCountParameters[] = $parameters;

                return $totalCount;
            },
        ]);

        $container = new Container();
        $container->set(self::CONNECTION_SERVICE_ID, $connection);

        // A test may stub twice (two listings in one test): only the first call sees the real kernel,
        // a second capture would record the first stub and leak it into the next test.
        if (!$this->kernelStubbed) {
            $this->kernelBeforeStub = Pimcore::getKernel();
        }
        $this->kernelStubbed = true;
        Pimcore::setKernel($this->makeEmpty(KernelInterface::class, ['getContainer' => $container]));
    }

    private function getExecutedQuery(): string
    {
        $this->assertCount(1, $this->executedQueries, 'Expected the entry point to run a single query.');

        return $this->executedQueries[0];
    }

    private function getExecutedCountQuery(): string
    {
        $this->assertCount(1, $this->executedCountQueries, 'Expected the entry point to run a single count.');

        return $this->executedCountQueries[0];
    }

    /**
     * The values bound to the statement, in the order the placeholders appear in it.
     *
     * @return array<mixed>
     */
    private function getExecutedParameters(): array
    {
        $this->assertCount(1, $this->executedParameters, 'Expected the entry point to run a single query.');

        return $this->executedParameters[0];
    }

    /**
     * @return array<mixed>
     */
    private function getExecutedCountParameters(): array
    {
        $this->assertCount(1, $this->executedCountParameters, 'Expected the entry point to run a single count.');

        return $this->executedCountParameters[0];
    }

    protected function _after(): void
    {
        $this->executedQueries = [];
        $this->executedCountQueries = [];
        $this->executedParameters = [];
        $this->executedCountParameters = [];

        if (!$this->kernelStubbed) {
            return;
        }

        // The suite is shuffled and Pimcore::setKernel() does not take null, so put the previous
        // kernel back the only way there is.
        (new ReflectionProperty(Pimcore::class, 'kernel'))->setValue(null, $this->kernelBeforeStub);
        $this->kernelStubbed = false;
    }
}
