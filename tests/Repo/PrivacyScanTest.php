<?php

declare(strict_types=1);

namespace App\Tests\Repo;

use PHPUnit\Framework\TestCase;

/**
 * The repository is public: nothing in it may point to a person, their addresses or their business
 * (real service, network and workflow names, paths of a computer, private IP addresses, private e-mail
 * addresses, access tokens). This test reads the files that belong to the repository and goes red when
 * something like that comes back.
 *
 * The list of forbidden WORDS is kept as SHA-1 hashes on purpose - this file must not spell out what
 * it keeps out. Everything else is generic patterns. This file is exempt from its own scan.
 *
 * To add a word: put sha1(strtolower($word)) into FORBIDDEN_WORD_HASHES.
 */
final class PrivacyScanTest extends TestCase
{
    /** sha1 of lowercase words and hyphenated names that must not appear (see above) */
    private const FORBIDDEN_WORD_HASHES = [
        '35745e50aa9edaad0c0bfd3314d536c1c51302c6',
        '7e824c108d7333f85cbcd3cf0fcb35aa1b439981',
        '766b233a30371237a60a078df91322b4fb3762db',
        '8d20fe7a98d042d9ba77cb8ddc5c00c7726b2e8b',
        'b30b0e240f6767b745bb912b23c0c42a31a91583',
        '7891b121ad1c0e5d8657f4a9949a4b060ffa75be',
        '4cafe09a5b9a6f2d2e92a578cb2da0477c5c669e',
        '0f147783738a5f3bef48d59566e8926b73efe5aa',
        '7b727068f156a6a652e77c2038db63286507db11',
        '779f86075a3884849e0d58c99b13db7fef002417',
        '213fa3d45b7a3ebf054ab77357b3537bbe11b6a7',
        '3a8c51fb8ce38bead192c2201d3f6358dad624cc',
        'f2be58ed4f93244b9b136b0cab61154b4788447a',
        'c7d9ff99c1b4ab925e7487a5bfe2893ccd501ad2',
        '7a386134dfffcc291d377b4b2b0ab5d3d378b20d',
        'df4d00b2e189a5ff0f0630eaa7c74f1e9c17018d',
        '1e8a35b05bbf6755289f1266d1b3f58175ef7b0c',
        'b0fdf60866e345cf9f0b609b40497e02cbad74e8',
        '7a94a17325ca9351ed8530f2223ae8dbe0bd2f7d',
        '40db917154f28aaf47716b09575b147919e9ae11',
        '7d41e6ea1ace4608bf92b14ef7265f1267707fc9',
        '399962ba2510f6138d463e0ce4d7936f74c01b14',
        'f5c4df31c523f6ffe8709953f7b924b782747182',
        '0be8b68129f5566b78278280ca9dcf08290b2462',
        '04490965437496da55bd8fd393d637b4120ac30c',
        '45e2fafcee3fa6ace4aab8a061fea673d5ef6627',
        '172e75550b2842477befe1fc842be28461456d89',
        '9841bfecf0955a4b53640f66d15042e11726c8ab',
        '743e23648bb8b4e213ce3d512ff3a89657ca7a52',
    ];

    /** the only e-mail addresses / domains allowed in the repository */
    private const ALLOWED_MAIL = '/^(kontakt@tmh-media\.info|noreply@[a-z0-9.-]+|[a-z0-9._%+-]+@(example\.(com|org|net)))$/i';

    /** example IP ranges: this computer, "any", documentation ranges, 10.0.0.x and 192.168.1.x examples */
    private const ALLOWED_IP = '/^(127\.\d+\.\d+\.\d+|0\.0\.0\.0|10\.0\.0\.\d+|192\.168\.1\.\d+|192\.0\.2\.\d+|198\.51\.100\.\d+|203\.0\.113\.\d+|6\.6\.87\.2)$/';

    /** example paths (the host-path redaction is tested with them) */
    private const ALLOWED_DRIVE_PATH = '#^[Cc]:[\\\\/]+(srv|stack|Users[\\\\/]+Alice)#';

