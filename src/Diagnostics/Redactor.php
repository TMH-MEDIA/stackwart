<?php

declare(strict_types=1);

namespace App\Diagnostics;

/**
 * Makes text safe to hand to someone else: container names become
 * "container-1", private registries and addresses disappear, and anything
 * that looks like a secret is cut out. The report is meant to be pasted into a
 * public issue - what is not in it cannot leak.
 */
final class Redactor
{
    /** registries whose image names are public anyway */
    private const PUBLIC_REGISTRIES = ['docker.io', 'index.docker.io', 'registry-1.docker.io', 'ghcr.io', 'mcr.microsoft.com', 'quay.io', 'gcr.io', 'registry.k8s.io', 'public.ecr.aws', 'docker.elastic.co', 'lscr.io'];

    /** web hosts that may stay in an error message: the public registries and the services the tool itself asks */
    private const PUBLIC_HOSTS = ['registry-1.docker.io', 'index.docker.io', 'auth.docker.io', 'hub.docker.com', 'docker.io', 'ghcr.io', 'mcr.microsoft.com', 'quay.io', 'gcr.io', 'registry.k8s.io', 'public.ecr.aws', 'docker.elastic.co', 'lscr.io', 'registry.ollama.ai', 'desktop.docker.com', 'docs.docker.com'];

    /** @var array<string, string> real name => pseudonym */
    private array $names = [];

    public function __construct(private readonly bool $keepNames = false)
    {
    }

    public function keepsNames(): bool
    {
        return $this->keepNames;
    }

    /**
     * "bridge-a" -> "container-3" (the same name always gets the same label)
     */
    public function name(string $name): string
    {
        if ($this->keepNames) {
            return $name;
        }

        return $this->names[$name] ??= 'container-' . (count($this->names) + 1);
    }

    /**
     * Image references are public - except those of private registries,
     * where the host (and often the project name) says too much.
     */
    public function image(string $image): string
    {
        $withoutTag = explode('@', $image, 2)[0];
        $first = explode('/', $withoutTag, 2)[0];
        // "php:8.3-cli-alpine" has no registry part at all: the first part is only a host if a path follows it
        $looksLikeHost = str_contains($withoutTag, '/')
            && (str_contains($first, '.') || str_contains($first, ':') || $first === 'localhost');

        if ($looksLikeHost && !in_array(strtolower(explode(':', $first)[0]), self::PUBLIC_REGISTRIES, true)) {
            $rest = explode('/', $image, 2)[1] ?? '';
            // keep only the last path part and the tag: enough to see "which software, which version"
            $last = basename($rest);

            return '<private-registry>/' . $last;
        }

        return $image;
    }

    /**
     * Free text such as an error message from Docker or a registry.
     */
    public function text(string $text): string
    {
        // known container names first, so they do not survive inside other patterns.
        // Whole names only: container "n8n" must not turn the image "n8nio/n8n:2" into nonsense.
        $names = $this->names;
        uksort($names, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
        foreach ($names as $real => $alias) {
            if ($real !== '') {
                $text = (string) preg_replace('#(?<![A-Za-z0-9_./-])' . preg_quote($real, '#') . '(?![A-Za-z0-9_-])#', $alias, $text);
            }
        }

        $patterns = [
            '#(?i)bearer\s+[A-Za-z0-9._~+/=-]+#' => 'Bearer <removed>',
            '#\b(tk|ghp|gho|ghs|github_pat|glpat|xox[bp]|sk|pk)[-_][A-Za-z0-9_-]{16,}#' => '<token-removed>',
            '#(?i)(token|key|secret|password|passwort|authorization)(["\']?\s*[:=]\s*["\']?)[^\s"\',;]+#' => '$1$2<removed>',
            '#(https?|ftp)://[^/\s:@]+:[^/\s@]+@#' => '$1://<credentials-removed>@',
            '#[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}#' => '<email-removed>',
            '#\b(?:\d{1,3}\.){3}\d{1,3}(?::\d+)?\b#' => '<ip-removed>',
            // IPv6: eight groups, or the short form with "::". (Times such as "2026:19:23:44" in a log line are no address.)
            '#(?i)(?<![0-9A-Za-z_:])(?:(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}|(?:[0-9a-f]{1,4}:){1,6}(?::[0-9a-f]{1,4}){1,6}|(?:[0-9a-f]{1,4}:){1,7}:|:(?::[0-9a-f]{1,4}){1,7})(?![0-9A-Za-z_:])#' => '<ip-removed>',
            // folders of the host computer (Docker Desktop shows them as /run/desktop/mnt/host/<drive>/...): user and project names
            '#(?i)/run/desktop/mnt/host/[a-z]/[^\s"\']*#' => '<host-path>',
            '#(?i)\b[a-z]:[\\\\/][^\s"\']*#' => '<host-path>',
            '#(?i)(/home|/Users)/[^/\s"\']+#' => '$1/<user>',
        ];

        $text = (string) preg_replace(array_keys($patterns), array_values($patterns), $text);

        // host names inside web addresses (a private registry or server shows up in error messages): only well-known public hosts stay
        return (string) preg_replace_callback(
            '#(?<![A-Za-z])(https?|ftp)://([A-Za-z0-9.-]+)#i',
            static fn (array $m): string => in_array(strtolower($m[2]), self::PUBLIC_HOSTS, true) ? $m[0] : $m[1] . '://<host-removed>',
            $text,
        );
    }
}
