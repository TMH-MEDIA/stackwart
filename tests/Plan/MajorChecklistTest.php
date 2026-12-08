<?php

declare(strict_types=1);

namespace App\Tests\Plan;

use App\Config\Config;
use App\Plan\MajorChecklist;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use PHPUnit\Framework\TestCase;

final class MajorChecklistTest extends TestCase
{
    public function testEveryServiceGetsTheGeneralItems(): void
    {
        $ids = array_column(MajorChecklist::items('qdrant/qdrant', 'v2.0.0'), 'id');

        self::assertSame([MajorChecklist::NOTES, MajorChecklist::BACKUP, MajorChecklist::TIMING], $ids);
    }

    public function testN8nAlsoAsksForTheMigrationReportAndItsInstanceIssues(): void
    {
        $items = MajorChecklist::items('n8nio/n8n', '3.1.0');
        $ids = array_column($items, 'id');

        self::assertContains(MajorChecklist::N8N_REPORT, $ids);
        self::assertContains(MajorChecklist::N8N_INSTANCE, $ids);
        self::assertSame('https://docs.n8n.io/changelog/v30-breaking-changes', $items[0]['link'], 'the 3.0 changes page is linked');
        self::assertCount(5, $items);
    }

    public function testNoDocumentationLinkIsInventedForOtherVersionsOrServices(): void
    {
        self::assertNull(MajorChecklist::items('n8nio/n8n', '4.0.0')[0]['link']);
        self::assertNull(MajorChecklist::items('qdrant/qdrant', '3.0.0')[0]['link']);
    }

    public function testOnlyKnownItemsAreKeptAndEachOnce(): void
    {
        $items = MajorChecklist::items('qdrant/qdrant', 'v2.0.0');

        self::assertSame([MajorChecklist::NOTES, MajorChecklist::BACKUP], MajorChecklist::sanitize($items, ['backup', 'bogus', 'notes', 'notes']));
    }

    public function testTheListIsCompleteOnlyWhenEveryItemIsTicked(): void
    {
        $items = MajorChecklist::items('qdrant/qdrant', 'v2.0.0');

        self::assertFalse(MajorChecklist::isComplete($items, ['notes', 'backup']));
        self::assertTrue(MajorChecklist::isComplete($items, ['timing', 'backup', 'notes']));
        self::assertFalse(MajorChecklist::isComplete([], []));
    }

    public function testTheTicksAreRememberedPerServiceAndVersion(): void
    {
        $settings = new SettingsRepository(new Database(':memory:'), new Config(
            checkIntervalSeconds: 86400,
            notifyChannels: [],
            backupEnabled: false,
            backupPath: null,
            backupVolumeName: 'stackwart-backups',
            backupRetentionDays: 14,
            backupDbHooks: [],
            containerPolicies: [],
            ollamaEnabled: false,
            ollamaHost: 'http://localhost:11434',
            ollamaModels: [],
            ollamaCheckIntervalSeconds: 604800,
        ));
        $key = MajorChecklist::key('n8n', '3.1.0');

        self::assertSame([], $settings->majorChecklist($key));

        $settings->setMajorChecklist($key, ['notes', 'backup']);
        $settings->setMajorChecklist(MajorChecklist::key('n8n', '3.2.0'), ['timing']);

        self::assertSame(['notes', 'backup'], $settings->majorChecklist($key));
        self::assertSame(['timing'], $settings->majorChecklist('n8n@3.2.0'), 'a newer target version starts a new list');

        $settings->setMajorChecklist($key, []);
        self::assertSame([], $settings->majorChecklist($key));
        self::assertSame(['timing'], $settings->majorChecklist('n8n@3.2.0'));
    }
}
