<?php

declare(strict_types=1);

namespace App\Diagnostics;

/**
 * "Direkt senden": POSTs the diagnostic report to the address the administrator configured
 * (diagnostics.upload_url). Only on an explicit click, only to that address, and only the text
 * the person has just seen. The HTTP call is a closure, so everything but the wire is testable.
 */
final class DiagnosticUploader
{
    /** the report is a few KB; this keeps a wrong text (or a wrong address) from sending something huge */
    public const MAX_BYTES = 262144;

    /**
     * @param \Closure(string, string, array<int, string>, int): array{status: int, body: string} $http (url, body, headers, timeout)
     *        throws \RuntimeException when the connection fails
     */
    public function __construct(
        private readonly \Closure $http,
        /** optional, sent as "Authorization: Bearer ..." - never shown anywhere */
        private readonly string $token = '',
        private readonly int $timeoutSeconds = 15,
    ) {
    }

    /**
     * An address the report may be sent to: https://, or http:// for this computer only (tests), no
     * user name or password inside the address.
     *
     * @throws DiagnosticUploadException with a message for the user
     */
    public static function validateUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new DiagnosticUploadException('Die Upload-Adresse ist keine gültige Internet-Adresse.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new DiagnosticUploadException('Die Upload-Adresse darf keinen Benutzernamen oder kein Passwort enthalten (das Token gehört in secrets.env).');
        }

        $scheme = strtolower($parts['scheme']);
        $local = in_array(strtolower(trim($parts['host'], '[]')), ['localhost', '127.0.0.1', '::1'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
            throw new DiagnosticUploadException('Die Upload-Adresse muss mit https:// beginnen (http:// nur für diesen Rechner).');
        }

        return $url;
    }

    /** The host as shown on the confirmation ("geht an ..."). */
    public static function hostOf(string $url): string
    {
        $parts = parse_url(trim($url));

        return is_array($parts) && isset($parts['host']) ? $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') : '?';
    }

    /**
     * @return string what to tell the user
     * @throws DiagnosticUploadException with a message for the user
     */
    public function upload(string $url, string $report): string
    {
        $url = self::validateUrl($url);

        if ($report === '' || strlen($report) > self::MAX_BYTES) {
            throw new DiagnosticUploadException($report === ''
                ? 'Der Bericht ist leer.'
                : 'Der Bericht ist zu groß (' . intdiv(strlen($report), 1024) . ' KB, erlaubt sind ' . intdiv(self::MAX_BYTES, 1024) . ' KB).');
        }
        json_decode($report);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new DiagnosticUploadException('Der Bericht ist kein gültiger JSON-Text.');
        }

        $headers = ['Content-Type: application/json', 'Accept: */*'];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        try {
            $answer = ($this->http)($url, $report, $headers, $this->timeoutSeconds);
        } catch (\RuntimeException $e) {
            throw new DiagnosticUploadException('Der Empfänger ' . self::hostOf($url) . ' ist nicht erreichbar (' . $e->getMessage() . ').', previous: $e);
        }

        $status = $answer['status'];
        if ($status >= 200 && $status < 300) {
            return 'Gesendet an ' . self::hostOf($url) . ' (HTTP ' . $status . ').';
        }
        if ($status >= 300 && $status < 400) {
            throw new DiagnosticUploadException('Der Empfänger ' . self::hostOf($url) . ' leitet weiter (HTTP ' . $status . '). Weiterleitungen werden nicht verfolgt - bitte die endgültige Adresse eintragen.');
        }

        throw new DiagnosticUploadException('Der Empfänger ' . self::hostOf($url) . ' hat den Bericht nicht angenommen (HTTP ' . $status . ').');
    }

    /**
     * The real HTTP call: POST, no redirects followed, http(s) only, a hard time limit.
     *
     * @return \Closure(string, string, array<int, string>, int): array{status: int, body: string}
     */
    public static function overCurl(): \Closure
    {
        return static function (string $url, string $body, array $headers, int $timeout): array {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
                CURLOPT_TIMEOUT => $timeout,
            ]);
            $answer = curl_exec($ch);
            if ($answer === false) {
                $error = curl_error($ch);
                curl_close($ch);
                throw new \RuntimeException($error !== '' ? $error : 'keine Antwort');
            }
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            return ['status' => $status, 'body' => substr((string) $answer, 0, 2000)];
        };
    }
}
