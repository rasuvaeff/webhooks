<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\Webhooks\StandardWebhooksFormat;
use Rasuvaeff\Webhooks\StandardWebhooksSigner;
use Rasuvaeff\Webhooks\StandardWebhooksVerifier;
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
#[Covers(StandardWebhooksVerifier::class)]
#[Covers(StandardWebhooksFormat::class)]
final class StandardWebhooksVerifierTest
{
    private StandardWebhooksVerifier $verifier;

    private const int TIMESTAMP = 1614265330;
    private const string SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    private const string EVENT_ID = 'msg_p5jXN8AQM9LWM0D4loKWxJek';
    private const string PAYLOAD = '{"test": 2432232314}';
    private const string SIGNATURE = 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';
    private const array SECRETS = [
        'old' => 'whsec_b2xkLXNlY3JldC1vbGQtc2VjcmV0LW9sZA==',
        'new' => 'whsec_bmV3LXNlY3JldC1uZXctc2VjcmV0LW5ldw==',
        'x' => 'whsec_eC1zZWNyZXQteC1zZWNyZXQteC1zZWNyZXQ=',
        'y' => 'whsec_eS1zZWNyZXQteS1zZWNyZXQteS1zZWNyZXQ=',
    ];

    #[BeforeTest]
    public function setUp(): void
    {
        $this->verifier = new StandardWebhooksVerifier(clock: new SimClock(self::TIMESTAMP));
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
        ?StandardWebhooksSigner $signer = null,
    ): array {
        return ($signer ?? new StandardWebhooksSigner())->sign(
            event: new WebhookEvent(id: $eventId, type: 'order.created', payload: $payload, occurredAt: new DateTimeImmutable('@1')),
            endpoint: new WebhookEndpoint(url: 'https://partner.example.com/webhook', secret: $secret),
            at: new DateTimeImmutable('@' . $timestamp),
        );
    }

    private function verifierAt(int $now, int $tolerance = 300): StandardWebhooksVerifier
    {
        return new StandardWebhooksVerifier(clock: new SimClock($now), toleranceSeconds: $tolerance);
    }

    /**
     * @param array<array-key, string|list<string>> $headers
     */
    private function accepted(array $headers, string $payload = self::PAYLOAD): bool
    {
        return $this->verifier->verify($payload, $headers, new WebhookSecrets(self::SECRET)) instanceof VerifiedWebhook;
    }

    /**
     * The test vector of the specification, as another library would send it.
     */
    public function theSpecificationVectorIsVerifiedAndSaysWhatWasSigned(): void
    {
        $verified = $this->verifier->verify(
            self::PAYLOAD,
            ['webhook-id' => self::EVENT_ID, 'webhook-timestamp' => '1614265330', 'webhook-signature' => self::SIGNATURE],
            new WebhookSecrets(self::SECRET),
        );

        Assert::instanceOf($verified, VerifiedWebhook::class);
        Assert::same($verified->eventId, self::EVENT_ID);
        Assert::same($verified->signedAt->getTimestamp(), self::TIMESTAMP);
    }

    public function thePrefixOfTheSecretIsOptional(): void
    {
        Assert::notNull($this->verifier->verify(self::PAYLOAD, $this->headers(), new WebhookSecrets('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw')));
    }

    public function rejectsASignatureThatIsNotTheRightOne(): void
    {
        Assert::false($this->accepted(['webhook-signature' => 'v1,' . base64_encode(str_repeat("\0", 32))] + $this->headers()));
    }

    public function rejectsAWebhookSignedWithAnotherSecret(): void
    {
        Assert::false($this->accepted($this->headers(secret: self::SECRETS['x'])));
    }

    public function rejectsAnotherEventIdThanTheSignedOne(): void
    {
        Assert::false($this->accepted(['webhook-id' => 'msg_other'] + $this->headers()));
    }

    public function rejectsATamperedPayload(): void
    {
        Assert::false($this->accepted($this->headers(), '{"test": 2432232315}'));
    }

    public function rejectsATimestampMovedIntoTheWindow(): void
    {
        // an old capture re-stamped by the attacker: the signature covers the timestamp
        $old = $this->headers(timestamp: self::TIMESTAMP - 86_400);

        Assert::false($this->accepted(['webhook-timestamp' => (string) self::TIMESTAMP] + $old));
    }

