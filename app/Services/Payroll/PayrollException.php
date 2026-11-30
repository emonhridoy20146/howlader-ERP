<?php

namespace App\Services\Payroll;

use RuntimeException;

/** A payroll v2 rule refused the action (code for the field API, HTTP status). */
class PayrollException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
