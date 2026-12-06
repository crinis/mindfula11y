<?php

declare(strict_types=1);

/*
 * Mindful A11y extension for TYPO3 integrating accessibility tools into the backend.
 * Copyright (C) 2025  Mindful Markup, Felix Spittel
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 */

namespace MindfulMarkup\MindfulA11y\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use MindfulMarkup\MindfulA11y\Service\ScanStateService;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Command for cleaning up old accessibility scan IDs.
 *
 * Output is plain English on purpose: CLI/scheduler runs have no editor
 * language, and a missing label would turn the previous localized variant
 * into a sprintf(null) TypeError.
 */
#[AsCommand(
    name: 'mindfula11y:cleanupscans',
    description: 'Clean up old accessibility scan IDs based on a configurable age threshold (default: 30 days).',
)]
class CleanupScansCommand extends Command
{
    public function __construct(
        protected readonly ConnectionPool $connectionPool,
    ) {
        parent::__construct();
    }

    /**
     * Configure the command.
     */
    protected function configure(): void
    {
        $this->addOption(
            'seconds',
            's',
            InputOption::VALUE_REQUIRED,
            'Number of seconds after which scan IDs should be considered old (default: 2592000 = 30 days)',
            2592000
        );
    }

    /**
     * Execute the command.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     *
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $value = trim((string)$input->getOption('seconds'));
        // Allow zero-padded decimal input. Validate the entire value and PHP's
        // integer range before using it as a cutoff for a site-wide UPDATE.
        $seconds = filter_var(ctype_digit($value) ? ltrim($value, '0') : $value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($seconds === false) {
            $io->error('The --seconds option must be a positive integer.');
            return Command::INVALID;
        }

        $cutoffTimestamp = time() - $seconds;

        $io->info(sprintf(
            'Finding scan IDs older than %d seconds (before %s)...',
            $seconds,
            date('Y-m-d H:i:s', $cutoffTimestamp)
        ));

        // Perform the cleanup in a single direct UPDATE. This deliberately
        // bypasses DataHandler: the two fields are internal scanner
        // bookkeeping with no editorial meaning, the CLI/scheduler context has
        // no acting backend user, and per-row DataHandler runs would only add
        // history noise. Note that QueryBuilder restrictions are NOT applied
        // to UPDATE statements — stale scan state is intentionally cleared on
        // every matching row, deleted pages and workspace versions included.
        $updateQuery = $this->connectionPool->getQueryBuilderForTable('pages');
        $updateQuery->getRestrictions()->removeAll();

        $cleanedCount = $updateQuery
            ->update('pages')
            ->set(ScanStateService::FIELD_SCAN_ID, '')
            ->set(ScanStateService::FIELD_SCAN_UPDATED, 0)
            ->where(
                $updateQuery->expr()->and(
                    $updateQuery->expr()->isNotNull(ScanStateService::FIELD_SCAN_ID),
                    $updateQuery->expr()->neq(ScanStateService::FIELD_SCAN_ID, $updateQuery->createNamedParameter('')),
                    $updateQuery->expr()->lt(ScanStateService::FIELD_SCAN_UPDATED, $updateQuery->createNamedParameter($cutoffTimestamp))
                )
            )
            ->executeStatement();

        if ($cleanedCount === 0) {
            $io->success('No old scan IDs found to clean up.');
            return Command::SUCCESS;
        }

        $io->success(sprintf(
            'Successfully cleaned up %d old scan IDs.',
            $cleanedCount
        ));

        return Command::SUCCESS;
    }
}
