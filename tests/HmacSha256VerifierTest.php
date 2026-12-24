<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\Webhooks\HmacSha256Signer;
use Rasuvaeff\Webhooks\HmacSha256Verifier;
use Rasuvaeff\Webhooks\HmacSignatureHeader;
use Rasuvaeff\Webhooks\VerifiedWebhook;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookSecrets;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(HmacSha256Verifier::class)]
#[Covers(VerifiedWebhook::class)]
#[Covers(HmacSignatureHeader::class)]
final class HmacSha256VerifierTest
{
    private HmacSha256Verifier $verifier;

    private const int TIMESTAMP = 1717228800;
    private const string SECRET = 'whsec_test';
    private const string PAYLOAD = '{"orderId":42}';
    private const string EVENT_ID = 'evt-abc123';

    #[BeforeTest]
    public function setUp(): void
    {
        $this->verifier = new HmacSha256Verifier(clock: new SimClock(self::TIMESTAMP));
    }

    /**
     * What the sender puts on the wire.
     *
     * @return non-empty-array<non-empty-string, string>
     */
    private function headers(
        string|WebhookSecrets $secret = self::SECRET,
        int $timestamp = self::TIMESTAMP,
        string $payload = self::PAYLOAD,
        string $eventId = self::EVENT_ID,
        ?HmacSha256Signer $signer = null,
    ): array {
        return ($signer ?? new HmacSha256Signer())->sign(
            event: new WebhookEvent(id: $eventId, type: 'order.created', payload: $payload, occurredAt: new DateTimeImmutable('@1')),
            endpoint: new WebhookEndpoint(url: 'https://partner.example.com/webhook', secret: $secret),
            at: new DateTimeImmutable('@' . $timestamp),
        );
    }

    private function verifierAt(int $now, int $tolerance = 300): HmacSha256Verifier
    {
        return new HmacSha256Verifier(clock: new SimClock($now), toleranceSeconds: $tolerance);
    }

    public function aGenuineWebhookIsVerifiedAndSaysWhatWasSigned(): void
    {
        $verified = $this->verifier->verify(self::PAYLOAD, $this->headers(), new WebhookSecrets(self::SECRET));

        Assert::instanceOf($verified, VerifiedWebhook::class);
        Assert::same($verified->eventId, self::EVENT_ID);
        Assert::same($verified->signedAt->getTimestamp(), self::TIMESTAMP);
    }

