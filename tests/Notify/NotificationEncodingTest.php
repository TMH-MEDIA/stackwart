<?php

declare(strict_types=1);

namespace App\Tests\Notify;

use App\Notify\NotificationService;
use App\Tests\Support\FakeOllamaServer;
use PHPUnit\Framework\TestCase;

/**
 * The notifications are German: umlauts in the title (an HTTP header) must arrive intact, not be
 * dropped or sent as raw non-ASCII bytes.
 */
final class NotificationEncodingTest extends TestCase
{
    /** what a receiver does with the header: decode the RFC 2047 encoded-words */
    private static function decode(string $header): string
    {
        return (string) preg_replace_callback('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?=\s*/', static fn (array $m): string => base64_decode($m[1]), $header);
    }

    public function testPlainAsciiStaysAsItIs(): void
    {
        self::assertSame('Stackwart: Testmeldung', NotificationService::encodeHeader('Stackwart: Testmeldung'));
    }

    public function testUmlautsBecomeEncodedWordsAndDecodeBackExactly(): void
    {
        $title = 'Stackwart: Update verfügbar – größer, schöner, äußerst übersprungen';

        $encoded = NotificationService::encodeHeader($title);

        self::assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $encoded, 'only ASCII goes into the header');
        self::assertStringStartsWith('=?UTF-8?B?', $encoded);
        self::assertSame($title, self::decode($encoded));
        foreach (explode(' ', $encoded) as $word) {
            self::assertLessThanOrEqual(75, strlen($word), 'every encoded-word fits the 75 characters of the RFC');
        }
    }

    public function testALongTitleIsSplitWithoutBreakingACharacter(): void
    {
        $title = str_repeat('Prüfung läuft – größte Überraschung. ', 6);

        self::assertSame(trim($title), self::decode(NotificationService::encodeHeader($title)));
    }

    public function testALineBreakCannotStartANewHeader(): void
    {
        $encoded = NotificationService::encodeHeader("Titel\r\nX-Evil: 1 für dich");

        self::assertStringNotContainsString("\n", $encoded);
        self::assertStringNotContainsString("\r", $encoded);
        self::assertSame('Titel X-Evil: 1 für dich', self::decode($encoded));
    }

    public function testBrokenUtf8IsReducedToAsciiInsteadOfSendingGarbage(): void
    {
        self::assertSame('ab', NotificationService::encodeHeader("a\xFFb"));
    }

    public function testTheMessageReachesTheServerWithTitleAndBodyIntact(): void
    {
        $server = FakeOllamaServer::start([]);
        try {
            $errors = (new NotificationService([['type' => 'ntfy', 'url' => $server->url . '/ntfy/test']]))
                ->send('Stackwart: Update verfügbar', "n8n: neue Version 2.46.0 verfügbar (läuft: 2.37.11).\nIm Dashboard übernehmen.");
            $sent = $server->notifications();
        } finally {
            $server->stop();
        }

        self::assertSame([], $errors);
        self::assertCount(1, $sent);
        self::assertSame('Stackwart: Update verfügbar', self::decode($sent[0]['title']));
        self::assertSame("n8n: neue Version 2.46.0 verfügbar (läuft: 2.37.11).\nIm Dashboard übernehmen.", $sent[0]['body']);
    }
}
