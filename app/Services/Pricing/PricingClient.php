<?php

namespace App\Services\Pricing;

interface PricingClient
{
    /**
     * @param  list<string>  $symbols
     * @return QuoteMap Available quotes keyed by the exact requested symbol.
     *
     * @throws PricingException
     */
    public function getQuotes(array $symbols): QuoteMap;
}
