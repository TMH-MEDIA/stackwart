<?php

declare(strict_types=1);

namespace App\Restore;

use App\Registry\ImageReference;

/**
 * Translates a `docker inspect` container payload back into a
 * `containers/create` payload - the hard part of both restore and (later)
 * update-recreate. Pure logic, no Docker calls, so the trickiest bit (mount
 * and network handling) can be unit-tested without a live daemon.
 *
 * Known limitations (not translated, same spirit as the deferred DB-hooks -
 * flagged, not silently dropped): Healthcheck overrides beyond the image's
 * own, and anything requiring the ORIGINAL container's live state (e.g. a
 * container connected via `--network container:<id>` pointing at a container
 * that no longer exists after restore).
 */
final class ContainerConfigTranslator
{
    /** Label holding the tag/reference a container was created from when it had to be pinned to an image ID. */
    public const ORIGINAL_IMAGE_LABEL = 'stackwart.original-image';

    /** The same label under the tool's earlier name; containers rolled back back then still carry it. */
    public const EARLIER_ORIGINAL_IMAGE_LABEL = 'update-tool.original-image';

    private const CONFIG_PASSTHROUGH_KEYS = [
        'Hostname', 'Domainname', 'User', 'Env', 'Cmd', 'Entrypoint',
        'WorkingDir', 'Labels', 'ExposedPorts', 'Tty', 'OpenStdin',
        'StopSignal', 'StopTimeout',
    ];

    private const HOST_CONFIG_PASSTHROUGH_KEYS = [
        'PortBindings', 'RestartPolicy', 'Privileged', 'CapAdd', 'CapDrop',
        'Devices', 'Sysctls', 'Dns', 'DnsSearch', 'DnsOptions', 'ExtraHosts',
        'Ulimits', 'ShmSize', 'ReadonlyRootfs', 'SecurityOpt', 'Memory',
        'MemorySwap', 'MemoryReservation', 'NanoCpus', 'CpuShares',
        'CpuQuota', 'CpuPeriod', 'CpusetCpus', 'CpusetMems', 'PidMode',
        'IpcMode', 'GroupAdd', 'Init',
    ];

    /**
     * Network modes where Docker manages attachment itself and rejects (or
     * ignores) custom EndpointsConfig/Aliases - notably the plain default
     * "bridge" network, which doesn't support network-scoped aliases at all
     * (Docker rejects them: "network-scoped aliases are only
     * supported for user-defined networks").
     */
    private const SPECIAL_NETWORK_MODES = ['bridge', 'host', 'none', 'default'];

    /** @see normalizeEmptyMaps() */
    private const OBJECT_TYPED_CONFIG_KEYS = ['ExposedPorts', 'Labels'];

    /** @see normalizeEmptyMaps() */
    private const OBJECT_TYPED_HOST_CONFIG_KEYS = ['PortBindings', 'Sysctls'];

    /**
     * @param array<string, mixed> $inspect docker inspect output for the container to translate
     * @param string|null $imageOverride use this image instead of the one in $inspect (update-recreate use case)
     * @param array<string, string> $inheritedLabels labels of the OLD image: a container shows them as its own, but they
     *        belong to the old image. Copying them would make the new container claim the old version, build date and
     *        commit (org.opencontainers.image.*) - so those the container merely inherited are left out
     * @return TranslatedContainer
     */
    public function translate(array $inspect, ?string $imageOverride = null, array $inheritedLabels = []): TranslatedContainer
    {
        $config = $inspect['Config'] ?? [];
        $hostConfig = $inspect['HostConfig'] ?? [];
        $networks = $inspect['NetworkSettings']['Networks'] ?? [];

        $create = [];
        $create['Image'] = $imageOverride ?? $config['Image'];

        foreach (self::CONFIG_PASSTHROUGH_KEYS as $key) {
            if (array_key_exists($key, $config)) {
                $create[$key] = $config[$key];
            }
        }
        if ($inheritedLabels !== [] && is_array($create['Labels'] ?? null)) {
            $create['Labels'] = array_filter(
                $create['Labels'],
                static fn ($value, $key): bool => !(array_key_exists($key, $inheritedLabels) && (string) $inheritedLabels[$key] === (string) $value),
                ARRAY_FILTER_USE_BOTH,
            );
        }
        // Pinning to an exact image ID (rollback, see RestoreService) loses the
        // human-readable reference the container was created from. Keep it as
        // a label so the update check can still find the right registry/tag.
        if ($imageOverride !== null && ImageReference::isImageId($imageOverride) && !ImageReference::isImageId((string) ($config['Image'] ?? ''))) {
            $labels = (array) ($create['Labels'] ?? []);
            $labels[self::ORIGINAL_IMAGE_LABEL] = $config['Image'];
            $create['Labels'] = $labels;
        }

        $create = $this->normalizeEmptyMaps($create, self::OBJECT_TYPED_CONFIG_KEYS);

        $create['HostConfig'] = $this->buildHostConfig($hostConfig, $inspect['Mounts'] ?? []);

        // Whatever HostConfig.NetworkMode names, Docker auto-attaches that
        // one network at creation time - whether it's a built-in mode
        // (bridge/host/none, no aliases even possible there) or a custom
        // network (attach it via NetworkingConfig below to keep its
        // aliases/static IP). Either way it must NOT also be explicitly
        // (re)connected afterwards, or the create either no-ops confusingly
        // or - for the plain default bridge - hits the aliases error
        // ("network-scoped aliases are only supported for user-defined networks").
        $networkMode = $hostConfig['NetworkMode'] ?? 'default';
        $isCustomNetworkMode = !in_array($networkMode, self::SPECIAL_NETWORK_MODES, true) && !str_starts_with($networkMode, 'container:');

        if ($isCustomNetworkMode && isset($networks[$networkMode])) {
            $create['NetworkingConfig'] = [
                'EndpointsConfig' => [
                    $networkMode => $this->endpointConfigFor($networkMode, $networks[$networkMode]),
                ],
            ];
        }

        $additionalNetworks = [];
        foreach ($networks as $name => $endpoint) {
            if ($name === $networkMode) {
                continue; // already auto-attached via HostConfig.NetworkMode above
            }
            if ($networkMode === 'default' && $name === 'bridge') {
                continue; // NetworkMode "default" resolves to the "bridge" network
            }
            $additionalNetworks[$name] = $this->endpointConfigFor($name, $endpoint);
        }

        return new TranslatedContainer($create, $additionalNetworks);
    }

