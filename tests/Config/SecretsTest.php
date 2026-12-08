<?php

declare(strict_types=1);

namespace App\Tests\Config;

use App\Config\Secrets;
use PHPUnit\Framework\TestCase;

final class SecretsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/secrets-' . bin2hex(random_bytes(4)) . '.env';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        putenv('STACKWART_TEST_SECRET');
    }

    public function testReadsValuesFromTheFileIgnoringCommentsAndQuotes(): void
    {
        file_put_contents($this->file, "# my keys\n\nN8N_API_KEY=abc123\nQUOTED=\"with = sign\"\nSINGLE='x y'\n  SPACED = padded  \n");
        $secrets = new Secrets($this->file);

        self::assertSame('abc123', $secrets->get('N8N_API_KEY'));
        self::assertSame('with = sign', $secrets->get('QUOTED'));
        self::assertSame('x y', $secrets->get('SINGLE'));
        self::assertSame('padded', $secrets->get('SPACED'));
        self::assertTrue($secrets->has('N8N_API_KEY'));
    }

    public function testEnvironmentWinsOverTheFile(): void
    {
        file_put_contents($this->file, "STACKWART_TEST_SECRET=from-file\n");
        putenv('STACKWART_TEST_SECRET=from-env');

        self::assertSame('from-env', (new Secrets($this->file))->get('STACKWART_TEST_SECRET'));
    }

    public function testMissingFileOrKeyIsAnEmptyStringNotAnError(): void
    {
        $secrets = new Secrets($this->file); // file does not exist

        self::assertSame('', $secrets->get('NOPE'));
        self::assertFalse($secrets->has('NOPE'));
    }

    public function testFileValuesCanBeExportedToTheEnvironmentWithoutOverridingIt(): void
    {
        // the notification channels read their token with getenv(NAME): it must find a token that only secrets.env has
        file_put_contents($this->file, "STACKWART_TEST_EXPORT_A=from-file\nSTACKWART_TEST_EXPORT_B=from-file\n");
        putenv('STACKWART_TEST_EXPORT_B=from-env');

        try {
            (new Secrets($this->file))->exportToEnvironment();

            self::assertSame('from-file', getenv('STACKWART_TEST_EXPORT_A'));
            self::assertSame('from-env', getenv('STACKWART_TEST_EXPORT_B'), 'a real environment variable wins');
        } finally {
            putenv('STACKWART_TEST_EXPORT_A');
            putenv('STACKWART_TEST_EXPORT_B');
        }
    }
}
