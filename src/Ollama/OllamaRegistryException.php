<?php

declare(strict_types=1);

namespace App\Ollama;

/**
 * The registry could not tell the newest version of a model; the message is a
 * short reason fit to show in the dashboard.
 */
final class OllamaRegistryException extends \RuntimeException
{
}
