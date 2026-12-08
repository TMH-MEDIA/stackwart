<?php

declare(strict_types=1);

namespace App\Update;

use App\Version\VersionUpdate;

final class UpdateCheckResult
{
    /** the reason given for the tool's own container (the dashboard recognises it by this text) */
    public const SELF_BLOCKER = 'gehört zu Stackwart selbst (läuft darin oder teilt dessen Daten) - ein Update-Lauf kann seinen eigenen Container nicht ersetzen; neues Image holen und den Container neu anlegen';

    /**
     * The same reason as earlier versions wrote it (under the tool's earlier name, the oldest one
     * without umlauts). Results of earlier checks are stored with these texts (status cache) and are
     * shown until the next check - recognise all of them.
     */
    public const EARLIER_SELF_BLOCKER = 'gehört zum update-tool selbst (läuft darin oder teilt dessen Daten) - ein Update-Lauf kann seinen eigenen Container nicht ersetzen; neues Image holen und den Container neu anlegen';
    public const LEGACY_SELF_BLOCKER = 'gehoert zum update-tool selbst (laeuft darin oder teilt dessen Daten) - ein Update-Lauf kann seinen eigenen Container nicht ersetzen; neues Image holen und den Container neu anlegen'; // legacy-ascii

    /** Whether a stored "why not" text is the one for the tool's own container. */
    public static function isSelfBlocker(?string $text): bool
    {
        return in_array($text, [self::SELF_BLOCKER, self::EARLIER_SELF_BLOCKER, self::LEGACY_SELF_BLOCKER], true);
    }

    public readonly bool $updateAvailable;

    public function __construct(
        public readonly string $containerName,
        public readonly string $image,
        public readonly string $oldImageId,
        public readonly UpdateStatus $status,
        public readonly ?string $remoteDigest = null,
        public readonly ?string $detail = null,
        public readonly ?string $composeProject = null,
        /** This very process runs inside that container - replacing it would kill the updater mid-update. */
        public readonly bool $isSelf = false,
        /** newer VERSIONS of the image found in the registry (separate from the same-tag digest check above) */
        public readonly ?VersionUpdate $version = null,
        /** the version the image says it is ("org.opencontainers.image.version" label), for services that run a fixed digest */
        public readonly ?string $runningVersion = null,
    ) {
        $this->updateAvailable = $status === UpdateStatus::UpdateAvailable;
    }

    public function withVersion(?VersionUpdate $version, ?string $runningVersion = null): self
    {
        return new self(
            $this->containerName,
            $this->image,
            $this->oldImageId,
            $this->status,
            $this->remoteDigest,
            $this->detail,
            $this->composeProject,
            $this->isSelf,
            $version,
            $runningVersion ?? $this->runningVersion,
        );
    }

    /** A newer version of the same major line exists (the kind of update this tool applies). */
    public function hasVersionUpdate(): bool
    {
        return $this->version?->newer !== null;
    }

    /** Either the tag moved or a newer version exists. */
    public function anyUpdate(): bool
    {
        return $this->updateAvailable || $this->hasVersionUpdate();
    }

    /**
     * What the container should be recreated with: a newer version wins over
     * the same tag's new build (it contains it anyway).
     */
    public function targetImage(): string
    {
        return $this->hasVersionUpdate() ? $this->version->imageFor($this->version->newer) : $this->image;
    }

    /**
     * Why an update that exists must NOT be applied by this tool (null = it
     * may be). Deliberately independent of the container's policy: the policy
     * decides what happens automatically, a person pressing "Uebernehmen" is
     * explicit consent. These two reasons are not about consent but about
     * the update not working or being undone.
     */
    public function manualApplyBlocker(): ?string
    {
        return match (true) {
            !$this->anyUpdate() => 'kein Update verfügbar',
            $this->isSelf => self::SELF_BLOCKER,
            $this->composeProject !== null => "von Compose verwaltet (Projekt \"{$this->composeProject}\") - ein Recreate hier würde beim nächsten `compose up` zurückgedreht, bitte über das Compose-Setup aktualisieren",
            default => null,
        };
    }
}
