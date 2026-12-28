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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Command;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyReport;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactFileReader;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\StoreTransferServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ApplyOutcome;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\AbstractApiException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use function sprintf;

/**
 * @internal
 */
#[AsCommand(
    name: 'studio-backend-bundle:classificationstore:apply',
    description: 'Apply a classification store configuration file to the store it names, creating and updating '
        . 'but never deleting.'
)]
final class ApplyStoreCommand extends Command
{
    private const string ARGUMENT_FILE = 'file';

    private const string OPTION_DRY_RUN = 'dry-run';

    private const string HELP = <<<'HELP'
        The target is the store the file itself names, by the identifier in its "store" entry: the store that
        carries it is updated, and one is created when no store on this installation does. That is what a
        deployment needs - restoring a configuration onto a fresh instance has no store to be given - and it is
        the only thing this command does. It never regenerates identifiers and never replaces a configuration;
        importing a file into a store of your choosing is the import endpoint's job.

        Apply reads the file incrementally and spills it to a temporary database table, reading it back a chunk
        at a time, so its peak memory no longer scales with the size of the file: it follows the number of rows
        held at once. The apply runs in one transaction that commits whole or not at all. Applying the
        configuration in parts is no longer the fallback for the stock memory limit.

        The apply needs the CREATE TEMPORARY TABLES privilege on the application's database connection. In the
        dev environment the profiling of database statements keeps every statement in memory, and --no-debug
        does not switch it off: set doctrine.dbal.profiling: false there, or run in prod.

        An entry whose identifier the target does not carry is created. An entry whose name the target holds
        under another identifier is skipped and reported, and the stored row is left as it is.
        HELP;

    public function __construct(
        private readonly StoreTransferServiceInterface $storeTransferService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(self::HELP)
            ->addArgument(
                self::ARGUMENT_FILE,
                InputArgument::REQUIRED,
                'The configuration file to apply.'
            )
            ->addOption(
                self::OPTION_DRY_RUN,
                null,
                InputOption::VALUE_NONE,
                'Report what would be created, updated, adopted and refused without writing anything.'
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $path = (string) $input->getArgument(self::ARGUMENT_FILE);
        $dryRun = (bool) $input->getOption(self::OPTION_DRY_RUN);

        if (!ArtifactFileReader::canOpen($path)) {
            $io->getErrorStyle()->error(sprintf('Could not read "%s".', $path));

            return Command::FAILURE;
        }

        try {
            $report = $this->storeTransferService->applyArtifact(
                $path,
                $dryRun,
                // printed as it is decided and not kept, so that the output of an ETIM sized store
                // does not become the one part of this command that grows with it
                static fn (string $line) => $output->writeln($line)
            );
        } catch (AbstractApiException $e) {
            $io->getErrorStyle()->error($e->getMessage());

            return Command::FAILURE;
        }

        return $this->reportOutcome($report, $io, $dryRun);
    }

    /**
     * What the run decided, and whether any of it was written. A dry run reaches the same successful
     * outcome as a real one and has persisted nothing, so it may not report the configuration as
     * applied: a deployment reading the line would take a validation pass for a completed one.
     */
    private function reportOutcome(ApplyReport $report, SymfonyStyle $io, bool $dryRun): int
    {
        $counts = [];
        foreach ($report->getCounts() as $outcome => $count) {
            $counts[] = sprintf('%s: %d', $outcome, $count);
        }

        $io->listing($counts);

        if (!$report->hasConflicts()) {
            $skipped = $report->getCounts()[ApplyOutcome::SKIPPED->value] ?? 0;
            $tail = $skipped > 0
                ? sprintf(', except %d skipped entries that were NOT applied: see the report above.', $skipped)
                : '.';
            $io->success(
                ($dryRun
                    ? 'Dry run: nothing was written; the configuration can be applied'
                    : 'The store configuration was applied')
                . $tail
            );

            return Command::SUCCESS;
        }

        $io->getErrorStyle()->error($report->getNamed(ApplyOutcome::CONFLICT));

        return Command::FAILURE;
    }
}
