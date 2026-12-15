<?php

namespace App\Services\Pricing;

enum PricingFailure: string
{
    case Configuration = 'Pricing service is not configured.';
    case InvalidSymbol = 'Invalid pricing symbol.';
    case Cache = 'Quote cache is unavailable.';
    case Busy = 'Quote refresh did not finish in time.';
    case Timeout = 'Pricing request timed out.';
    case Transport = 'Pricing service is unreachable.';
    case Http = 'Pricing service returned an HTTP error.';
    case SoapFault = 'Pricing service returned a SOAP fault.';
    case InvalidResponse = 'Invalid pricing response.';
    case Oversized = 'Pricing response exceeds the size limit.';
}