    /**
     * @return string[] absolute paths of the files that are part of the repository
     */
    private static function repositoryFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        foreach (['README.md', 'REFERENCE.md', 'SECURITY.md', 'NOTICE', 'composer.json', 'Dockerfile', 'docker-compose.example.yml', 'config.example.yaml',
            'secrets.env.example', '.gitignore', '.dockerignore', '.gitattributes', 'config/README.md'] as $name) {
            if (is_file($root . '/' . $name)) {
                $files[] = $root . '/' . $name;
            }
        }
        foreach (['src', 'tests', 'templates', 'bin', 'public', 'docker'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && preg_match('/\.(php|md|yml|yaml|conf|sh|css|js|json|example|txt)$/', $file->getFilename()) === 1) {
                    $files[] = $file->getPathname();
                }
            }
        }

        return array_values(array_filter($files, static fn (string $f): bool => realpath($f) !== realpath(__FILE__)));
    }

    /**
     * @return array<int, array{string, string}> [relative path, content]
     */
    private static function contents(): array
    {
        $root = realpath(dirname(__DIR__, 2));
        $out = [];
        foreach (self::repositoryFiles() as $file) {
            $out[] = [str_replace('\\', '/', substr((string) realpath($file), strlen((string) $root) + 1)), (string) file_get_contents($file)];
        }

        return $out;
    }

    public function testTheScanSeesTheRepository(): void
    {
        $paths = array_column(self::contents(), 0);

        self::assertContains('README.md', $paths);
        self::assertContains('src/Bootstrap/Services.php', $paths);
        self::assertContains('public/index.php', $paths);
        self::assertGreaterThan(100, count($paths));
        self::assertNotContains('tests/Repo/PrivacyScanTest.php', $paths, 'exempt from its own scan');
    }

    public function testNoForbiddenNamesOrServicesOfARealSetup(): void
    {
        $found = [];
        foreach (self::contents() as [$path, $text]) {
            // hyphenated names as a whole, and their single parts
            preg_match_all('/[a-z0-9]+(?:-[a-z0-9]+)*/', strtolower($text), $m);
            foreach (array_unique($m[0]) as $word) {
                $candidates = array_unique(array_merge([$word], explode('-', $word)));
                foreach ($candidates as $candidate) {
                    if (in_array(sha1($candidate), self::FORBIDDEN_WORD_HASHES, true)) {
                        $found[] = $path . ' (sha1 ' . substr(sha1($candidate), 0, 8) . ')';
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($found)), 'a name from the list of forbidden words is back');
    }

    public function testNoPathsOfSomeonesComputer(): void
    {
        $found = [];
        foreach (self::contents() as [$path, $text]) {
            // "n:\n" inside a PHP string is a letter, a colon and a line break - not a drive
            if (preg_match_all('#(?<![A-Za-z0-9_])[A-Za-z]:[\\\\/]+(?![nrt](?![A-Za-z0-9_])|\$)[^\s"\'<>)\]]*#', $text, $m) > 0) {
                foreach ($m[0] as $hit) {
                    if (preg_match(self::ALLOWED_DRIVE_PATH, $hit) !== 1) {
                        $found[] = "{$path}: {$hit}";
                    }
                }
            }
            if (preg_match_all('#/(Users|home)/([^/\s"\'<>)]+)#', $text, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $hit) {
                    if (!in_array($hit[2], ['Alice', '<user>', 'node', 'user', 'USER'], true)) {
                        $found[] = "{$path}: {$hit[0]}";
                    }
                }
            }
            if (preg_match('#TH[\\\\/]+AI#i', $text) === 1) {
                $found[] = "{$path}: project folder path";
            }
        }

        self::assertSame([], $found);
    }

    public function testNoIpAddressesExceptExamples(): void
    {
        $found = [];
        foreach (self::contents() as [$path, $text]) {
            preg_match_all('/(?<![\d.])(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})(?![\d.])/', $text, $m);
            foreach ($m[1] as $ip) {
                if (preg_match(self::ALLOWED_IP, $ip) !== 1) {
                    $found[] = "{$path}: {$ip}";
                }
            }
        }

        self::assertSame([], $found);
    }

    public function testNoEmailAddressesExceptTheContactAndExamples(): void
    {
        $found = [];
        foreach (self::contents() as [$path, $text]) {
            preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/', $text, $m);
            foreach ($m[0] as $mail) {
                if (preg_match(self::ALLOWED_MAIL, $mail) !== 1) {
                    $found[] = "{$path}: {$mail}";
                }
            }
        }

        self::assertSame([], $found);
    }

    public function testNoAccessTokens(): void
    {
        $found = [];
        foreach (self::contents() as [$path, $text]) {
            if (preg_match_all('/\b(?:tk|ghp|gho|ghs|github_pat|glpat|xox[bp])_[A-Za-z0-9]{16,}/', $text, $m) > 0) {
                foreach ($m[0] as $hit) {
                    if (!str_contains($hit, 'example')) { // fixtures of the token redaction are spelled "tk_example..."
                        $found[] = "{$path}: " . substr($hit, 0, 6) . '...';
                    }
                }
            }
            if (preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $text) === 1) {
                $found[] = "{$path}: private key";
            }
        }

        self::assertSame([], $found, 'test data may use short obviously fake tokens, nothing that looks real');
    }

    public function testNoPersonalNameInTheLegalTexts(): void
    {
        $root = dirname(__DIR__, 2);
        $notice = (string) file_get_contents($root . '/NOTICE');
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);

        self::assertStringContainsString('Copyright 2026 TMH Media', $notice);
        self::assertSame('TMH Media', $composer['authors'][0]['name']);
        self::assertSame('kontakt@tmh-media.info', $composer['authors'][0]['email']);
    }
}
