<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Webhooks\HmacSignatureHeader;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(HmacSignatureHeader::class)]
final class HmacSignatureHeaderTest
{
    public function parsesTheTimestampAndTheSignature(): void
    {
        $header = HmacSignatureHeader::parse('t=1717228800,v1=abc123');

        Assert::same($header?->timestamp, 1717228800);
        Assert::same($header?->values, ['abc123']);
    }

    public function keepsEverySignatureInTheOrderSent(): void
    {
        $header = HmacSignatureHeader::parse('t=1,v1=new,v1=old,v1=older');

        Assert::same($header?->values, ['new', 'old', 'older']);
    }

    public function toleratesSpacesAroundTheDelimiters(): void
    {
        $header = HmacSignatureHeader::parse(' t = 1717228800 , v1 = abc123 ');

        Assert::same($header?->timestamp, 1717228800);
        Assert::same($header?->values, ['abc123']);
    }

    public function ignoresFieldsItDoesNotKnow(): void
    {
        $header = HmacSignatureHeader::parse('v0=legacy,t=5,v2=future,v1=abc,alg=hmac');

        Assert::same($header?->timestamp, 5);
        Assert::same($header?->values, ['abc']);
    }

    public function aValueMayContainAnEqualsSign(): void
    {
        Assert::same(HmacSignatureHeader::parse('t=5,v1=YWJj=')?->values, ['YWJj=']);
    }

    #[DataProvider('malformedProvider')]
    public function aMalformedHeaderIsNotParsed(string $header): void
    {
        Assert::null(HmacSignatureHeader::parse($header));
    }

    public static function malformedProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'no timestamp' => ['v1=abc'];
        yield 'no signature' => ['t=1717228800'];
        yield 'a part without =' => ['t=1717228800,v1=abc,garbage'];
        yield 'not a header at all' => ['garbage'];
        yield 'non-numeric timestamp' => ['t=abc,v1=sig'];
        yield 'timestamp with trailing non-digits' => ['t=123abc,v1=sig'];
        yield 'timestamp with leading non-digits' => ['t=abc123,v1=sig'];
        yield 'timestamp broken by a newline' => ["t=12\n3,v1=sig"];
        yield 'negative timestamp' => ['t=-1,v1=sig'];
        yield 'zero timestamp' => ['t=0,v1=sig'];
        yield 'all-zero timestamp' => ['t=000,v1=sig'];
        yield 'empty timestamp' => ['t=,v1=sig'];
        yield 'timestamp too long for an integer' => ['t=1234567890123456789,v1=sig'];
        yield 'two timestamps' => ['t=1,t=2,v1=sig'];
        yield 'the same timestamp twice' => ['t=1,t=1,v1=sig'];
        yield 'empty signature' => ['t=1,v1='];
        yield 'an empty signature beside a real one' => ['t=1,v1=sig,v1='];
        yield 'blank signature' => ['t=1,v1=  '];
    }

    public function theLongestTimestampItAcceptsIsEighteenDigits(): void
    {
        Assert::same(HmacSignatureHeader::parse('t=123456789012345678,v1=sig')?->timestamp, 123456789012345678);
    }

    public function serializesEverySignature(): void
    {
        Assert::same((new HmacSignatureHeader(timestamp: 1717228800, values: ['abc123']))->toString(), 't=1717228800,v1=abc123');
        Assert::same((new HmacSignatureHeader(timestamp: 7, values: ['new', 'old']))->toString(), 't=7,v1=new,v1=old');
    }

    public function macIsTheLengthPrefixedHmac(): void
    {
        Assert::same(
            HmacSignatureHeader::mac(eventId: 'evt-1', timestamp: 42, payload: '{"a":1}', secret: 'whsec'),
            hash_hmac('sha256', '5.evt-1.42.7.{"a":1}', 'whsec'),
        );
    }

    public function macCountsBytesNotCharacters(): void
    {
        Assert::same(
            HmacSignatureHeader::mac(eventId: 'заказ', timestamp: 1, payload: 'ё', secret: 's'),
            hash_hmac('sha256', '10.заказ.1.2.ё', 's'),
        );
    }

    /**
     * Whatever is serialized parses back to the same timestamp and signatures.
     *
     * @param non-empty-list<non-empty-string> $values
     */
    #[Property(runs: 200)]
    public function aSerializedHeaderParsesBack(int $timestamp, array $values): void
    {
        $parsed = HmacSignatureHeader::parse((new HmacSignatureHeader(timestamp: $timestamp, values: $values))->toString());

        Assert::same($parsed?->timestamp, $timestamp);
        Assert::same($parsed?->values, $values);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function aSerializedHeaderParsesBackGenerators(): array
    {
        return [
            'timestamp' => Gen::intBetween(1, 999_999_999_999_999_999),
            'values' => Gen::nonEmptyArrayOf(Gen::stringFrom(alphabet: '0123456789abcdef', minLength: 1, maxLength: 64), maxSize: 4),
        ];
    }

    /** @return iterable<string, array{int, non-empty-list<non-empty-string>}> */
    public static function aSerializedHeaderParsesBackExamples(): iterable
    {
        yield 'the smallest timestamp' => [1, ['a']];
        yield 'the largest timestamp' => [999_999_999_999_999_999, [str_repeat('f', 64)]];
        yield 'a rotation in progress' => [1717228800, [str_repeat('a', 64), str_repeat('b', 64)]];
    }

    /**
     * No input makes the parser throw: it is fed whatever a stranger put into
     * the header.
     */
    #[Property(runs: 300)]
    public function parsingNeverThrows(string $header): void
    {
        $parsed = HmacSignatureHeader::parse($header);

        Assert::true(!$parsed instanceof \Rasuvaeff\Webhooks\HmacSignatureHeader || ($parsed->timestamp > 0 && $parsed->values !== []));
    }

    /** @return array<string, ArbitraryInterface> */
    public static function parsingNeverThrowsGenerators(): array
    {
        return [
            'header' => Gen::frequency([
                [3, Gen::stringFrom(alphabet: 'tv1=, 0123456789abc', maxLength: 40)],
                [1, Gen::naughtyString()],
                [1, Gen::string()],
            ]),
        ];
    }
}
