<?php

namespace App\Services\Finance;

/** WorkSuite Finance answered, with an error. */
class FinanceRefused extends \RuntimeException
{
    public function __construct(string $message, public readonly FinanceResponse $response)
    {
        parent::__construct($message);
    }
}
