<?php

declare(strict_types=1);

namespace App\Tests\Dashboard;

use App\Dashboard\Format;
use App\Dashboard\OllamaActions;
use App\Ollama\OllamaInventoryResult;
use PHPUnit\Framework\TestCase;

final class OllamaActionsTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function badNames(): array
    {
        return [
            'empty' => [''],
            'spaces inside' => ['llama 3'],
            'shell' => ['llama3; rm -rf /'],
            'backticks' => ['`id`'],
            'leading dash' => ['-rf'],
            'path walk' => ['a/../b'],
            'quote' => ['a"b'],
            'too long' => [str_repeat('a', 201)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badNames')]
    public function testDangerousOrBrokenNamesAreRefused(string $name): void
    {
        $this->expectException(\RuntimeException::class);

        OllamaActions::validModelName($name);
    }

    public function testNamesAreTrimmedAndGetTheirLatestTag(): void
    {
        self::assertSame('llama3.2:3b', OllamaActions::validModelName('  llama3.2:3b '));
        self::assertSame('mistral:latest', OllamaActions::validModelName('mistral'));
        self::assertSame('someone/model:q4_K_M', OllamaActions::validModelName('someone/model:q4_K_M'));
    }

    public function testOnlyInstalledModelsWithANewerStandAreListedForUpdateAndTheirSizeIsAdded(): void
    {
        $installed = new OllamaInventoryResult('h', true, [
            ['name' => 'a:latest', 'size' => 100, 'digest' => 'old', 'modifiedAt' => ''],
            ['name' => 'b:latest', 'size' => 200, 'digest' => 'same', 'modifiedAt' => ''],
            ['name' => 'c:latest', 'size' => 400, 'digest' => 'old', 'modifiedAt' => ''],
        ], null, time());
        $stored = ['checkedAt' => 1, 'models' => [
            'a:latest' => ['remoteDigest' => 'new', 'error' => null],
            'b:latest' => ['remoteDigest' => 'same', 'error' => null],
            'c:latest' => ['remoteDigest' => 'new2', 'error' => null],
            'gone:latest' => ['remoteDigest' => 'x', 'error' => null],
        ]];

        $names = OllamaActions::modelsWithUpdate($installed, ['missing'], $stored);

        self::assertSame(['a:latest', 'c:latest'], $names, 'neither the current one nor the monitored-but-missing one');
        self::assertSame(500, OllamaActions::approximateBytes($installed, $names));
        self::assertSame([], OllamaActions::modelsWithUpdate($installed, [], null), 'nothing is known before the first check');
    }

    public function testTextHelpers(): void
    {
        self::assertSame('4,4 GB', Format::bytes(4_700_000_000));
        self::assertSame('261 MB', Format::bytes(274_000_000));
        self::assertSame('12.09.2026', Format::isoDate('2026-09-12T10:11:12.123456789+02:00'));
        self::assertSame('12.09.2026', Format::isoDate('2026-09-11T23:30:00Z'), 'shown in local time');
        self::assertSame('-', Format::isoDate(''));
        self::assertSame('-', Format::isoDate('not a date'));
    }
}
