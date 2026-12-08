<?php

declare(strict_types=1);

namespace App\Tests\Restore;

use App\Restore\ContainerConfigTranslator;
use PHPUnit\Framework\TestCase;

final class ContainerConfigTranslatorTest extends TestCase
{
    private ContainerConfigTranslator $translator;

    protected function setUp(): void
    {
        $this->translator = new ContainerConfigTranslator();
    }

    public function testPreservesBasicConfigAndBuildsBindsFromMounts(): void
    {
        $inspect = $this->baseInspect();
        $inspect['Mounts'] = [
            ['Type' => 'volume', 'Name' => 'n8n_data', 'Destination' => '/home/node/.n8n', 'Mode' => '', 'RW' => true],
            ['Type' => 'bind', 'Source' => '/host/app', 'Destination' => '/app', 'Mode' => 'ro', 'RW' => false],
        ];

        $result = $this->translator->translate($inspect);

        self::assertSame('n8nio/n8n:2.37.11', $result->createPayload['Image']);
        self::assertSame(['FOO=bar'], $result->createPayload['Env']);
        self::assertSame(['team' => 'dev'], $result->createPayload['Labels']);
        self::assertSame(
            ['n8n_data:/home/node/.n8n:rw', '/host/app:/app:ro'],
            $result->createPayload['HostConfig']['Binds'],
        );
    }

    public function testImageOverrideForUpdateRecreateUseCase(): void
    {
        $inspect = $this->baseInspect();

        $result = $this->translator->translate($inspect, imageOverride: 'n8nio/n8n:2.38.0');

        self::assertSame('n8nio/n8n:2.38.0', $result->createPayload['Image']);
    }

    public function testLabelsInheritedFromTheOldImageAreNotCarriedIntoTheUpdatedContainer(): void
    {
        $inspect = $this->baseInspect();
        // what `docker inspect` shows: the container's own labels merged with those of the image it runs
        $inspect['Config']['Labels'] = [
            'team' => 'dev',
            'com.docker.compose.project' => 'stack',
            'org.opencontainers.image.version' => '0.12.4',
            'org.opencontainers.image.revision' => 'oldcommit',
        ];

        $result = $this->translator->translate($inspect, imageOverride: 'ghcr.io/example/app@sha256:new', inheritedLabels: [
            'org.opencontainers.image.version' => '0.12.4',
            'org.opencontainers.image.revision' => 'oldcommit',
        ]);

        self::assertSame(['team' => 'dev', 'com.docker.compose.project' => 'stack'], $result->createPayload['Labels'], 'the new image brings its own version and commit');
    }

    public function testALabelTheUserSetToADifferentValueThanTheImageIsKept(): void
    {
        $inspect = $this->baseInspect();
        $inspect['Config']['Labels'] = ['org.opencontainers.image.title' => 'my own title'];

        $result = $this->translator->translate($inspect, imageOverride: 'x:2', inheritedLabels: ['org.opencontainers.image.title' => 'image title']);

        self::assertSame(['org.opencontainers.image.title' => 'my own title'], $result->createPayload['Labels']);
    }

    public function testDefaultBridgeNetworkModeGetsNoNetworkingConfigAndNoReconnect(): void
    {
        // Containers with network_mode: bridge. Regression guard for the Docker error
        // ("network-scoped aliases are only supported for
        // user-defined networks") - must never set EndpointsConfig/Aliases
        // for the plain default bridge, and must never try to reconnect it.
        $inspect = $this->baseInspect();
        $inspect['HostConfig']['NetworkMode'] = 'bridge';
        $inspect['NetworkSettings']['Networks'] = [
            'bridge' => ['Aliases' => ['some-alias'], 'IPAMConfig' => null],
        ];

        $result = $this->translator->translate($inspect);

        self::assertArrayNotHasKey('NetworkingConfig', $result->createPayload);
        self::assertSame([], $result->additionalNetworks);
        self::assertSame('bridge', $result->createPayload['HostConfig']['NetworkMode']);
    }

