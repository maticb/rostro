<?php

namespace Tests\Feature;

use App\Services\Pricing\PricingException;
use App\Services\Pricing\PricingFailure;
use App\Services\Pricing\QuoteResponseParser;
use App\Services\Pricing\SoapPricingClient;
use DOMDocument;
use DOMXPath;
use GuzzleHttp\Exception\NetworkTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SoapPricingClientTest extends TestCase
{
    private const string ENDPOINT = 'https://pricing.example.test/soap';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['pricing.endpoint' => self::ENDPOINT, 'pricing.connect_timeout' => 1, 'pricing.timeout' => 2]);
    }

    public function test_it_sends_one_soap_envelope_with_distinct_symbols_and_filters_the_response(): void
    {
        Http::fake(function (Request $request, array $options) {
            $this->assertSame(self::ENDPOINT, $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertTrue($request->hasHeader('Content-Type', 'text/xml; charset=utf-8'));
            $this->assertTrue($request->hasHeader('SOAPAction', '"urn:legacy-pricing:v1#GetQuotes"'));
            $this->assertSame(1, $options['connect_timeout']);
            $this->assertSame(2, $options['timeout']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertFalse($options['decode_content']);
            $this->assertFalse($options['progress'](QuoteResponseParser::MAX_BYTES, 0));

            $document = new DOMDocument;
            $this->assertTrue($document->loadXML($request->body()));
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('s', 'http://schemas.xmlsoap.org/soap/envelope/');
            $xpath->registerNamespace('p', 'urn:legacy-pricing:v1');
            $symbols = $xpath->query('/s:Envelope/s:Body/p:GetQuotes/p:Symbol');
            $this->assertSame(['EURUSD', 'GBPUSD'], array_map(fn ($node) => $node->textContent, iterator_to_array($symbols)));

            return Http::response(file_get_contents(resource_path('fixtures/pricing/get-quotes-success.xml')));
        });

        $quotes = app(SoapPricingClient::class)->getQuotes(['EURUSD', 'EURUSD', 'GBPUSD']);
        $this->assertCount(1, $quotes);
        $this->assertSame('1.08430', $quotes->get('EURUSD')->bid);
        $this->assertNull($quotes->get('GBPUSD'));
        $this->assertNull($quotes->get('XAUUSD'));
        Http::assertSentCount(1);
    }

    public function test_real_http_handler_can_post_to_a_loopback_fixture_server(): void
    {
        $this->withLoopbackServer('/get-quotes-success.xml', function () {
            $quotes = app(SoapPricingClient::class)->getQuotes(['EURUSD']);
            $this->assertSame('1.08430', $quotes->get('EURUSD')->bid);
        });
    }

    public function test_real_http_handler_times_out_before_a_delayed_valid_quote_arrives(): void
    {
        config(['pricing.timeout' => 1]);
        $this->withLoopbackServer('/slow', fn () => $this->assertFailure(PricingFailure::Timeout));
    }

    public function test_real_http_handler_aborts_an_oversized_stream_before_it_finishes(): void
    {
        $this->withLoopbackServer('/oversized', fn () => $this->assertFailure(PricingFailure::Oversized));
    }

    private function withLoopbackServer(string $path, callable $check): void
    {
        // HTTP fakes bypass the actual cURL handler and its option validation.
        $server = new Process([
            PHP_BINARY, '-S', '127.0.0.1:0', '-t', resource_path('fixtures/pricing'),
            base_path('tests/Support/pricing-router.php'),
        ], timeout: 10);
        $server->start();
        try {
            $ready = $server->waitUntil(fn () => str_contains($server->getErrorOutput(), 'started'));
            $this->assertTrue($ready, $server->getErrorOutput());
            $this->assertSame(1, preg_match('~http://127\.0\.0\.1:\d+~', $server->getErrorOutput(), $matches));
            $endpoint = $matches[0].$path;
            Http::allowStrayRequests([$endpoint]);
            config(['pricing.endpoint' => $endpoint]);
            $check();
        } finally {
            $server->stop(0);
        }
    }

    public function test_oversized_downloads_abort_even_without_a_content_length(): void
    {
        Http::fake(function (Request $request, array $options) {
            $this->assertTrue($options['progress'](0, QuoteResponseParser::MAX_BYTES + 1));
            throw new ConnectionException('Download aborted');
        });

        $this->assertFailure(PricingFailure::Oversized);
    }

    public function test_the_demo_fixture_works_without_http_and_keeps_symbol_case(): void
    {
        config(['pricing.endpoint' => null]);
        $client = app(SoapPricingClient::class);
        $this->assertSame('2651.55', $client->getQuotes(['XAUUSD'])->get('XAUUSD')->ask);
        $this->assertCount(0, $client->getQuotes(['eurusd', 'GBPUSD']));
        Http::assertNothingSent();
    }

    public function test_an_empty_batch_does_not_make_a_request(): void
    {
        $this->assertCount(0, app(SoapPricingClient::class)->getQuotes([]));
        Http::assertNothingSent();
    }

    public static function conflictingDeclarations(): iterable
    {
        yield 'symbol conversion' => ['<?xml version="1.0" encoding="UTF-7"?>', 'EURUSD+'];
        yield 'conversion warning' => ['<?xml version="1.0" encoding="UTF-7"?>', 'EURUSD+1'];
        yield 'BOM and single quotes' => ["\xEF\xBB\xBF<?xml version='1.0'\n encoding = 'ISO-8859-1'?>", 'EURUSD'];
    }

    #[DataProvider('conflictingDeclarations')]
    public function test_conflicting_xml_encodings_fail_with_a_safe_pricing_exception(string $declaration, string $symbol): void
    {
        $fixture = file_get_contents(resource_path('fixtures/pricing/get-quotes-success.xml'));
        $xml = $declaration.str_replace('EURUSD', $symbol, $fixture);
        Http::fake([self::ENDPOINT => Http::response($xml)]);

        $this->assertFailure(PricingFailure::InvalidResponse);
        Http::assertSentCount(1);
    }

    public function test_symbol_maps_serialize_as_objects_for_numeric_and_missing_quotes(): void
    {
        $fixture = file_get_contents(resource_path('fixtures/pricing/get-quotes-success.xml'));
        $xml = str_replace(['EURUSD', 'XAUUSD'], ['0', '1'], $fixture);
        Http::fake([self::ENDPOINT => Http::response($xml)]);
        $client = app(SoapPricingClient::class);

        foreach ([['0'], ['0', '1'], ['missing'], []] as $request) {
            $quotes = $client->getQuotes($request);
            $encoded = json_encode($quotes, JSON_THROW_ON_ERROR);
            $decoded = json_decode($encoded, false, flags: JSON_THROW_ON_ERROR);
            $this->assertIsObject($decoded);
            $expected = array_intersect($request, ['0', '1']);
            $this->assertCount(count($expected), $quotes);
            foreach ($expected as $symbol) {
                $this->assertSame($symbol, $decoded->{$symbol}->symbol);
            }
            if ($expected === []) {
                $this->assertSame('{}', $encoded);
            }
        }
    }

    public function test_iteration_and_filtering_keep_numeric_symbols_distinct_from_leading_zero_symbols(): void
    {
        $fixture = file_get_contents(resource_path('fixtures/pricing/get-quotes-success.xml'));
        $xml = str_replace(['EURUSD', 'XAUUSD'], ['123', '000123'], $fixture);
        Http::fake([self::ENDPOINT => Http::response($xml)]);
        $client = app(SoapPricingClient::class);

        $symbols = [];
        foreach ($client->getQuotes(['123', '000123', '123']) as $symbol => $quote) {
            $this->assertSame($quote->symbol, $symbol);
            $symbols[] = $symbol;
        }
        $this->assertSame(['123', '000123'], $symbols);
        $filtered = $client->getQuotes(['000123']);
        $this->assertCount(1, $filtered);
        $this->assertSame('2651.20', $filtered->get('000123')->bid);
        $this->assertNull($filtered->get('123'));
    }

    public function test_invalid_symbols_reject_the_batch_before_transport(): void
    {
        foreach (['', 'EUR USD', '<symbol>', str_repeat('A', 33), 123, null] as $symbol) {
            $this->assertFailure(PricingFailure::InvalidSymbol, ['EURUSD', $symbol]);
        }
        Http::assertNothingSent();
    }

    public function test_a_production_configuration_never_supplies_demo_prices(): void
    {
        config(['pricing.endpoint' => '', 'app.env' => 'production']);
        $this->assertFailure(PricingFailure::Configuration);
        config(['app.env' => 'local']);
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertFailure(PricingFailure::Configuration);
        Http::assertNothingSent();
    }

    public function test_invalid_endpoint_and_unbounded_timeouts_fail_before_transport(): void
    {
        foreach (['file:///local.xml', false, []] as $endpoint) {
            config(['pricing.endpoint' => $endpoint]);
            $this->assertFailure(PricingFailure::Configuration);
        }
        config(['pricing.endpoint' => self::ENDPOINT, 'pricing.timeout' => 0]);
        $this->assertFailure(PricingFailure::Configuration);
        config(['pricing.timeout' => 2, 'pricing.connect_timeout' => 0]);
        $this->assertFailure(PricingFailure::Configuration);
        Http::assertNothingSent();
    }

    public static function responses(): iterable
    {
        yield 'fault in success response' => ['fault', 200, PricingFailure::SoapFault];
        yield 'fault in server error' => ['fault', 500, PricingFailure::SoapFault];
        yield 'non SOAP server error' => [null, 503, PricingFailure::Http];
        yield 'redirect' => ['success', 302, PricingFailure::Http];
        yield 'valid quotes with error status' => ['success', 500, PricingFailure::Http];
        yield 'malformed success response' => [null, 200, PricingFailure::InvalidResponse];
    }

    #[DataProvider('responses')]
    public function test_protocol_failures_are_classified_without_retries(?string $fixture, int $status, PricingFailure $reason): void
    {
        $body = $fixture ? file_get_contents(resource_path("fixtures/pricing/get-quotes-$fixture.xml")) : 'private details';
        Http::fake([self::ENDPOINT => Http::response($body, $status)]);
        $this->assertFailure($reason);
        Http::assertSentCount(1);
    }

    public function test_timeouts_are_distinct_from_soap_faults_and_do_not_leak_request_details(): void
    {
        Http::fake(fn (Request $request) => throw new NetworkTimeoutException('private details', $request->toPsrRequest()));
        $this->assertFailure(PricingFailure::Timeout);
        Http::assertSentCount(1);
    }

    public function test_connection_failure_is_a_pricing_exception(): void
    {
        Http::fake([self::ENDPOINT => Http::failedConnection('private details')]);
        $this->assertFailure(PricingFailure::Transport);
        Http::assertSentCount(1);
    }

    private function assertFailure(PricingFailure $reason, array $symbols = ['EURUSD']): void
    {
        try {
            app(SoapPricingClient::class)->getQuotes($symbols);
            $this->fail('Expected a pricing exception.');
        } catch (PricingException $error) {
            $this->assertSame($reason, $error->reason);
            $this->assertSame($reason->value, $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
    }
}