    public function rejectsASignatureThatIsNotTheRightOne(): void
    {
        $headers = ['X-Webhook-Id' => self::EVENT_ID, 'X-Webhook-Signature' => 't=' . self::TIMESTAMP . ',v1=' . str_repeat('0', 64)];

        Assert::null($this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET)));
    }

    public function rejectsAWebhookSignedWithAnotherSecret(): void
    {
        Assert::null($this->verifier->verify(self::PAYLOAD, $this->headers(secret: 'wrong-secret'), new WebhookSecrets(self::SECRET)));
    }

    public function rejectsAnotherEventIdThanTheSignedOne(): void
    {
        $headers = $this->headers();
        $headers['X-Webhook-Id'] = 'evt-other';

        Assert::null($this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET)));
    }

    public function rejectsATamperedPayload(): void
    {
        Assert::null($this->verifier->verify('{"orderId":43}', $this->headers(), new WebhookSecrets(self::SECRET)));
    }

    public function rejectsATimestampMovedIntoTheWindow(): void
    {
        // an old capture re-stamped by the attacker: the signature covers the timestamp
        $old = HmacSignatureHeader::parse($this->headers(timestamp: self::TIMESTAMP - 86_400)['X-Webhook-Signature']);
        \assert($old instanceof \Rasuvaeff\Webhooks\HmacSignatureHeader);
        $headers = ['X-Webhook-Id' => self::EVENT_ID, 'X-Webhook-Signature' => 't=' . self::TIMESTAMP . ',v1=' . $old->values[0]];

        Assert::null($this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET)));
    }

    /**
     * The tolerance is symmetrical and inclusive: exactly `toleranceSeconds`
     * away is accepted, one second more is not — for a timestamp behind the
     * clock (a delayed or replayed webhook) and ahead of it (a sender whose
     * clock runs fast).
     */
    #[DataProvider('toleranceProvider')]
    public function theToleranceIsInclusiveInBothDirections(int $tolerance, int $offset, bool $accepted): void
    {
        $verified = $this->verifierAt(self::TIMESTAMP + $offset, $tolerance)->verify(self::PAYLOAD, $this->headers(), new WebhookSecrets(self::SECRET));

        Assert::same($verified instanceof \Rasuvaeff\Webhooks\VerifiedWebhook, $accepted);
    }

    public static function toleranceProvider(): iterable
    {
        yield 'default: same second' => [300, 0, true];
        yield 'default: well inside' => [300, 100, true];
        yield 'default: exactly at the boundary' => [300, 300, true];
        yield 'default: one second over' => [300, 301, false];
        yield 'default: long expired' => [300, 600, false];
        yield 'default: signed exactly at the boundary ahead' => [300, -300, true];
        yield 'default: signed one second too far ahead' => [300, -301, false];
        yield 'custom: inside' => [60, 60, true];
        yield 'custom: over' => [60, 61, false];
        yield 'zero: the same second' => [0, 0, true];
        yield 'zero: one second later' => [0, 1, false];
        yield 'zero: one second earlier' => [0, -1, false];
    }

    public function throwsOnNegativeTolerance(): void
    {
        $thrown = null;

        try {
            new HmacSha256Verifier(clock: new SimClock(), toleranceSeconds: -1);
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'Tolerance seconds must be non-negative');
    }

    // --- headers ------------------------------------------------------------

    public function headerNamesAreMatchedWhateverTheirCase(): void
    {
        $signed = $this->headers();
        $headers = ['x-webhook-id' => $signed['X-Webhook-Id'], 'X-WEBHOOK-SIGNATURE' => $signed['X-Webhook-Signature'], 'content-type' => 'application/json'];

        Assert::notNull($this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET)));
    }

    public function acceptsHeadersAsListsTheWayPsr7ReturnsThem(): void
    {
        $signed = $this->headers();
        $headers = ['X-Webhook-Id' => [$signed['X-Webhook-Id']], 'X-Webhook-Signature' => [$signed['X-Webhook-Signature']], 'Accept' => ['a', 'b']];

        Assert::notNull($this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET)));
    }

    public function whitespaceAroundAHeaderValueIsNotPartOfIt(): void
    {
        $signed = $this->headers();
        $headers = ['X-Webhook-Id' => ' ' . $signed['X-Webhook-Id'] . ' ', 'X-Webhook-Signature' => ' ' . $signed['X-Webhook-Signature'] . "\t"];

        Assert::same($this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET))?->eventId, self::EVENT_ID);
    }

    /**
     * @param \Closure(array<string, string>): array<array-key, string|list<string>> $break
     */
    #[DataProvider('untrustworthyHeadersProvider')]
    public function rejectsHeadersThatAreMissingRepeatedOrMalformed(\Closure $break): void
    {
        Assert::null($this->verifier->verify(self::PAYLOAD, $break($this->headers()), new WebhookSecrets(self::SECRET)));
    }

    public static function untrustworthyHeadersProvider(): iterable
    {
        yield 'no headers at all' => [static fn(array $h): array => []];
        yield 'no id header' => [static fn(array $h): array => ['X-Webhook-Signature' => $h['X-Webhook-Signature']]];
        yield 'no signature header' => [static fn(array $h): array => ['X-Webhook-Id' => $h['X-Webhook-Id']]];
        yield 'empty id' => [static fn(array $h): array => ['X-Webhook-Id' => ''] + $h];
        yield 'blank id' => [static fn(array $h): array => ['X-Webhook-Id' => '   '] + $h];
        yield 'empty id list' => [static fn(array $h): array => ['X-Webhook-Id' => []] + $h];
        yield 'the id sent twice' => [static fn(array $h): array => ['X-Webhook-Id' => [$h['X-Webhook-Id'], $h['X-Webhook-Id']]] + $h];
        yield 'the id sent twice under two spellings' => [static fn(array $h): array => $h + ['x-webhook-id' => $h['X-Webhook-Id']]];
        yield 'the signature sent twice' => [static fn(array $h): array => ['X-Webhook-Signature' => [$h['X-Webhook-Signature'], $h['X-Webhook-Signature']]] + $h];
        yield 'the signature sent twice under two spellings' => [static fn(array $h): array => $h + ['x-webhook-signature' => $h['X-Webhook-Signature']]];
        yield 'a signature header that is not one' => [static fn(array $h): array => ['X-Webhook-Signature' => 'garbage'] + $h];
        yield 'a signature header without a timestamp' => [static fn(array $h): array => ['X-Webhook-Signature' => substr($h['X-Webhook-Signature'], (int) strpos($h['X-Webhook-Signature'], 'v1='))] + $h];
    }

    public function theHeaderNamesAreTheVerifiersToChoose(): void
    {
        $signer = new HmacSha256Signer(signatureHeader: 'Acme-Signature', idHeader: 'Acme-Delivery');
        $verifier = new HmacSha256Verifier(clock: new SimClock(self::TIMESTAMP), signatureHeader: 'Acme-Signature', idHeader: 'Acme-Delivery');
        $headers = $this->headers(signer: $signer);

        Assert::same($verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET))?->eventId, self::EVENT_ID);
        // and the default names are not looked at
        Assert::null($this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET)));
        Assert::null($verifier->verify(self::PAYLOAD, $this->headers(), new WebhookSecrets(self::SECRET)));
    }

    #[DataProvider('invalidHeaderNameProvider')]
    public function rejectsAHeaderNameThatIsNotAFieldName(string $name): void
    {
        $thrown = [];

        foreach (['signatureHeader', 'idHeader'] as $parameter) {
            try {
                new HmacSha256Verifier(...['clock' => new SimClock(), $parameter => $name]);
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
        yield 'line break' => ["X-Webhook\r\n"];
    }

    public function rejectsTheSameNameForBothHeaders(): void
    {
        $thrown = null;

        try {
            new HmacSha256Verifier(clock: new SimClock(), signatureHeader: 'X-Webhook', idHeader: 'x-webhook');
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'The signature header and the id header must differ');
    }

    // --- key rotation ---------------------------------------------------------

    /**
     * A rotation step by step: at every moment the receiver accepts what the
     * sender signs, whichever of the two has moved to the new secret first.
     *
     * @param non-empty-list<non-empty-string> $senderSecrets
     * @param non-empty-list<non-empty-string> $receiverSecrets
     */
    #[DataProvider('rotationProvider')]
    public function aKeyIsRotatedWithoutAWindowOfFailures(array $senderSecrets, array $receiverSecrets, bool $accepted): void
    {
        $headers = $this->headers(secret: new WebhookSecrets(...$senderSecrets));

        $verified = $this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(...$receiverSecrets));

        Assert::same($verified instanceof \Rasuvaeff\Webhooks\VerifiedWebhook, $accepted);
    }

    public static function rotationProvider(): iterable
    {
        yield 'before: both on the old secret' => [['old'], ['old'], true];
        yield 'sender signs with both, receiver still on the old' => [['new', 'old'], ['old'], true];
        yield 'sender signs with both, receiver already on the new' => [['new', 'old'], ['new'], true];
        yield 'receiver accepts both, sender still on the old' => [['old'], ['new', 'old'], true];
        yield 'receiver accepts both, sender already on the new' => [['new'], ['new', 'old'], true];
        yield 'both in the middle of it' => [['new', 'old'], ['new', 'old'], true];
        yield 'after: both on the new secret' => [['new'], ['new'], true];
        yield 'no overlap: the receiver dropped the old secret too early' => [['old'], ['new'], false];
        yield 'no overlap: a stranger\'s secrets' => [['x', 'y'], ['new', 'old'], false];
    }

    public function oneGenuineSignatureAmongForgedOnesIsEnough(): void
    {
        $genuine = HmacSignatureHeader::parse($this->headers()['X-Webhook-Signature']);
        \assert($genuine instanceof \Rasuvaeff\Webhooks\HmacSignatureHeader);

        foreach ([['%s', 'forged'], ['forged', '%s'], ['forged', '%s', 'forged']] as $shape) {
            $values = array_map(static fn(string $slot): string => \sprintf($slot, $genuine->values[0]), $shape);
            $headers = ['X-Webhook-Id' => self::EVENT_ID, 'X-Webhook-Signature' => 't=' . self::TIMESTAMP . ',v1=' . implode(',v1=', $values)];

            Assert::notNull($this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET)));
        }
    }

    /**
     * What the sender signs, the receiver verifies — for any payload, id,
     * secret and moment, and with any change to the payload or the id it stops
     * verifying.
     */
    #[Property(runs: 200)]
    public function whatIsSignedVerifiesAndNothingElseDoes(string $payload, string $eventId, string $secret, int $timestamp, string $noise): void
    {
        $verifier = $this->verifierAt($timestamp);
        $secrets = new WebhookSecrets($secret);
        $headers = $this->headers(secret: $secret, timestamp: $timestamp, payload: $payload, eventId: $eventId);

        $verified = $verifier->verify($payload, $headers, $secrets);

        Assert::same($verified?->eventId, $eventId);
        Assert::same($verified?->signedAt->getTimestamp(), $timestamp);
        Assert::null($verifier->verify($payload . $noise, $headers, $secrets));
        Assert::null($verifier->verify($payload, ['X-Webhook-Id' => $eventId . $noise] + $headers, $secrets));
        Assert::null($verifier->verify($payload, $headers, new WebhookSecrets($secret . $noise)));
    }

    /** @return array<string, ArbitraryInterface> */
    public static function whatIsSignedVerifiesAndNothingElseDoesGenerators(): array
    {
        // ids as a header carries them: no surrounding whitespace, no line breaks
        $token = Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._-:', minLength: 1, maxLength: 32);

        return [
            'payload' => Gen::string(),
            'eventId' => $token,
            'secret' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 !#$%&()*+,-./:;<=>?@[]^_{|}~', minLength: 1, maxLength: 48),
            'timestamp' => Gen::intBetween(1, 4_000_000_000),
            'noise' => $token,
        ];
    }

    /** @return iterable<string, array{string, string, string, int, string}> */
    public static function whatIsSignedVerifiesAndNothingElseDoesExamples(): iterable
    {
        yield 'empty payload' => ['', 'evt-1', 'whsec', 1717228800, 'x'];
        yield 'dotted id that reads as a timestamp' => ['{"amount":100}', 'order.1755600000', 'whsec', 1755600300, '0'];
        yield 'binary payload' => ["\0\xff\n", 'evt-1', 'whsec', 1, '.'];
    }
}
