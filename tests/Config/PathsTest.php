<?php

declare(strict_types=1);

namespace App\Tests\Config;

use App\Config\Paths;
use PHPUnit\Framework\TestCase;

final class PathsTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/paths-test-' . bin2hex(random_bytes(4));
        mkdir($this->project . '/config', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->project . '/config/config.yaml', $this->project . '/config.yaml'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->project . '/config');
        rmdir($this->project);
    }

    public function testDefaultIsTheConfigFolderEvenWhenNothingExistsYet(): void
    {
        self::assertSame($this->project . '/config/config.yaml', Paths::resolve(null, 'config.yaml', $this->project));
        self::assertSame($this->project . '/config/secrets.env', Paths::resolve('', 'secrets.env', $this->project));
    }

    public function testAnExplicitSettingWinsOverEverything(): void
    {
        touch($this->project . '/config/config.yaml');

        self::assertSame('/config/config.yaml', Paths::resolve('/config/config.yaml', 'config.yaml', $this->project));
    }

    public function testAFileLeftInTheProjectRootIsStillUsedWhenItIsTheOnlyOne(): void
    {
        touch($this->project . '/config.yaml');

        self::assertSame($this->project . '/config.yaml', Paths::resolve(null, 'config.yaml', $this->project));
    }

    public function testTheConfigFolderWinsWhenBothExist(): void
    {
        touch($this->project . '/config.yaml');
        touch($this->project . '/config/config.yaml');

        self::assertSame($this->project . '/config/config.yaml', Paths::resolve(null, 'config.yaml', $this->project));
    }

    public function testEnvironmentVariablesOfTheImageAreHonoured(): void
    {
        putenv('CONFIG_PATH=/config/config.yaml');
        putenv('SECRETS_FILE=/config/secrets.env');
        try {
            self::assertSame('/config/config.yaml', Paths::configFile());
            self::assertSame('/config/secrets.env', Paths::secretsFile());
        } finally {
            putenv('CONFIG_PATH');
            putenv('SECRETS_FILE');
        }
    }
}
