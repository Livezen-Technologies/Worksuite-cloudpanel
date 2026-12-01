<?php

namespace App\Services\Auth\OneAuth;

/** A Sign in with WorkSuite failure with a short machine reason (never the token); the controller words it. */
class OneAuthError extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
