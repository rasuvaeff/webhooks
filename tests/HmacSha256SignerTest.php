<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Webhooks\HmacSha256Signer;
use Rasuvaeff\Webhooks\HmacSignatureHeader;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookSecrets;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(HmacSha256Signer::class)]
#[Covers(HmacSignatureHeader::class)]
final class HmacSha256SignerTest
{
    private HmacSha256Signer $fixture;

    private const int TIMESTAMP = 1717228800;
    private const string SECRET = 'whsec_test';
    private const string EVENT_ID = 'evt-abc123';

    #[BeforeTest]
    public function setUp(): void
    {
        $this->fixture = new HmacSha256Signer();
    }

    /**
     * @return non-empty-array<non-empty-string, string>
     */
    private function sign(string $payload, string|WebhookSecrets $secret, int $timestamp, string $eventId, ?HmacSha256Signer $signer = null): array
    {
        return ($signer ?? $this->fixture)->sign(
            event: new WebhookEvent(id: $eventId, type: 'order.created', payload: $payload, occurredAt: new DateTimeImmutable('@1')),
            endpoint: new WebhookEndpoint(url: 'https://partner.example.com/webhook', secret: $secret),
            at: new DateTimeImmutable('@' . $timestamp),
        );
    }

    /**
     * The first (current-secret) signature value of a signed delivery.
     */
    private function value(string $payload, string $secret, int $timestamp, string $eventId): string
    {
        $header = HmacSignatureHeader::parse($this->sign($payload, $secret, $timestamp, $eventId)['X-Webhook-Signature']);
        \assert($header instanceof \Rasuvaeff\Webhooks\HmacSignatureHeader);

        return $header->values[0];
    }

    /**
     * The wire format receivers already verify. This vector was taken from
     * rasuvaeff/yii3-webhooks 3.0.0 and must never change.
     */
    public function theWireFormatIsTheOneReceiversAlreadyVerify(): void
    {
        Assert::same($this->sign('{"orderId":1}', 'whsec_test', 1717228800, 'evt_1'), [
            'X-Webhook-Id' => 'evt_1',
            'X-Webhook-Signature' => 't=1717228800,v1=889a3968d119ce3ce9e4c1267d227a029d9d7767e0dab0b188f51a59daa320f9',
        ]);
    }

    public function knownSignatureValue(): void
    {
        $expected = hash_hmac('sha256', '10.' . self::EVENT_ID . '.' . self::TIMESTAMP . '.2.{}', self::SECRET);

        Assert::same($this->value('{}', self::SECRET, self::TIMESTAMP, self::EVENT_ID), $expected);
    }

    public function differentPayloadsProduceDifferentSignatures(): void
    {
        Assert::notSame(
            $this->value('{"a":2}', self::SECRET, self::TIMESTAMP, self::EVENT_ID),
            $this->value('{"a":1}', self::SECRET, self::TIMESTAMP, self::EVENT_ID),
        );
    }

    public function differentSecretsProduceDifferentSignatures(): void
    {
        Assert::notSame(
            $this->value('{}', 'secret-b', self::TIMESTAMP, self::EVENT_ID),
            $this->value('{}', 'secret-a', self::TIMESTAMP, self::EVENT_ID),
        );
    }

    public function differentTimestampsProduceDifferentSignatures(): void
    {
        Assert::notSame(
            $this->value('{}', self::SECRET, self::TIMESTAMP + 1, self::EVENT_ID),
            $this->value('{}', self::SECRET, self::TIMESTAMP, self::EVENT_ID),
        );
    }

    public function differentEventIdsProduceDifferentSignatures(): void
    {
        Assert::notSame(
            $this->value('{}', self::SECRET, self::TIMESTAMP, 'evt-2'),
            $this->value('{}', self::SECRET, self::TIMESTAMP, 'evt-1'),
        );
    }

