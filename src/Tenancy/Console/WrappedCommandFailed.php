<?php

namespace TenantBase\Tenancy\Console;

use RuntimeException;

/**
 * Raised inside tenant:run when the wrapped command exits non-zero, so the
 * surrounding transaction rolls back. Never escapes the command.
 *
 * @internal
 */
final class WrappedCommandFailed extends RuntimeException
{
    public function __construct(public readonly int $exitCode)
    {
        parent::__construct("The wrapped command exited with code {$exitCode}.");
    }
}
