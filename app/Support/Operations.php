<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

final class Operations
{
    /** @param array<string, int|float|string> $context */
    public static function log(string $message, array $context, string $level = 'info'): void
    {
        try {
            Log::channel('operations')->log($level, $message, $context);
        } catch (Throwable) {
            // Diagnostics must not interrupt a transaction, retry or offset commit.
            error_log('Unable to write the operations log.');
        }
    }
}