    public function testCustomNetworkModePreservesAliasesAndAttachesSecondaryNetworks(): void
    {
        // A custom network setup:
        // primary custom network with aliases for real container-name DNS,
        // plus attachment to the plain bridge as a secondary network.
        $inspect = $this->baseInspect();
        $inspect['HostConfig']['NetworkMode'] = 'stack-net';
        $inspect['NetworkSettings']['Networks'] = [
            'stack-net' => ['Aliases' => ['n8n', 'n8n.stack-net'], 'IPAMConfig' => ['IPv4Address' => '10.0.0.5']],
            'bridge' => ['Aliases' => ['ignored-on-bridge'], 'IPAMConfig' => null],
        ];

        $result = $this->translator->translate($inspect);

        self::assertSame(
            ['Aliases' => ['n8n', 'n8n.stack-net'], 'IPAMConfig' => ['IPv4Address' => '10.0.0.5']],
            $result->createPayload['NetworkingConfig']['EndpointsConfig']['stack-net'],
        );

        // "bridge" is a secondary attachment here (NetworkMode is stack-net),
        // so it DOES need an explicit reconnect - but never with aliases.
        self::assertArrayHasKey('bridge', $result->additionalNetworks);
        self::assertArrayNotHasKey('Aliases', $result->additionalNetworks['bridge']);
    }

    public function testDefaultNetworkModeResolvesToBridgeWithoutReconnect(): void
    {
        // NetworkMode "default" (typical for a plain `docker run` without an
        // explicit --network) resolves to the "bridge" network by a
        // different name than the mode string itself - must still be
        // recognized as already-attached, not queued for reconnect.
        $inspect = $this->baseInspect();
        $inspect['HostConfig']['NetworkMode'] = 'default';
        $inspect['NetworkSettings']['Networks'] = [
            'bridge' => ['Aliases' => null, 'IPAMConfig' => null],
        ];

        $result = $this->translator->translate($inspect);

        self::assertArrayNotHasKey('NetworkingConfig', $result->createPayload);
        self::assertSame([], $result->additionalNetworks);
    }

    public function testHostConfigPassthroughFields(): void
    {
        $inspect = $this->baseInspect();
        $inspect['HostConfig']['RestartPolicy'] = ['Name' => 'unless-stopped', 'MaximumRetryCount' => 0];
        $inspect['HostConfig']['Privileged'] = true;
        $inspect['HostConfig']['PortBindings'] = ['5678/tcp' => [['HostIp' => '', 'HostPort' => '5678']]];

        $result = $this->translator->translate($inspect);

        self::assertSame(['Name' => 'unless-stopped', 'MaximumRetryCount' => 0], $result->createPayload['HostConfig']['RestartPolicy']);
        self::assertTrue($result->createPayload['HostConfig']['Privileged']);
        self::assertSame(['5678/tcp' => [['HostIp' => '', 'HostPort' => '5678']]], $result->createPayload['HostConfig']['PortBindings']);
    }

    public function testEmptyPortBindingsAndExposedPortsEncodeAsJsonObjectsNotArrays(): void
    {
        // Regression: json_decode(..., true) turns Docker's empty JSON
        // objects ("PortBindings": {}) into empty PHP arrays, which
        // json_encode would then turn back into "[]" - and Docker's Go
        // server rejects that ("cannot unmarshal array into ... map[...]").
        $inspect = $this->baseInspect();
        $inspect['Config']['ExposedPorts'] = [];
        $inspect['HostConfig']['PortBindings'] = [];

        $result = $this->translator->translate($inspect);

        $encoded = json_encode($result->createPayload, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"ExposedPorts":{}', $encoded);
        self::assertStringContainsString('"PortBindings":{}', $encoded);
    }

    public function testExposedPortValuesEncodeAsEmptyObjects(): void
    {
        // Regression (found live: ntfy and the dashboard could not be
        // updated or rolled back): "ExposedPorts": {"80/tcp": {}} decodes to
        // ['80/tcp' => []] and the inner {} went back out as [].
        $inspect = $this->baseInspect();
        $inspect['Config']['ExposedPorts'] = json_decode('{"80/tcp":{},"443/tcp":{}}', true);

        $encoded = json_encode($this->translator->translate($inspect)->createPayload, JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"ExposedPorts":{"80\/tcp":{},"443\/tcp":{}}', $encoded);
    }

    /**
     * @return array<string, mixed>
     */
    private function baseInspect(): array
    {
        return [
            'Config' => [
                'Image' => 'n8nio/n8n:2.37.11',
                'Env' => ['FOO=bar'],
                'Labels' => ['team' => 'dev'],
                'Cmd' => null,
                'WorkingDir' => '',
                'Tty' => false,
            ],
            'HostConfig' => [
                'NetworkMode' => 'bridge',
                'RestartPolicy' => ['Name' => 'unless-stopped', 'MaximumRetryCount' => 0],
            ],
            'Mounts' => [],
            'NetworkSettings' => [
                'Networks' => [
                    'bridge' => ['Aliases' => null, 'IPAMConfig' => null],
                ],
            ],
        ];
    }
}
