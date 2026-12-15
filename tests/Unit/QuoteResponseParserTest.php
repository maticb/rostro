<?php

namespace Tests\Unit;

use App\Services\Pricing\PricingException;
use App\Services\Pricing\PricingFailure;
use App\Services\Pricing\Quote;
use App\Services\Pricing\QuoteResponseParser;
use Carbon\CarbonImmutable;
use DOMDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QuoteResponseParserTest extends TestCase
{
    private function fixture(string $name = 'success'): string
    {
        return file_get_contents(__DIR__."/../../resources/fixtures/pricing/get-quotes-$name.xml");
    }

    public function test_appendix_a2_preserves_both_quotes_and_source_precision(): void
    {
        $quotes = (new QuoteResponseParser)->parse($this->fixture());

        $this->assertCount(2, $quotes);
        $euro = $quotes->get('EURUSD');
        $gold = $quotes->get('XAUUSD');
        $this->assertInstanceOf(Quote::class, $euro);
        $this->assertSame('EURUSD', $euro->symbol);
        $this->assertSame('1.08430', $euro->bid);
        $this->assertSame('1.08434', $euro->ask);
        $this->assertSame('2651.20', $gold->bid);
        $this->assertSame('2651.55', $gold->ask);
        $this->assertInstanceOf(CarbonImmutable::class, $gold->timestamp);
        $this->assertSame('2026-11-30T09:15:02.000000Z', $gold->timestamp->toISOString());
    }

    public function test_namespace_uris_and_time_offsets_are_independent_of_prefixes(): void
    {
        $xml = str_replace(
            ['xmlns:soap=', 'soap:', 'xmlns:px=', 'px:', '2026-11-30T09:15:02Z', '1.08430', '1.08434'],
            ['xmlns:s=', 's:', 'xmlns:q=', 'q:', '2026-11-30T10:15:02.123456+01:00', '9999999999999999.99999998', '9999999999999999.99999999'],
            $this->fixture(),
        );
        $quote = (new QuoteResponseParser)->parse($xml)->get('EURUSD');
        $this->assertSame('9999999999999999.99999998', $quote->bid);
        $this->assertSame('2026-11-30T09:15:02.123456Z', $quote->timestamp->toISOString());
    }

    public function test_utf8_declaration_with_a_bom_keeps_the_symbol_intact(): void
    {
        $xml = "\xEF\xBB\xBF<?xml version='1.0' encoding='utf-8' standalone='yes'?>"
            .str_replace('EURUSD', 'EURUSD+', $this->fixture());
        $this->assertSame('EURUSD+', (new QuoteResponseParser)->parse($xml)->get('EURUSD+')->symbol);
    }

    public function test_an_alternate_encoding_cannot_introduce_a_doctype_or_supply_a_price(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-7"?>'
            .'+ADw-!DOCTYPE soap:Envelope [<!ENTITY price "0.001">]>'
            .str_replace('1.08430', '&price;', $this->fixture());

        $this->expectException(PricingException::class);
        $this->expectExceptionMessage(PricingFailure::InvalidResponse->value);
        (new QuoteResponseParser)->parse($xml);
    }

    public function test_a_genuinely_empty_response_is_valid(): void
    {
        $xml = preg_replace('~<px:Quote>.*?</px:Quote>~s', '', $this->fixture());
        $this->assertCount(0, (new QuoteResponseParser)->parse($xml));
    }

    public function test_namespace_errors_fail_safely_without_poisoning_subsequent_parses(): void
    {
        $parser = new QuoteResponseParser;
        $malformed = str_replace('<px:Bid>1.08430', '<px:Bid xmlns:px="">0.01', $this->fixture());
        $previous = libxml_use_internal_errors(true);
        try {
            foreach ([false, true] as $internal) {
                libxml_use_internal_errors($internal);
                try {
                    $parser->parse($malformed);
                    $this->fail('A namespace error cannot supply a price.');
                } catch (PricingException $error) {
                    $this->assertSame(PricingFailure::InvalidResponse, $error->reason);
                    $this->assertNull($error->getPrevious());
                }
                $this->assertSame($internal, libxml_use_internal_errors());
                $this->assertSame([], libxml_get_errors());
                $this->assertSame('1.08430', $parser->parse($this->fixture())->get('EURUSD')->bid);
                $this->assertSame($internal, libxml_use_internal_errors());
            }

            // A caller may already be collecting diagnostics from a different XML document.
            (new DOMDocument)->loadXML('<broken>');
            $this->assertNotEmpty(libxml_get_errors());
            $this->assertSame('1.08430', $parser->parse($this->fixture())->get('EURUSD')->bid);
            $this->assertNotEmpty(libxml_get_errors());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public static function unexpectedContent(): iterable
    {
        yield 'text instead of quotes' => ['~<px:Quote>.*?</px:Quote>~s', 'Pricing unavailable'];
        yield 'CDATA instead of quotes' => ['~<px:Quote>.*?</px:Quote>~s', '<![CDATA[Pricing unavailable]]>'];
        yield 'mixed response' => ['~<px:GetQuotesResponse>~', '$0Unexpected'];
        yield 'mixed quote' => ['~<px:Quote>~', '$0<![CDATA[Unexpected]]>'];
        yield 'mixed body' => ['~<soap:Body>~', '$0Unexpected'];
        yield 'mixed envelope' => ['~<soap:Body>~', 'Unexpected$0'];
    }

    #[DataProvider('unexpectedContent')]
    public function test_element_only_containers_reject_error_text(string $pattern, string $replacement): void
    {
        $xml = preg_replace($pattern, $replacement, $this->fixture());
        $this->expectException(PricingException::class);
        $this->expectExceptionMessage(PricingFailure::InvalidResponse->value);
        (new QuoteResponseParser)->parse($xml);
    }

    public static function invalidQuotes(): iterable
    {
        yield 'malformed document' => ['<soap:Envelope', '<Envelope'];
        yield 'wrong SOAP namespace' => ['http://schemas.xmlsoap.org/soap/envelope/', 'urn:other'];
        yield 'wrong service namespace' => ['urn:legacy-pricing:v1', 'urn:other'];
        yield 'missing field' => ['<px:Bid>1.08430</px:Bid>', ''];
        yield 'nested markup' => ['1.08430', '<px:Price>1.08430</px:Price>'];
        yield 'duplicate field' => ['1.08430', '1.08430</px:Bid><px:Bid>1.08430'];
        yield 'duplicate symbol' => ['XAUUSD', 'EURUSD'];
        yield 'bad symbol' => ['EURUSD', 'EUR USD'];
        yield 'negative price' => ['1.08430', '-0.5'];
        yield 'zero price' => ['1.08430', '0.0000'];
        yield 'unsupported scale' => ['1.08430', '1.000000001'];
        yield 'scientific notation' => ['1.08430', '1e-8'];
        yield 'crossed by one tick' => ['1.08430', '1.08434001'];
        yield 'impossible date' => ['2026-11-30', '2026-02-29'];
        yield 'missing timezone' => ['09:15:02Z', '09:15:02'];
        yield 'invalid time' => ['09:15:02Z', '24:00:00Z'];
        yield 'DTD' => ['<soap:Envelope', '<!DOCTYPE soap:Envelope><soap:Envelope'];
        yield 'binary data' => ['EURUSD', "EUR\0USD"];
    }

    #[DataProvider('invalidQuotes')]
    public function test_invalid_payloads_fail_the_whole_batch(string $search, string $replace): void
    {
        $this->expectException(PricingException::class);
        $this->expectExceptionMessage(PricingFailure::InvalidResponse->value);
        (new QuoteResponseParser)->parse(str_replace($search, $replace, $this->fixture()));
    }

    public function test_prices_that_are_equal_as_floats_still_reject_a_crossed_market(): void
    {
        $xml = str_replace(['1.08430', '1.08434'], ['9999999999999999.99999999', '9999999999999999.99999998'], $this->fixture());
        $this->expectException(PricingException::class);
        (new QuoteResponseParser)->parse($xml);
    }

    public function test_response_byte_limit_is_checked_before_xml_parsing(): void
    {
        $parser = new QuoteResponseParser;
        $xml = str_pad($this->fixture(), QuoteResponseParser::MAX_BYTES);
        $this->assertCount(2, $parser->parse($xml));
        $this->expectExceptionMessage(PricingFailure::Oversized->value);
        $parser->parse($xml.'<');
    }

    public function test_fault_text_is_never_exposed_as_an_exception_message(): void
    {
        try {
            (new QuoteResponseParser)->parse($this->fixture('fault'), 500);
            $this->fail('Expected a SOAP fault.');
        } catch (PricingException $error) {
            $this->assertSame(PricingFailure::SoapFault, $error->reason);
            $this->assertStringNotContainsString('Pricing engine unavailable', $error->getMessage());
        }
    }
}
