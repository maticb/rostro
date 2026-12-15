<?php

namespace App\Services\Trades;

use DomainException;

// Permanent message failures are distinct from retriable infrastructure errors.
final class InvalidTradeEvent extends DomainException {}
