<?php

namespace App\Services\Pricing;

use RuntimeException;

final class PricingException extends RuntimeException
{
    public function __construct(public readonly PricingFailure $reason)
    {
        parent::__construct($reason->value);
    }
}
