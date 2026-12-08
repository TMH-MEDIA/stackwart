<?php

declare(strict_types=1);

namespace App\Tests\Config;

use App\Config\Secrets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The dashboard writes the n8n API key into secrets.env: the rest of the file
 * must survive, the value must round-trip, nothing unsafe may be accepted.
 */
final class SecretsWriteTest extends TestCase
{
    private string $dir;
    private string $file;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/secrets-write-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->file = $this->dir . '/secrets.env';
        putenv('UT_TEST_KEY');
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $entry) {
            unlink($this->dir . '/' . $entry);
        }
        rmdir($this->dir);
        putenv('UT_TEST_KEY');
    }

    public function testCreatesTheFileWhenItDoesNotExistYet(): void
    {
        $secrets = new Secrets($this->file);
        $secrets->set('UT_TEST_KEY', '  abc.DEF-123  ');

        self::assertSame("UT_TEST_KEY=abc.DEF-123\n", file_get_contents($this->file));
        self::assertSame('abc.DEF-123', $secrets->get('UT_TEST_KEY'), 'same instance sees the new value');
        self::assertSame('abc.DEF-123', (new Secrets($this->file))->get('UT_TEST_KEY'), 'and so does a new one');
    }

    public function testReplacesTheLineAndKeepsCommentsAndOtherEntries(): void
    {
        file_put_contents($this->file, "# my keys\nOTHER=keep-me\nUT_TEST_KEY=\n\n# tail\n");
        $secrets = new Secrets($this->file);

        $secrets->set('UT_TEST_KEY', 'new-value');
        $secrets->set('UT_TEST_KEY', 'newer-value');

        self::assertSame("# my keys\nOTHER=keep-me\nUT_TEST_KEY=newer-value\n\n# tail\n", file_get_contents($this->file));
        self::assertSame('keep-me', $secrets->get('OTHER'));
    }

    public function testAppendsWhenTheNameIsNotInTheFile(): void
    {
        file_put_contents($this->file, "OTHER=1\n");

        (new Secrets($this->file))->set('UT_TEST_KEY', 'v');

        self::assertSame("OTHER=1\nUT_TEST_KEY=v\n", file_get_contents($this->file));
    }

    public function testRemoveDeletesOnlyThatEntry(): void
    {
        file_put_contents($this->file, "# c\nUT_TEST_KEY=secret\nOTHER=1\n");
        $secrets = new Secrets($this->file);
        self::assertSame('file', $secrets->source('UT_TEST_KEY'));

        $secrets->remove('UT_TEST_KEY');

        self::assertSame("# c\nOTHER=1\n", file_get_contents($this->file));
        self::assertSame('none', $secrets->source('UT_TEST_KEY'));
        self::assertFalse($secrets->has('UT_TEST_KEY'));
    }

    public function testSourceTellsWhereAValueComesFromWithoutRevealingIt(): void
    {
        file_put_contents($this->file, "UT_TEST_KEY=from-file\n");
        $secrets = new Secrets($this->file);

        self::assertSame('file', $secrets->source('UT_TEST_KEY'));

        putenv('UT_TEST_KEY=from-env');
        self::assertSame('environment', $secrets->source('UT_TEST_KEY'), 'the environment wins, as in get()');
        self::assertSame('none', $secrets->source('SOMETHING_ELSE'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeValues(): array
    {
        return [
            'empty' => [''],
            'only spaces' => ['   '],
            'newline injects a second entry' => ["abc\nEVIL=1"],
            'carriage return' => ["abc\rdef"],
            'control character' => ["abc\x00def"],
            'starts with a quote' => ['"abc'],
            'ends with a quote' => ["abc'"],
            'too long' => [str_repeat('a', 1025)],
        ];
    }

    #[DataProvider('unsafeValues')]
    public function testRejectsValuesThatCouldBreakTheFile(string $value): void
    {
        file_put_contents($this->file, "OTHER=1\n");

        try {
            (new Secrets($this->file))->set('UT_TEST_KEY', $value);
            self::fail('expected the value to be rejected');
        } catch (\InvalidArgumentException $e) {
            // the message must never contain the rejected value
            self::assertStringNotContainsString('EVIL', $e->getMessage());
        }

        self::assertSame("OTHER=1\n", file_get_contents($this->file), 'the file stays untouched');
    }

    public function testRejectsInvalidNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Secrets($this->file))->set('BAD NAME=x', 'v');
    }

    public function testNewFileIsKeptPrivate(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX file modes do not exist on Windows');
        }

        (new Secrets($this->file))->set('UT_TEST_KEY', 'v');

        self::assertSame('0600', substr(sprintf('%o', fileperms($this->file)), -4));
    }

    public function testWritabilityIsReportedForTheFileOrItsFolder(): void
    {
        $secrets = new Secrets($this->file);
        self::assertFalse($secrets->fileExists());
        self::assertTrue($secrets->isWritable(), 'folder is writable, file can be created');

        $secrets->set('UT_TEST_KEY', 'v');
        self::assertTrue($secrets->fileExists());
        self::assertSame($this->file, $secrets->file());
    }

    public function testNoLeftoverTemporaryFiles(): void
    {
        $secrets = new Secrets($this->file);
        $secrets->set('UT_TEST_KEY', 'v');
        $secrets->set('UT_TEST_KEY', 'w');

        self::assertSame(['secrets.env'], array_values(array_diff(scandir($this->dir) ?: [], ['.', '..'])));
    }
}
