<?php

namespace App\Services\Hr;

use RuntimeException;

/** A business refusal from HR attendance v2 (locked month, plan window closed, ...). */
final class HrAttendanceException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}
