<?php

declare(strict_types=1);

namespace App\Compose;

use App\Version\VersionUpdate;

/**
 * Works out how a newer version gets into a compose-managed service: which
 * variable or image line holds the version, whether this tool can reach that
 * file, and what the new value is. Only READS - nothing is written here.
 */
final class ComposePlanner
{
    /**
     * @param ?string $notMountedHint added to the "folder is not mounted" blocker (what else could be done)
     */
    public function __construct(private readonly PathMapper $paths, private readonly ?string $notMountedHint = null)
    {
    }

    /**
     * @param array<string, string> $labels the container's labels (com.docker.compose.*)
     * @param \Closure(string): string $digestOf digest of an image reference like "n8nio/n8n:2.45.3" (registry lookup)
     */
    public function plan(array $labels, VersionUpdate $version, \Closure $digestOf): ComposePlan
    {
        $project = $labels['com.docker.compose.project'] ?? '';
        $service = $labels['com.docker.compose.service'] ?? '';
        $workingDir = $labels['com.docker.compose.project.working_dir'] ?? '';
        $configFiles = array_values(array_filter(array_map('trim', explode(',', $labels['com.docker.compose.project.config_files'] ?? ''))));
        $current = $version->current;
        $new = (string) $version->newer;

        $blocked = static fn (string ...$reasons): ComposePlan => new ComposePlan($project, $service, $current, $new, [], $reasons, hostProjectDir: $workingDir !== '' ? $workingDir : null);

        if ($service === '' || $configFiles === []) {
            return $blocked('Dem Container fehlen die Compose-Angaben (Dienst, Dateien) - er wurde nicht mit Compose erstellt oder mit einer sehr alten Version.');
        }

        $localConfig = $this->paths->toLocal($configFiles[0]);
        if ($localConfig === null) {
            $dir = str_contains($configFiles[0], '\\') ? dirname(str_replace('\\', '/', $configFiles[0])) : dirname($configFiles[0]);

            return $blocked("Der Compose-Ordner ({$dir}) ist im Tool nicht eingebunden. Binde ihn beim Start des Tool-Containers ein, z.B. -v \"{$dir}:/stack\" (für die Vorschau reicht lesend, zum Anwenden muss er schreibbar sein)." . ($this->notMountedHint !== null ? ' ' . $this->notMountedHint : ''));
        }

        $found = ComposeFiles::findService($localConfig, $service);
        if ($found === null) {
            return $blocked("Der Dienst \"{$service}\" mit einer image-Zeile wurde in {$localConfig} (und den eingebundenen Dateien) nicht gefunden.");
        }

        $template = ImageTemplate::parse($found['image']);
        if ($template === null) {
            return $blocked("Die image-Zeile \"{$found['image']}\" enthält eine Variable im Repository-Namen - das kann das Tool nicht sicher ändern.");
        }

        $projectDir = ($workingDir !== '' ? $this->paths->toLocal($workingDir) : null) ?? dirname($localConfig);
        $dirs = [$projectDir, dirname($projectDir)];

        $changes = [];
        $blockers = [];
        $warnings = [];
        $target = null;
        $fileVersion = null;

        if ($template->wholeVariable !== null) {
            $this->planWholeVariable($template->wholeVariable, $dirs, $version, $new, $digestOf, $changes, $blockers, $target, $fileVersion);
        } else {
            $this->planParts($template, $found, $dirs, $version, $new, $digestOf, $changes, $blockers, $target, $fileVersion);
        }

        // every variable the service uses must be found, or `compose up` fails later
        $envFiles = [];
        foreach ($found['variables'] as $name) {
            $where = EnvLocator::locate($name, $dirs);
            if ($where === null) {
                $warnings[] = "Die Variable {$name} steht in keiner .env-Datei neben dem Projekt - sie kommt vermutlich aus der Shell oder einem Skript.";
            } else {
                $envFiles[$where['file']] = true;
            }
        }

        // services whose image line reads a variable that is edited here change with it
        $group = [$service => true];
        foreach ($changes as $change) {
            if ($change->kind === Change::ENV && $change->variable !== null) {
                foreach (ComposeFiles::servicesUsingVariable($localConfig, $change->variable) as $other) {
                    $group[$other] = true;
                }
            }
        }

        return new ComposePlan(
            $project,
            $service,
            $current,
            $new,
            $changes,
            $blockers,
            $warnings,
            array_keys($envFiles),
            $workingDir !== '' ? $workingDir : null,
            $blockers === [] ? $target : null,
            array_keys($group),
            $fileVersion,
        );
    }

