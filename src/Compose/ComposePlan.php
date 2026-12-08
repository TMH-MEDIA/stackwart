<?php

declare(strict_types=1);

namespace App\Compose;

/**
 * What it would take to put a new version into a compose-managed service: the
 * edits, or the reasons why that cannot be done by this tool.
 */
final class ComposePlan
{
    /**
     * @param Change[] $changes
     * @param string[] $blockers reasons the tool cannot (safely) do it - empty means it can
     * @param string[] $warnings things worth knowing that do not stop it
     * @param string[] $envFiles every env file the service's variables come from (container paths)
     */
    public function __construct(
        public readonly string $project,
        public readonly string $service,
        public readonly string $fromVersion,
        public readonly string $toVersion,
        public readonly array $changes,
        public readonly array $blockers,
        public readonly array $warnings = [],
        public readonly array $envFiles = [],
        /** the project folder as the host knows it, for the command shown to the user */
        public readonly ?string $hostProjectDir = null,
        /** the complete image reference the service will run afterwards ("n8nio/n8n:2.45.4") */
        public readonly ?string $targetImage = null,
        /** services (of the same project) whose image line uses a variable that is edited - they move together */
        public readonly array $groupServices = [],
        /** set when the setup's files name another version than the one running ("2.46.0" while 2.37.11 runs) */
        public readonly ?string $fileVersion = null,
    ) {
    }

    public function canApply(): bool
    {
        return $this->blockers === [] && $this->changes !== [] && $this->targetImage !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = get_object_vars($this);
        $data['changes'] = array_map(static fn (Change $c) => $c->toArray(), $this->changes);

        return $data;
    }

    /**
     * @param array<string, mixed> $d
     */
    public static function fromArray(array $d): self
    {
        return new self(
            (string) $d['project'],
            (string) $d['service'],
            (string) $d['fromVersion'],
            (string) $d['toVersion'],
            array_map(static fn (array $c) => Change::fromArray($c), $d['changes'] ?? []),
            $d['blockers'] ?? [],
            $d['warnings'] ?? [],
            $d['envFiles'] ?? [],
            $d['hostProjectDir'] ?? null,
            $d['targetImage'] ?? null,
            $d['groupServices'] ?? [],
            $d['fileVersion'] ?? null,
        );
    }
}