    /**
     * The id `order.1` at time 2 and the id `order` at time 1 with a payload
     * that starts with `2.` are the same signed bytes. Neither reading is
     * accepted: the dot is refused before anything is compared.
     */
    public function rejectsAnEventIdWithADotEvenUnderAMatchingSignature(): void
    {
        $key = StandardWebhooksFormat::key(self::SECRET);
        $signature = 'v1,' . StandardWebhooksFormat::mac(eventId: 'order.' . self::TIMESTAMP, timestamp: self::TIMESTAMP, payload: 'x', key: $key);

        Assert::false($this->accepted(
            ['webhook-id' => 'order.' . self::TIMESTAMP, 'webhook-timestamp' => (string) self::TIMESTAMP, 'webhook-signature' => $signature],
            'x',
        ));
        // the same bytes re-framed: here the signature is genuine for what is read
        Assert::true($this->accepted(
            ['webhook-id' => 'order', 'webhook-timestamp' => (string) self::TIMESTAMP, 'webhook-signature' => $signature],
            self::TIMESTAMP . '.x',
        ));
    }

    #[DataProvider('toleranceProvider')]
    public function theToleranceIsInclusiveInBothDirections(int $tolerance, int $offset, bool $accepted): void
    {
        $verified = $this->verifierAt(self::TIMESTAMP + $offset, $tolerance)->verify(self::PAYLOAD, $this->headers(), new WebhookSecrets(self::SECRET));

        Assert::same($verified instanceof VerifiedWebhook, $accepted);
    }

    public static function toleranceProvider(): iterable
    {
        yield 'default: same second' => [300, 0, true];
        yield 'default: exactly at the boundary' => [300, 300, true];
        yield 'default: one second over' => [300, 301, false];
        yield 'default: signed exactly at the boundary ahead' => [300, -300, true];
        yield 'default: signed one second too far ahead' => [300, -301, false];
        yield 'custom: inside' => [60, 60, true];
        yield 'custom: over' => [60, 61, false];
        yield 'zero: the same second' => [0, 0, true];
        yield 'zero: one second later' => [0, 1, false];
        yield 'zero: one second earlier' => [0, -1, false];
    }

    public function theDefaultToleranceIsFiveMinutes(): void
    {
        $headers = $this->headers();
        $secrets = new WebhookSecrets(self::SECRET);

        Assert::notNull((new StandardWebhooksVerifier(clock: new SimClock(self::TIMESTAMP + 300)))->verify(self::PAYLOAD, $headers, $secrets));
        Assert::null((new StandardWebhooksVerifier(clock: new SimClock(self::TIMESTAMP + 301)))->verify(self::PAYLOAD, $headers, $secrets));
    }