    /**
     * @param string[] $dirs
     * @param Change[] $changes
     * @param string[] $blockers
     */
    private function planWholeVariable(string $variable, array $dirs, VersionUpdate $version, string $new, \Closure $digestOf, array &$changes, array &$blockers, ?string &$target, ?string &$fileVersion): void
    {
        $env = EnvLocator::locate($variable, $dirs);
        if ($env === null) {
            $blockers[] = "Die Variable {$variable} (enthält die ganze Image-Angabe) steht in keiner .env-Datei neben dem Projekt.";

            return;
        }

        $ref = ImageTemplate::parse($env['value']);
        if ($ref === null || $ref->repository === '' || str_contains($env['value'], '$')) {
            $blockers[] = "Der Wert von {$variable} ist keine einfache Image-Angabe.";

            return;
        }

        if ($ref->tag !== null && $ref->tag['raw'] !== $version->current) {
            $fileVersion = $ref->tag['raw'];
            $blockers[] = "{$variable} steht auf \"{$ref->tag['raw']}\", der laufende Container aber auf \"{$version->current}\" - Setup und laufender Stand weichen ab, bitte zuerst angleichen.";

            return;
        }

        $newValue = $ref->repository;
        if ($ref->tag !== null || $ref->digest === null) {
            $newValue .= ':' . $new;
        }
        if ($ref->digest !== null) {
            $digest = $this->digest($ref->repository . ':' . $new, $digestOf, $blockers);
            if ($digest === null) {
                return;
            }
            $newValue .= '@' . $digest;
        }

        $changes[] = new Change(Change::ENV, $env['file'], $env['line'], $variable, $env['value'], $newValue);
        $target = $newValue;
    }

