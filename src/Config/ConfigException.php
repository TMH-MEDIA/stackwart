<?php

declare(strict_types=1);

namespace App\Config;

final class ConfigException extends \RuntimeException
{
    /**
     * @param string[] $errors
     */
    public static function fromErrors(array $errors): self
    {
        return new self("Invalid configuration:\n - " . implode("\n - ", $errors));
    }
}
