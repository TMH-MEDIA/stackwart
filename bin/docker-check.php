<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Docker\DockerClient;
use App\Docker\DockerClientException;

$client = new DockerClient();

try {
    if (!$client->ping()) {
        fwrite(STDERR, "Docker daemon did not respond to ping" . PHP_EOL);
        exit(1);
    }

    $version = $client->version();
    echo "Docker Engine {$version['Version']} (API {$version['ApiVersion']})" . PHP_EOL;

    $containers = $client->listContainers(all: true);
    echo count($containers) . " container(s):" . PHP_EOL;
    foreach ($containers as $container) {
        $name = ltrim($container['Names'][0] ?? $container['Id'], '/');
        echo "  - {$name} ({$container['Image']}): {$container['State']}" . PHP_EOL;
    }
} catch (DockerClientException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