    /**
     * @param array<string, mixed> $hostConfig
     * @param array<int, array<string, mixed>> $mounts
     * @return array<string, mixed>
     */
    private function buildHostConfig(array $hostConfig, array $mounts): array
    {
        $result = [];
        foreach (self::HOST_CONFIG_PASSTHROUGH_KEYS as $key) {
            if (array_key_exists($key, $hostConfig)) {
                $result[$key] = $hostConfig[$key];
            }
        }

        $result['NetworkMode'] = $hostConfig['NetworkMode'] ?? 'default';
        $result['Binds'] = $this->buildBinds($mounts);

        return $this->normalizeEmptyMaps($result, self::OBJECT_TYPED_HOST_CONFIG_KEYS);
    }

    /**
     * Docker's JSON schema expects e.g. PortBindings/Sysctls/ExposedPorts/
     * Labels as objects ("{}" when empty), but json_decode(..., true) turns
     * an empty JSON object into an empty PHP array indistinguishable from an
     * empty JSON list - re-encoding it would then produce "[]" and Docker's
     * Go server rejects it ("cannot unmarshal array into ... map[...]").
     * Force those specific keys back to an object when empty.
     *
     * @param array<string, mixed> $data
     * @param string[] $keys
     * @return array<string, mixed>
     */
    private function normalizeEmptyMaps(array $data, array $keys): array
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && $data[$key] === []) {
                $data[$key] = new \stdClass();
            }
        }

        // ExposedPorts is a map of "port/proto" => {} - the *values* are empty
        // objects too, and json_decode(..., true) turned each of them into []
        // ("cannot unmarshal array into ... ExposedPorts of type struct {}").
        // Only showed up on containers that actually expose ports (ntfy, the
        // dashboard); the ones in the tests had none.
        if (isset($data['ExposedPorts']) && is_array($data['ExposedPorts'])) {
            foreach (array_keys($data['ExposedPorts']) as $port) {
                $data['ExposedPorts'][$port] = new \stdClass();
            }
        }

        return $data;
    }

    /**
     * Reconstructed from the canonical top-level `Mounts` array (always
     * populated regardless of whether the container was originally created
     * via `-v` or `--mount`) rather than trusting HostConfig.Binds, which can
     * be incomplete/null depending on how the container was created.
     *
     * @param array<int, array<string, mixed>> $mounts
     * @return string[]
     */
    private function buildBinds(array $mounts): array
    {
        $binds = [];
        foreach ($mounts as $mount) {
            if (!in_array($mount['Type'], ['volume', 'bind'], true)) {
                continue; // tmpfs etc. - nothing to bind by name/path
            }

            $source = $mount['Type'] === 'volume' ? $mount['Name'] : $mount['Source'];
            $mode = $mount['Mode'] !== '' ? $mount['Mode'] : ($mount['RW'] ? 'rw' : 'ro');
            $binds[] = "{$source}:{$mount['Destination']}:{$mode}";
        }

        return $binds;
    }

    /**
     * @param array<string, mixed> $endpoint from NetworkSettings.Networks.<name>
     * @return array<string, mixed>
     */
    private function endpointConfigFor(string $networkName, array $endpoint): array
    {
        $config = [];
        // The plain default networks don't support network-scoped aliases at
        // all (see class docblock) - never set them there, even if Docker
        // happened to report some on the original container.
        if (!empty($endpoint['Aliases']) && !in_array($networkName, self::SPECIAL_NETWORK_MODES, true)) {
            $config['Aliases'] = $endpoint['Aliases'];
        }
        if (!empty($endpoint['IPAMConfig']['IPv4Address'])) {
            $config['IPAMConfig'] = ['IPv4Address' => $endpoint['IPAMConfig']['IPv4Address']];
        }

        return $config;
    }
}