    public function severalSecretsProduceOneSignatureEachTheCurrentFirst(): void
    {
        $headers = $this->sign('{}', new WebhookSecrets('new-secret', 'old-secret', 'older-secret'), self::TIMESTAMP, self::EVENT_ID);

        Assert::same(
            $headers['X-Webhook-Signature'],
            't=' . self::TIMESTAMP
                . ',v1=' . $this->value('{}', 'new-secret', self::TIMESTAMP, self::EVENT_ID)
                . ',v1=' . $this->value('{}', 'old-secret', self::TIMESTAMP, self::EVENT_ID)
                . ',v1=' . $this->value('{}', 'older-secret', self::TIMESTAMP, self::EVENT_ID),
        );
    }

    public function theHeaderNamesAreTheSignersToChoose(): void
    {
        $headers = $this->sign('{}', self::SECRET, self::TIMESTAMP, self::EVENT_ID, new HmacSha256Signer(signatureHeader: 'Acme-Signature', idHeader: 'Acme-Delivery'));

        Assert::same(array_keys($headers), ['Acme-Delivery', 'Acme-Signature']);
        Assert::same($headers['Acme-Delivery'], self::EVENT_ID);
        Assert::same($headers['Acme-Signature'], 't=' . self::TIMESTAMP . ',v1=' . $this->value('{}', self::SECRET, self::TIMESTAMP, self::EVENT_ID));
    }

    #[DataProvider('invalidHeaderNameProvider')]
    public function rejectsAHeaderNameThatIsNotAFieldName(string $name): void
    {
        $thrown = [];

        foreach (['signatureHeader', 'idHeader'] as $parameter) {
            try {
                new HmacSha256Signer(...[$parameter => $name]);
            } catch (InvalidArgumentException $e) {
                $thrown[] = $e->getMessage();
            }
        }

        Assert::same($thrown, array_fill(0, 2, \sprintf('Invalid header name "%s"', $name)));
    }

