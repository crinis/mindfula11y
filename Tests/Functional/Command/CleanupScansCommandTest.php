<?php

declare(strict_types=1);

/*
 * Mindful A11y extension for TYPO3 integrating accessibility tools into the backend.
 * Copyright (C) 2026  Mindful Markup, Felix Spittel
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 */

namespace MindfulMarkup\MindfulA11y\Tests\Functional\Command;

use MindfulMarkup\MindfulA11y\Command\CleanupScansCommand;
use MindfulMarkup\MindfulA11y\Service\ScanStateService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class CleanupScansCommandTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['install'];
    protected array $testExtensionsToLoad = ['mindfulmarkup/mindfula11y'];

    public static function thresholds(): array
    {
        return [
            'default of thirty days' => [[], Command::SUCCESS, true],
            'decimal seconds' => [['--seconds' => '60'], Command::SUCCESS, false],
            'zero-padded seconds' => [['--seconds' => '0060'], Command::SUCCESS, false],
            'unit suffix' => [['--seconds' => '30d'], Command::INVALID, true],
            'fraction' => [['--seconds' => '1.5'], Command::INVALID, true],
            'zero' => [['--seconds' => '0'], Command::INVALID, true],
            'negative' => [['--seconds' => '-1'], Command::INVALID, true],
            'integer overflow' => [['--seconds' => PHP_INT_MAX . '0'], Command::INVALID, true],
        ];
    }

    #[DataProvider('thresholds')]
    public function testCleanupValidatesTheThresholdBeforeClearingScanIds(array $options, int $status, bool $keepRecent): void
    {
        $pool = $this->get(ConnectionPool::class);
        $db = $pool->getConnectionForTable('pages');
        foreach ([1 => 300, 2 => 31 * 86400] as $uid => $age) {
            $db->insert('pages', [
                'uid' => $uid,
                'pid' => 0,
                ScanStateService::FIELD_SCAN_ID => 'scan-' . $uid,
                ScanStateService::FIELD_SCAN_UPDATED => time() - $age,
            ]);
        }

        $tester = new CommandTester(new CleanupScansCommand($pool));
        self::assertSame($status, $tester->execute($options));
        $ids = $db->select([ScanStateService::FIELD_SCAN_ID], 'pages', [], [], ['uid' => 'ASC'])->fetchFirstColumn();
        self::assertSame([$keepRecent ? 'scan-1' : '', $status === Command::INVALID ? 'scan-2' : ''], $ids);
    }
}