    #[DataProvider('toleranceArgumentProvider')]
    public function theToleranceMustNotBeNegative(int $tolerance, bool $accepted): void
    {
        $thrown = null;

        try {
            new StandardWebhooksVerifier(clock: new SimClock(), toleranceSeconds: $tolerance);
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), $accepted ? null : 'Tolerance seconds must be non-negative');
    }

    public static function toleranceArgumentProvider(): iterable
    {
        yield 'negative' => [-1, false];
        yield 'zero' => [0, true];
    }

    /**
     * A secret that is not base64 is the receiver's own misconfiguration: it
     * is reported whatever the request looks like, instead of every webhook
     * being quietly refused.
     */
    public function aSecretThatIsNotBase64IsReportedNotHiddenAsARefusal(): void
    {
        $thrown = [];

        foreach ([$this->headers(), []] as $headers) {
            try {
                $this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET, 'not base64!'));
            } catch (InvalidArgumentException $e) {
                $thrown[] = $e->getMessage();
            }
        }

        Assert::same($thrown, array_fill(0, 2, 'A Standard Webhooks secret must be base64, optionally prefixed with "whsec_"'));
    }

    // --- headers ------------------------------------------------------------

    public function headerNamesAreMatchedWhateverTheirCase(): void
    {
        $signed = $this->headers();
        $headers = ['Webhook-Id' => $signed['webhook-id'], 'WEBHOOK-TIMESTAMP' => $signed['webhook-timestamp'], 'Webhook-Signature' => $signed['webhook-signature'], 'content-type' => 'application/json'];

        Assert::true($this->accepted($headers));
    }

    public function acceptsHeadersAsListsTheWayPsr7ReturnsThem(): void
    {
        $headers = array_map(static fn(string $value): array => [$value], $this->headers()) + ['Accept' => ['a', 'b']];

        Assert::true($this->accepted($headers));
    }

    public function whitespaceAroundAHeaderValueIsNotPartOfIt(): void
    {
        $headers = array_map(static fn(string $value): string => ' ' . $value . "\t", $this->headers());

        Assert::same($this->verifier->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET))?->eventId, self::EVENT_ID);
    }

    /**
     * @param \Closure(array<string, string>): array<array-key, string|list<string>> $break
     */
    #[DataProvider('untrustworthyHeadersProvider')]
    public function rejectsHeadersThatAreMissingRepeatedOrMalformed(\Closure $break): void
    {
        Assert::false($this->accepted($break($this->headers())));
    }

    public static function untrustworthyHeadersProvider(): iterable
    {
        $without = static fn(string $name): \Closure => static fn(array $h): array => array_diff_key($h, [$name => true]);
        $twice = static fn(string $name): \Closure => static fn(array $h): array => [$name => [$h[$name], $h[$name]]] + $h;
        $respelled = static fn(string $name): \Closure => static fn(array $h): array => $h + [strtoupper($name) => $h[$name]];
        $with = static fn(string $name, string|array $value): \Closure => static fn(array $h): array => [$name => $value] + $h;

        yield 'no headers at all' => [static fn(array $h): array => []];

        foreach (['webhook-id', 'webhook-timestamp', 'webhook-signature'] as $name) {
            yield 'no ' . $name => [$without($name)];
            yield $name . ' sent twice' => [$twice($name)];
            yield $name . ' sent twice under two spellings' => [$respelled($name)];
            yield 'empty ' . $name => [$with($name, '')];
            yield 'empty list of ' . $name => [$with($name, [])];
        }

        yield 'blank id' => [$with('webhook-id', '   ')];
        yield 'a timestamp that is not a number' => [$with('webhook-timestamp', 'yesterday')];
        yield 'a timestamp with a fraction' => [$with('webhook-timestamp', self::TIMESTAMP . '.0')];
        yield 'a timestamp with a sign' => [$with('webhook-timestamp', '+' . self::TIMESTAMP)];
        yield 'a timestamp followed by a line break' => [$with('webhook-timestamp', [self::TIMESTAMP . "\nx"])];
        yield 'a timestamp longer than any real one' => [$with('webhook-timestamp', str_repeat('1', 19))];
        yield 'a signature header that is not one' => [$with('webhook-signature', 'garbage')];
        yield 'a signature without its version' => [$with('webhook-signature', substr(self::SIGNATURE, 3))];
        yield 'the signature under another version' => [$with('webhook-signature', 'v1a,' . substr(self::SIGNATURE, 3))];
        yield 'the signature under a version that only starts like v1' => [$with('webhook-signature', 'v11,' . substr(self::SIGNATURE, 3))];
        yield 'signatures separated by a comma' => [$with('webhook-signature', 'v1,AAAA,' . self::SIGNATURE)];
    }

    public function aTimestampOfZeroIsRefusedEvenInsideTheTolerance(): void
    {
        $key = StandardWebhooksFormat::key(self::SECRET);
        $headers = [
            'webhook-id' => self::EVENT_ID,
            'webhook-timestamp' => '0',
            'webhook-signature' => 'v1,' . StandardWebhooksFormat::mac(eventId: self::EVENT_ID, timestamp: 0, payload: self::PAYLOAD, key: $key),
        ];

        Assert::null($this->verifierAt(0)->verify(self::PAYLOAD, $headers, new WebhookSecrets(self::SECRET)));
        Assert::notNull($this->verifierAt(1)->verify(self::PAYLOAD, $this->headers(timestamp: 1), new WebhookSecrets(self::SECRET)));
    }

    public function aTimestampOf18DigitsIsStillRead(): void
    {
        $timestamp = 100_000_000_000_000_000;

        Assert::notNull($this->verifierAt($timestamp)->verify(self::PAYLOAD, $this->headers(timestamp: $timestamp), new WebhookSecrets(self::SECRET)));
    }

    public function theHeaderPrefixIsTheVerifiersToChoose(): void
    {
        $verifier = new StandardWebhooksVerifier(clock: new SimClock(self::TIMESTAMP), headerPrefix: 'svix');
        $headers = $this->headers(signer: new StandardWebhooksSigner(headerPrefix: 'svix'));
        $secrets = new WebhookSecrets(self::SECRET);

        Assert::same($verifier->verify(self::PAYLOAD, $headers, $secrets)?->eventId, self::EVENT_ID);
        // and the default names are not looked at
        Assert::null($this->verifier->verify(self::PAYLOAD, $headers, $secrets));
        Assert::null($verifier->verify(self::PAYLOAD, $this->headers(), $secrets));
    }

    public function rejectsAPrefixThatIsNotAFieldName(): void
    {
        $thrown = null;

        try {
            new StandardWebhooksVerifier(clock: new SimClock(), headerPrefix: 'web hook');
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'Invalid header name "web hook"');
    }

    // --- key rotation ---------------------------------------------------------

    /**
     * @param non-empty-list<non-empty-string> $senderSecrets
     * @param non-empty-list<non-empty-string> $receiverSecrets
     */
    #[DataProvider('rotationProvider')]
    public function aKeyIsRotatedWithoutAWindowOfFailures(array $senderSecrets, array $receiverSecrets, bool $accepted): void
    {
        $secrets = static fn(array $names): WebhookSecrets => new WebhookSecrets(...array_map(static fn(string $name): string => self::SECRETS[$name], $names));

        $verified = $this->verifier->verify(self::PAYLOAD, $this->headers(secret: $secrets($senderSecrets)), $secrets($receiverSecrets));

        Assert::same($verified instanceof VerifiedWebhook, $accepted);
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

    /**
     * One genuine `v1` is enough wherever it stands, and signatures of other
     * versions — the asymmetric ones a sender may add — are passed over.
     */
    public function oneGenuineSignatureAmongOthersIsEnough(): void
    {
        $forged = 'v1,' . base64_encode(str_repeat("\1", 32));
        $asymmetric = 'v1a,' . base64_encode(str_repeat("\2", 64));

        foreach ([[self::SIGNATURE, $forged], [$forged, self::SIGNATURE], [$asymmetric, self::SIGNATURE, $forged], [self::SIGNATURE, '', 'v2']] as $signatures) {
            Assert::true($this->accepted(['webhook-signature' => implode(' ', $signatures)] + $this->headers()));
        }
    }

    /**
     * What the sender signs, the receiver verifies — for any payload, id,
     * secret and moment, and with any change to the payload, the id or the
     * time it stops verifying.
     */
    #[Property(runs: 200)]
    public function whatIsSignedVerifiesAndNothingElseDoes(string $payload, string $eventId, string $key, int $timestamp, string $noise): void
    {
        $verifier = $this->verifierAt($timestamp);
        $secret = 'whsec_' . base64_encode($key);
        $secrets = new WebhookSecrets($secret);
        $headers = $this->headers(secret: $secret, timestamp: $timestamp, payload: $payload, eventId: $eventId);

        $verified = $verifier->verify($payload, $headers, $secrets);

        Assert::same($verified?->eventId, $eventId);
        Assert::same($verified?->signedAt->getTimestamp(), $timestamp);
        Assert::null($verifier->verify($payload . $noise, $headers, $secrets));
        Assert::null($verifier->verify($payload, ['webhook-id' => $eventId . $noise] + $headers, $secrets));
        Assert::null($verifier->verify($payload, ['webhook-timestamp' => (string) ($timestamp + 1)] + $headers, $secrets));
        Assert::null($verifier->verify($payload, $headers, new WebhookSecrets('whsec_' . base64_encode($key . $noise))));
    }

    /** @return array<string, ArbitraryInterface> */
    public static function whatIsSignedVerifiesAndNothingElseDoesGenerators(): array
    {
        // ids as a header carries them, and without the dot this format refuses
        $token = Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-:', minLength: 1, maxLength: 32);

        return [
            'payload' => Gen::string(),
            'eventId' => $token,
            'key' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyz0123456789', minLength: 1, maxLength: 64),
            'timestamp' => Gen::intBetween(1, 4_000_000_000),
            'noise' => $token,
        ];
    }

    /** @return iterable<string, array{string, string, string, int, string}> */
    public static function whatIsSignedVerifiesAndNothingElseDoesExamples(): iterable
    {
        yield 'empty payload' => ['', 'evt-1', 'k', 1717228800, 'x'];
        yield 'a payload that reads as a timestamp and more' => ['1755600300.{"amount":100}', 'order', 'k', 1755600000, '0'];
        yield 'binary payload' => ["\0\xff\n", 'evt-1', 'key', 1, '_'];
    }
}
