<?php

declare(strict_types=1);

namespace App\Notify;

final class NotificationService
{
    private const PLACEHOLDER_MARKER = 'DEINE-TOPIC-HIER';

    /**
     * @param array<int, array{type: string, url: string, token_env?: string, token?: string}> $channels
     */
    public function __construct(
        private readonly array $channels,
        private readonly int $timeoutSeconds = 10,
    ) {
    }

    /**
     * Best-effort: one broken/unreachable channel must never block another
     * channel or the caller (a notification failing is secondary to the
     * actual check/update result it's reporting on). Failures are logged and
     * also returned, so a caller that cares (the dashboard's "Testmeldung"
     * button) can show them; the scheduler simply ignores the result.
     *
     * @return string[] one entry per channel that failed, empty if all went through
     */
    public function send(string $title, string $message): array
    {
        $errors = [];
        foreach ($this->channels as $channel) {
            try {
                $this->sendToChannel($channel, $title, $message);
            } catch (\Throwable $e) {
                error_log("notification via \"{$channel['type']}\" failed: {$e->getMessage()}");
                $errors[] = "{$channel['type']} ({$channel['url']}): {$e->getMessage()}";
            }
        }

        return $errors;
    }

    /**
     * @param array{type: string, url: string, token_env?: string, token?: string} $channel
     */
    private function sendToChannel(array $channel, string $title, string $message): void
    {
        // ntfy topics are world-readable. A config copied straight from
        // config.example.yaml would otherwise publish container names and
        // update info to a topic anyone can subscribe to.
        if (str_contains($channel['url'], self::PLACEHOLDER_MARKER)) {
            throw new NotificationException('channel URL still contains the example placeholder "' . self::PLACEHOLDER_MARKER . '" - not sending to a public placeholder topic, set your own topic URL');
        }

        match ($channel['type']) {
            'ntfy' => $this->sendNtfy($channel, $title, $message),
            default => throw new NotificationException("unsupported notify channel type \"{$channel['type']}\" (only \"ntfy\" is implemented so far)"),
        };
    }

    /**
     * @param array{type: string, url: string, token_env?: string, token?: string} $channel
     */
    private function sendNtfy(array $channel, string $title, string $message): void
    {
        $headers = ['Title: ' . self::encodeHeader($title)];

        // config.yaml channels arrive with an already-resolved ${VAR} token;
        // SQLite-stored channels (edited via the dashboard) only ever carry
        // the env var's NAME, resolved here - never persisted as plaintext.
        $token = $channel['token'] ?? (!empty($channel['token_env']) ? getenv($channel['token_env']) : false);
        if (is_string($token) && $token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $ch = curl_init($channel['url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $message,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
        ]);
        $body = curl_exec($ch);

        if ($body === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new NotificationException("ntfy request failed: {$error}");
        }

        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($status >= 300) {
            throw new NotificationException("ntfy request failed ({$status}): {$body}");
        }
    }

    /**
     * A text for an HTTP header. Headers are ASCII: umlauts (the titles are German) are sent as
     * RFC 2047 encoded-words ("=?UTF-8?B?...?="), which ntfy decodes. Control characters
     * (a line break would start a new header) are replaced by blanks. The message itself goes in the
     * request body, which is UTF-8 as it is.
     */
    public static function encodeHeader(string $value): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
        if (preg_match('/^[\x20-\x7E]*$/', $value) === 1) {
            return $value;
        }
        if (preg_match('//u', $value) !== 1) {
            return (string) preg_replace('/[^\x20-\x7E]/', '', $value); // not UTF-8: nothing sensible to encode
        }

        // each encoded-word stays below the 75 characters the RFC allows (42 bytes -> 56 base64 + 12)
        $words = [];
        $chunk = '';
        foreach (preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if (strlen($chunk . $char) > 42) {
                $words[] = $chunk;
                $chunk = '';
            }
            $chunk .= $char;
        }
        if ($chunk !== '') {
            $words[] = $chunk;
        }

        return implode(' ', array_map(static fn (string $w): string => '=?UTF-8?B?' . base64_encode($w) . '?=', $words));
    }
}