    public static function invalidHeaderNameProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['X Webhook'];
        yield 'colon' => ['X-Webhook:'];
        yield 'line break (header injection)' => ["X-Webhook\r\nX-Evil"];
        yield 'trailing newline' => ["X-Webhook\n"];
        yield 'non-ascii' => ['X-Вебхук'];
    }

    public function rejectsTheSameNameForBothHeaders(): void
    {
        $thrown = null;

        try {
            new HmacSha256Signer(signatureHeader: 'X-Webhook', idHeader: 'x-webhook');
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'The signature header and the id header must differ');
    }

    #[DataProvider('nonPositiveTimestampProvider')]
    public function rejectsAMomentAtOrBeforeTheEpoch(int $timestamp): void
    {
        $thrown = null;

        try {
            $this->sign('{}', self::SECRET, $timestamp, self::EVENT_ID);
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'Signature timestamp must be positive');
    }

    public static function nonPositiveTimestampProvider(): iterable
    {
        yield 'the epoch' => [0];
        yield 'before the epoch' => [-1];
    }

    public function theFirstSecondAfterTheEpochIsSigned(): void
    {
        Assert::string($this->sign('{}', self::SECRET, 1, self::EVENT_ID)['X-Webhook-Signature'])->contains('t=1,v1=');
    }

    /**
     * The canonicalisation bug this test pins: with `eventId.timestamp.payload`
     * and no length prefixes, an event id ending in `.<digits>` produced bytes
     * that also parse as a different (eventId, timestamp, payload) triple, so
     * an attacker could re-frame an intercepted delivery with a payload of
     * their choosing, keep the signature, and land a different nonce past the
     * replay guard.
     */
    public function shiftedFramingOfDottedEventIdNoLongerShareSignature(): void
    {
        $original = $this->value('{"amount":100}', self::SECRET, 1755600300, 'order.1755600000');
        $shifted = $this->value('1755600300.{"amount":100}', self::SECRET, 1755600000, 'order');

        Assert::notSame($shifted, $original);

        // ...and the retired canonicalisation really did collide on this pair
        $retired = static fn(string $eventId, int $timestamp, string $payload): string => hash_hmac(
            'sha256',
            $eventId . '.' . $timestamp . '.' . $payload,
            self::SECRET,
        );

        Assert::same(
            $retired('order', 1755600000, '1755600300.{"amount":100}'),
            $retired('order.1755600000', 1755600300, '{"amount":100}'),
        );
    }

    /**
     * Generalisation of the case above: for any event id of the shape
     * `<prefix>.<digits>`, the shifted framing that moves the digits into the
     * timestamp slot and the timestamp into the payload must never produce the
     * same signature. Under the retired canonicalisation every single input
     * here was a collision.
     */
    #[Property(runs: 200, timeoutMs: 500)]
    public function shiftedFramingNeverSharesSignature(string $prefix, int $digits, int $timestamp, string $payload): void
    {
        $original = $this->value($payload, self::SECRET, $timestamp, $prefix . '.' . $digits);
        $shifted = $this->value($timestamp . '.' . $payload, self::SECRET, $digits, $prefix);

        Assert::notSame($shifted, $original);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function shiftedFramingNeverSharesSignatureGenerators(): array
    {
        return [
            'prefix' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyz_-', minLength: 1, maxLength: 12),
            // both land in a timestamp slot, which must be positive
            'digits' => Gen::intBetween(1, 4_000_000_000),
            'timestamp' => Gen::intBetween(1, 4_000_000_000),
            'payload' => Gen::stringAscii(),
        ];
    }

    /** @return iterable<string, array{string, int, int, string}> */
    public static function shiftedFramingNeverSharesSignatureExamples(): iterable
    {
        // the exact shape from the review: a domain id whose suffix reads as a
        // timestamp inside the verifier's tolerance window
        yield 'order id with a timestamp suffix' => ['order', 1755600000, 1755600300, '{"amount":100}'];
        // digits that are a prefix of the timestamp — the framing shift moves a
        // partial number, which a naive "split on the last dot" fix would miss
        yield 'digit prefix of the timestamp' => ['evt', 1, 1755600300, '{}'];
        yield 'empty payload' => ['a', 2, 3, ''];
    }

    /**
     * HMAC-SHA256 is a pure function of (payload, secret, timestamp, eventId).
     * The signer must be deterministic across repeated calls — receivers rely
     * on this for `hash_equals()` verification.
     */
    #[Property(runs: 200)]
    public function signIsDeterministicAndItsValueIsLowercaseHex(string $payload, string $secret, int $timestamp, string $eventId): void
    {
        $first = $this->sign($payload, $secret, $timestamp, $eventId);

        Assert::same($this->sign($payload, $secret, $timestamp, $eventId), $first);
        Assert::same(preg_match('/^t=' . $timestamp . ',v1=[0-9a-f]{64}\z/', $first['X-Webhook-Signature']), 1);
        Assert::same($first['X-Webhook-Id'], $eventId);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function signIsDeterministicAndItsValueIsLowercaseHexGenerators(): array
    {
        return [
            'payload' => Gen::string(),
            'secret' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 !#$%&()*+,-./:;<=>?@[]^_{|}~', minLength: 1, maxLength: 48),
            'timestamp' => Gen::intBetween(1, 4_000_000_000),
            // every printable character an id may hold; a space is allowed only inside one
            'eventId' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!#$%&()*+,-./:;<=>?@[]^_{|}~', minLength: 1, maxLength: 48),
        ];
    }

    /**
     * Any change to the payload changes the signature: the receiver detects
     * tampering by exactly this.
     */
    #[Property(runs: 100)]
    public function signValueChangesWhenPayloadMutated(string $payload, string $suffix): void
    {
        Assert::notSame(
            $this->value($payload . $suffix, self::SECRET, self::TIMESTAMP, self::EVENT_ID),
            $this->value($payload, self::SECRET, self::TIMESTAMP, self::EVENT_ID),
        );
    }

    /** @return array<string, ArbitraryInterface> */
    public static function signValueChangesWhenPayloadMutatedGenerators(): array
    {
        return [
            'payload' => Gen::stringAscii(),
            'suffix' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 !#$%&()*+,-./:;<=>?@[]^_{|}~', minLength: 1, maxLength: 48),
        ];
    }
}
