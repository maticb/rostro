<?php

namespace App\Services\Pricing;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMText;
use DOMXPath;

final class QuoteResponseParser
{
    public const int MAX_BYTES = 262144;

    public function parse(string $xml, int $httpStatus = 200): QuoteMap
    {
        if (strlen($xml) > self::MAX_BYTES) {
            throw new PricingException(PricingFailure::Oversized);
        }

        $httpError = $httpStatus < 200 || $httpStatus >= 300;
        $document = $this->loadDocument($xml);
        if ($document === null) {
            throw new PricingException($httpError ? PricingFailure::Http : PricingFailure::InvalidResponse);
        }

        $xpath = new DOMXPath($document, false);
        $xpath->registerNamespace('soap', SoapPricingClient::SOAP_NS);
        $xpath->registerNamespace('px', SoapPricingClient::PRICING_NS);

        // A SOAP 1.1 Fault commonly comes back with a non-success HTTP status.
        if ($xpath->query('/soap:Envelope/soap:Body/soap:Fault')->length > 0) {
            throw new PricingException(PricingFailure::SoapFault);
        }
        if ($httpError) {
            throw new PricingException(PricingFailure::Http);
        }

        $bodies = $xpath->query('/soap:Envelope/soap:Body');
        $responses = $xpath->query('/soap:Envelope/soap:Body/px:GetQuotesResponse');
        if ($bodies->length !== 1 || $bodies[0]->childElementCount !== 1 || $responses->length !== 1) {
            throw new PricingException(PricingFailure::InvalidResponse);
        }

        $this->rejectText($document->documentElement);
        $this->rejectText($bodies[0]);
        $this->rejectText($responses[0]);
        $nodes = $xpath->query('px:Quote', $responses[0]);
        if ($nodes->length !== $responses[0]->childElementCount) {
            throw new PricingException(PricingFailure::InvalidResponse);
        }

        $quotes = [];
        foreach ($nodes as $node) {
            $this->rejectText($node);
            $symbol = $this->field($xpath, $node, 'Symbol');
            $bid = $this->field($xpath, $node, 'Bid');
            $ask = $this->field($xpath, $node, 'Ask');
            $timestamp = $this->field($xpath, $node, 'Timestamp');
            if (! Quote::validSymbol($symbol)
                || ! $this->validPrice($bid) || ! $this->validPrice($ask)
                || BigDecimal::of($bid)->isGreaterThan($ask)) {
                throw new PricingException(PricingFailure::InvalidResponse);
            }

            $quotes[] = new Quote($symbol, $bid, $ask, $this->timestamp($timestamp));
        }

        return new QuoteMap(...$quotes);
    }

    private function loadDocument(string $xml): ?DOMDocument
    {
        if (! $this->isUtf8($xml) || stripos($xml, '<!DOCTYPE') !== false) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $buffered = $previous ? count(libxml_get_errors()) : 0;
        try {
            $document = new DOMDocument;
            if (! $document->loadXML($xml, LIBXML_NONET) || $document->doctype !== null) {
                return null;
            }

            // loadXML can succeed despite namespace errors. Inspect only this parse.
            foreach (libxml_get_errors() as $index => $error) {
                if ($index >= $buffered && $error->level >= LIBXML_ERR_ERROR) {
                    return null;
                }
            }

            return $document;
        } finally {
            // libxml can only clear the entire buffer, including any caller diagnostics.
            if ($buffered === 0) {
                libxml_clear_errors();
            }
            libxml_use_internal_errors($previous);
        }
    }

    private function isUtf8(string $xml): bool
    {
        // Even valid UTF-8 bytes can be reinterpreted if libxml sees a different declaration.
        return $xml !== '' && ! str_contains($xml, "\0") && mb_check_encoding($xml, 'UTF-8')
            && preg_match('/\A(?:\xEF\xBB\xBF)?<\?xml\s[^?]*\bencoding\s*=\s*["\'](?!utf-8["\'])/i', $xml) === 0;
    }

    private function rejectText(DOMElement $container): void
    {
        // CDATA also extends DOMText. Formatting whitespace is allowed between elements.
        foreach ($container->childNodes as $child) {
            if ($child instanceof DOMText && trim($child->data) !== '') {
                throw new PricingException(PricingFailure::InvalidResponse);
            }
        }
    }

    private function field(DOMXPath $xpath, DOMElement $node, string $name): string
    {
        $elements = $xpath->query("px:$name", $node);
        if ($elements->length !== 1 || $elements[0]->childElementCount !== 0) {
            throw new PricingException(PricingFailure::InvalidResponse);
        }

        return trim($elements[0]->textContent);
    }

    private function validPrice(string $price): bool
    {
        return preg_match('/\A[0-9]{1,16}(?:\.[0-9]{1,8})?\z/', $price) && BigDecimal::of($price)->isPositive();
    }

    private function timestamp(string $value): CarbonImmutable
    {
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value, $date)
            || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            throw new PricingException(PricingFailure::InvalidResponse);
        }

        $utc = CarbonImmutable::parse($value)->utc();
        if ($utc->year < 1 || $utc->year > 9999) {
            throw new PricingException(PricingFailure::InvalidResponse);
        }

        return $utc;
    }
}
