<?php

declare(strict_types=1);

namespace App\Task;

/**
 * The long-running things the dashboard starts in the background instead of
 * doing them inside the web request.
 */
final class TaskKind
{
    /** "Jetzt auf Updates pruefen": registry check of every container plus Docker Desktop (about a minute) */
    public const REFRESH = 'refresh';

    /** Ollama models: compare the installed versions with the registry's (seconds, downloads nothing) */
    public const OLLAMA_STATUS = 'ollama-status';

    /** Ollama models: download the given models, one after the other (minutes to hours for big models) */
    public const OLLAMA_PULL = 'ollama-pull';

    /** System check: Docker, folders, network, registries, services, the tool itself (up to a minute, changes nothing) */
    public const SYSTEM_CHECK = 'system-check';

    public static function isValid(string $kind): bool
    {
        return in_array($kind, [self::REFRESH, self::OLLAMA_STATUS, self::OLLAMA_PULL, self::SYSTEM_CHECK], true);
    }
}
