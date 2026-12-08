<?php

declare(strict_types=1);

namespace App\Ollama;

/**
 * Ollama could not be reached at all (connection refused, unknown host,
 * timeout) or answered with something that is no Ollama API response - as
 * opposed to Ollama answering with an error of its own.
 */
final class OllamaUnreachableException extends OllamaClientException
{
}
