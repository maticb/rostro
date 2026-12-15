<?php

namespace App\Services\Pricing;

use App\Support\DemoEnvironment;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use XMLWriter;

final readonly class SoapPricingClient implements PricingClient
{
    public const string SOAP_NS = 'http://schemas.xmlsoap.org/soap/envelope/';

    public const string PRICING_NS = 'urn:legacy-pricing:v1';

    public function __construct(private QuoteResponseParser $parser) {}

    public function getQuotes(array $symbols): QuoteMap
    {
        if ($symbols === []) {
            return new QuoteMap;
        }

        foreach ($symbols as $symbol) {
            if (! Quote::validSymbol($symbol)) {
                throw new PricingException(PricingFailure::InvalidSymbol);
            }
        }

        $symbols = array_unique($symbols);
        $endpoint = config('pricing.endpoint');
        if ($endpoint === null || $endpoint === '') {
            $fixture = resource_path('fixtures/pricing/get-quotes-success.xml');
            if (! DemoEnvironment::enabled() || ! is_readable($fixture)) {
                throw new PricingException(PricingFailure::Configuration);
            }

            $quotes = $this->parser->parse(file_get_contents($fixture));
        } elseif (is_string($endpoint)) {
            $quotes = $this->fetch($endpoint, $symbols);
        } else {
            throw new PricingException(PricingFailure::Configuration);
        }

        // A2 can contain more symbols than requested. Missing prices stay absent.
        return $quotes->only($symbols);
    }

    private function fetch(string $endpoint, array $symbols): QuoteMap
    {
        $connectTimeout = config('pricing.connect_timeout');
        $timeout = config('pricing.timeout');
        if (! filter_var($endpoint, FILTER_VALIDATE_URL)
            || ! in_array(parse_url($endpoint, PHP_URL_SCHEME), ['http', 'https'], true)
            || $connectTimeout <= 0 || $timeout <= 0) {
            throw new PricingException(PricingFailure::Configuration);
        }

        $oversized = false;
        try {
            $response = Http::connectTimeout($connectTimeout)->timeout($timeout)
                ->withoutRedirecting()
                ->withOptions([
                    'decode_content' => false,
                    // The cURL handler aborts when this returns true, even without Content-Length.
                    'progress' => static function (int $total, int $downloaded) use (&$oversized): bool {
                        $oversized = $oversized || max($total, $downloaded) > QuoteResponseParser::MAX_BYTES;

                        return $oversized;
                    },
                ])
                ->withHeaders(['SOAPAction' => '"'.self::PRICING_NS.'#GetQuotes"'])
                ->accept('text/xml')
                ->withBody($this->envelope($symbols), 'text/xml; charset=utf-8')
                ->post($endpoint);
        } catch (HttpClientException|TransferException $error) {
            if ($oversized) {
                throw new PricingException(PricingFailure::Oversized);
            }

            $cause = $error instanceof HttpClientException ? $error->getPrevious() : $error;
            $timedOut = $cause instanceof ConnectTimeoutException
                || $cause instanceof NetworkTimeoutException
                || $cause instanceof ResponseTimeoutException;

            throw new PricingException($timedOut ? PricingFailure::Timeout : PricingFailure::Transport);
        }

        return $this->parser->parse($response->body(), $response->status());
    }

    private function envelope(array $symbols): string
    {
        $xml = XMLWriter::toMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNS('soap', 'Envelope', self::SOAP_NS);
        $xml->writeAttribute('xmlns:px', self::PRICING_NS);
        $xml->startElement('soap:Body');
        $xml->startElement('px:GetQuotes');
        foreach ($symbols as $symbol) {
            $xml->writeElement('px:Symbol', $symbol);
        }
        $xml->endDocument();

        return $xml->outputMemory();
    }
}
