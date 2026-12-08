<?php

declare(strict_types=1);

namespace App\Setup;

/**
 * What a click in the setup assistant led to: where to go next and what to tell.
 */
final class SetupResult
{
    public function __construct(
        /** the assistant page to show next; null = leave the assistant (back to the start page) */
        public readonly ?string $step,
        public readonly string $message,
        public readonly bool $ok = true,
        /** start the first check of all services now */
        public readonly bool $launchRefresh = false,
        /** the page should show the result of a connection test (the Ollama list) */
        public readonly bool $tested = false,
    ) {
    }
}
