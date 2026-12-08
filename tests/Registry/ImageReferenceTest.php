<?php

declare(strict_types=1);

namespace App\Tests\Registry;

use App\Registry\ImageReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageReferenceTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: ?string, 5: ?string}>
     */
    public static function references(): array
    {
        $digest = 'sha256:' . str_repeat('a', 64);

        return [
            'official image with tag' => ['alpine:3.19.1', 'docker.io', 'registry-1.docker.io', 'library/alpine', '3.19.1', null],
            'official image without tag' => ['alpine', 'docker.io', 'registry-1.docker.io', 'library/alpine', 'latest', null],
            'user image' => ['n8nio/n8n:2.37.11', 'docker.io', 'registry-1.docker.io', 'n8nio/n8n', '2.37.11', null],
            'explicit docker.io' => ['docker.io/ollama/ollama:rocm', 'docker.io', 'registry-1.docker.io', 'ollama/ollama', 'rocm', null],
            'ghcr' => ['ghcr.io/example/app-b:main', 'ghcr.io', 'ghcr.io', 'example/app-b', 'main', null],
            'mcr nested repo' => ['mcr.microsoft.com/mssql/server:2025-latest', 'mcr.microsoft.com', 'mcr.microsoft.com', 'mssql/server', '2025-latest', null],
            'digest only' => ["python@{$digest}", 'docker.io', 'registry-1.docker.io', 'library/python', null, $digest],
            'tag and digest' => ["mcr.microsoft.com/playwright:v1.62.1-noble@{$digest}", 'mcr.microsoft.com', 'mcr.microsoft.com', 'playwright', 'v1.62.1-noble', $digest],
            'registry with port' => ['localhost:5000/my/app:1', 'localhost:5000', 'localhost:5000', 'my/app', '1', null],
            'registry with port, no tag' => ['registry.local:5000/app', 'registry.local:5000', 'registry.local:5000', 'app', 'latest', null],
        ];
    }

    #[DataProvider('references')]
    public function testParse(string $input, string $registry, string $apiHost, string $repository, ?string $tag, ?string $digest): void
    {
        $ref = ImageReference::parse($input);

        self::assertSame($registry, $ref->registry);
        self::assertSame($apiHost, $ref->apiHost);
        self::assertSame($repository, $ref->repository);
        self::assertSame($tag, $ref->tag);
        self::assertSame($digest, $ref->digest);
    }

    public function testDigestWinsOverTagForManifestLookupAndMarksPinned(): void
    {
        $digest = 'sha256:' . str_repeat('b', 64);
        $ref = ImageReference::parse("ghcr.io/x/y:1.0@{$digest}");

        self::assertSame($digest, $ref->manifestReference());
        self::assertTrue($ref->isDigestPinned());
        self::assertFalse(ImageReference::parse('ghcr.io/x/y:1.0')->isDigestPinned());
    }

    public function testCanonicalName(): void
    {
        self::assertSame('docker.io/library/alpine:3.19.1', ImageReference::parse('alpine:3.19.1')->canonicalName());
        self::assertSame('ghcr.io/a/b:main', ImageReference::parse('ghcr.io/a/b:main')->canonicalName());
    }

    public function testRecognisesBareImageIds(): void
    {
        self::assertTrue(ImageReference::isImageId('12364fe851b9'));
        self::assertTrue(ImageReference::isImageId('sha256:' . str_repeat('c', 64)));
        self::assertFalse(ImageReference::isImageId('alpine'));
        self::assertFalse(ImageReference::isImageId('n8nio/n8n:2.37.11'));
        self::assertFalse(ImageReference::isImageId('abc123'));
    }
}
