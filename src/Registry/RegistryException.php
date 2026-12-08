<?php

declare(strict_types=1);

namespace App\Registry;

final class RegistryException extends \RuntimeException
{
    public function __construct(string $message = '', public readonly ?int $httpStatus = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
