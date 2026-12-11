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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Command;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Command\ApplyStoreCommand;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyReport;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\StoreTransferServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ApplyOutcome;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use function file_put_contents;
use function preg_replace;
use function strpos;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * What the command says it did. A dry run decides the same outcomes a real run does and writes none
 * of them, so the line it ends on is the only thing telling a deployment the two apart.
 *
 * @internal
 */
final class ApplyStoreCommandTest extends Unit
{
    private const string ARTIFACT = '{"store":{"identifier":"01STORE","name":"ETIM"}}';

    private string $path = '';

    /**
     * The help says what is true of the apply now: it reads the file incrementally, so its peak does
     * no longer scales with the file and no absolute figure is claimed; the statements that said
     * otherwise - raise the limit, or apply the configuration in parts - are gone. What an operator has to act on
     * comes after what changed for them.
     */
    public function testTheHelpStatesWhatTheMemoryBehaviourIsNow(): void
    {
        $help = preg_replace(
            '/\s+/',
            ' ',
            (new ApplyStoreCommand($this->makeEmpty(StoreTransferServiceInterface::class)))->getHelp()
        );

        $statements = [
            'reads the file incrementally',
            'no longer scales with the size of the file',
            'commits whole or not at all',
            'no longer the fallback',
            'CREATE TEMPORARY TABLES privilege',
            '--no-debug does not switch it off',
            'doctrine.dbal.profiling: false',
        ];

        $offset = -1;
        foreach ($statements as $statement) {
            $position = strpos($help, $statement);
            $this->assertNotFalse($position, $statement);
            $this->assertGreaterThan($offset, $position, $statement);
            $offset = $position;
        }

        foreach (['grows with the number of entities the file holds', 'roughly 222 MB', 'Raise memory_limit', 'applied in parts', '128M', 'split into parts', 'default memory limit'] as $gone) {
            $this->assertStringNotContainsString($gone, $help);
        }
    }

    /**
     * The service is handed the file the command was given and not what is in it.
     */
    public function testTheServiceIsHandedTheFileAndNotItsBytes(): void
    {
        $handed = null;
        $service = $this->makeEmpty(StoreTransferServiceInterface::class, [
            'applyArtifact' => function (string $path) use (&$handed): ApplyReport {
                $handed = $path;

                return $this->createReport();
            },
        ]);

        (new CommandTester(new ApplyStoreCommand($service)))->execute(['file' => $this->path]);

        $this->assertSame($this->path, $handed);
    }

    /**
     * A successful dry run reaches the same branch a successful apply does. Reporting it as applied
     * would make a validation-only deployment step look like a completed one.
     */
    public function testASuccessfulDryRunReportsThatNothingWasWritten(): void
    {
        $tester = $this->createTester($this->createReport());
        $status = $tester->execute(['file' => $this->path, '--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertStringContainsString('Dry run', $tester->getDisplay());
        $this->assertStringContainsString('nothing was written', $tester->getDisplay());
        $this->assertStringNotContainsString('was applied', $tester->getDisplay());
    }

    public function testASuccessfulApplyReportsTheConfigurationApplied(): void
    {
        $tester = $this->createTester($this->createReport());
        $status = $tester->execute(['file' => $this->path]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertStringContainsString('was applied', $tester->getDisplay());
        $this->assertStringNotContainsString('Dry run', $tester->getDisplay());
    }

    /**
     * A dry run that found a refusal fails on it, so that the deployment step stops before the real
     * apply rather than after it.
     */
    public function testARefusedDryRunFailsAndNamesTheRefusal(): void
    {
        $report = new ApplyReport();
        $report->record(ApplyOutcome::CONFLICT, 'group "Measurements": the name is already another entry\'s');

        $tester = $this->createTester($report);
        $status = $tester->execute(['file' => $this->path, '--dry-run' => true]);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('Measurements', $tester->getDisplay());
    }

    public function testAFileThatCannotBeReadFails(): void
    {
        $tester = $this->createTester($this->createReport());
        $status = $tester->execute(['file' => $this->path . '.missing']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('Could not read', $tester->getDisplay());
    }

    /**
     * Whatever the reader can open is handed on, so a stream wrapper the old whole-file read took is
     * not refused by a narrower check of the command's own.
     */
    public function testASourceTheReaderCanOpenButIsNotAPlainFileIsHandedOn(): void
    {
        $handed = null;
        $service = $this->makeEmpty(StoreTransferServiceInterface::class, [
            'applyArtifact' => function (string $path) use (&$handed): ApplyReport {
                $handed = $path;

                return $this->createReport();
            },
        ]);
        $source = 'data://text/plain,{}';

        $status = (new CommandTester(new ApplyStoreCommand($service)))->execute(['file' => $source]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame($source, $handed);
    }

    public function testADirectoryIsRefusedAsAFileThatCannotBeRead(): void
    {
        $tester = $this->createTester($this->createReport());

        $this->assertSame(Command::FAILURE, $tester->execute(['file' => sys_get_temp_dir()]));
        $this->assertStringContainsString('Could not read', $tester->getDisplay());
    }

    protected function _before(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'artifact');
        file_put_contents($this->path, self::ARTIFACT);
    }

    protected function _after(): void
    {
        if ($this->path !== '') {
            @unlink($this->path);
        }
    }

    private function createReport(): ApplyReport
    {
        $report = new ApplyReport();
        $report->record(ApplyOutcome::CREATED, 'group "Measurements"');

        return $report;
    }

    private function createTester(ApplyReport $report): CommandTester
    {
        $service = $this->makeEmpty(StoreTransferServiceInterface::class, [
            'applyArtifact' => $report,
        ]);

        return new CommandTester(new ApplyStoreCommand($service));
    }
}