    /**
     * @param array{file: string, image: string, variables: string[]} $found
     * @param string[] $dirs
     * @param Change[] $changes
     * @param string[] $blockers
     */
    private function planParts(ImageTemplate $template, array $found, array $dirs, VersionUpdate $version, string $new, \Closure $digestOf, array &$changes, array &$blockers, ?string &$target, ?string &$fileVersion): void
    {
        if ($template->tag === null && $template->digest === null) {
            $blockers[] = 'Die image-Zeile hat weder Tag noch Digest - es gibt nichts, was sich ändern ließe.';

            return;
        }

        $newTagRaw = $template->tag['raw'] ?? null;
        $newDigestRaw = $template->digest['raw'] ?? null;
        $resolvedTag = null;
        $resolvedDigest = null;

        if ($template->tag !== null) {
            $variable = $template->tag['variable'];
            if ($variable !== null) {
                $env = EnvLocator::locate($variable, $dirs);
                if ($env === null) {
                    $blockers[] = "Die Variable {$variable} (Version) steht in keiner .env-Datei neben dem Projekt.";
                } elseif ($env['value'] !== $version->current) {
                    $fileVersion = $env['value'];
                    $blockers[] = "{$variable} steht auf \"{$env['value']}\", der laufende Container aber auf \"{$version->current}\" - Setup und laufender Stand weichen ab, bitte zuerst angleichen.";
                } else {
                    $changes[] = new Change(Change::ENV, $env['file'], $env['line'], $variable, $env['value'], $new);
                    $resolvedTag = $new;
                }
            } elseif ($template->tag['raw'] !== $version->current) {
                $fileVersion = $template->tag['raw'];
                $blockers[] = "Die image-Zeile hat den Tag \"{$template->tag['raw']}\", der laufende Container aber \"{$version->current}\" - bitte zuerst angleichen.";
            } else {
                $newTagRaw = $new;
                $resolvedTag = $new;
            }
        }

        if ($template->digest !== null && $blockers === []) {
            $digest = $this->digest($template->repository . ':' . $new, $digestOf, $blockers);
            if ($digest !== null) {
                $variable = $template->digest['variable'];
                if ($variable !== null) {
                    $env = EnvLocator::locate($variable, $dirs);
                    if ($env === null) {
                        $blockers[] = "Die Variable {$variable} (Digest) steht in keiner .env-Datei neben dem Projekt.";
                    } else {
                        $changes[] = new Change(Change::ENV, $env['file'], $env['line'], $variable, $env['value'], $digest);
                        $resolvedDigest = $digest;
                        if ($template->tag === null) {
                            $companion = self::companionVersion($variable, $env['file'], $dirs, $version->current, $new);
                            if ($companion !== null) {
                                $changes[] = $companion;
                            }
                        }
                    }
                } else {
                    $newDigestRaw = $digest;
                    $resolvedDigest = $digest;
                }
            }
        }

        // literal parts live in the compose file itself: one edit of the image line
        $literalChange = ($template->tag !== null && $template->tag['variable'] === null) || ($template->digest !== null && $template->digest['variable'] === null);
        if ($literalChange && $blockers === []) {
            $newImage = $template->repository
                . ($newTagRaw !== null ? ':' . $newTagRaw : '')
                . ($newDigestRaw !== null ? '@' . $newDigestRaw : '');
            $changes[] = new Change(Change::COMPOSE, $found['file'], self::lineOf($found['file'], $found['image']), null, $found['image'], $newImage);
        }

        if ($blockers === []) {
            $target = $template->repository
                . ($template->tag !== null ? ':' . $resolvedTag : '')
                . ($template->digest !== null ? '@' . $resolvedDigest : '');
        }
    }

    /**
     * A digest-pinned image often comes with a version variable that only documents what the digest is
     * (OPEN_WEBUI_DIGEST next to OPEN_WEBUI_VERSION="v0.12.4", "informational" - the compose file does not read it).
     * When it sits in the same file and says what is running now, it moves along, so the file keeps telling the truth.
     * Anything else is left alone: it is not ours to guess.
     *
     * @param string[] $dirs
     */
    private static function companionVersion(string $digestVariable, string $file, array $dirs, string $current, string $new): ?Change
    {
        if (preg_match('/^(.+)_DIGEST$/', $digestVariable, $m) !== 1) {
            return null;
        }
        $name = $m[1] . '_VERSION';
        $found = EnvLocator::locate($name, $dirs);
        if ($found === null || $found['file'] !== $file || ltrim($found['value'], 'vV') !== ltrim($current, 'vV')) {
            return null;
        }
        $bare = ltrim($new, 'vV');

        return new Change(Change::ENV, $found['file'], $found['line'], $name, $found['value'], str_starts_with($found['value'], 'v') ? 'v' . $bare : $bare);
    }

    /**
     * @param string[] $blockers
     */
    private function digest(string $reference, \Closure $digestOf, array &$blockers): ?string
    {
        try {
            return $digestOf($reference);
        } catch (\Throwable $e) {
            $blockers[] = "Der Digest von {$reference} ist in der Registry nicht abfragbar: {$e->getMessage()}";

            return null;
        }
    }

    private static function lineOf(string $file, string $needle): ?int
    {
        foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $i => $line) {
            if (str_contains($line, $needle)) {
                return $i + 1;
            }
        }

        return null;
    }
}
