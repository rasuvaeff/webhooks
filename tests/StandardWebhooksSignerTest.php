<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\Webhooks\StandardWebhooksFormat;
use Rasuvaeff\Webhooks\StandardWebhooksSigner;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookSecrets;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(StandardWebhooksSigner::class)]
#[Covers(StandardWebhooksFormat::class)]
final class StandardWebhooksSignerTest
{
    private const int TIMESTAMP = 1614265330;
    private const string SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    private const string OTHER_SECRET = 'whsec_c2Vjb25kLXNlY3JldC1mb3ItdGVzdHM=';
    private const string EVENT_ID = 'msg_p5jXN8AQM9LWM0D4loKWxJek';
    private const string PAYLOAD = '{"test": 2432232314}';
    private const string SIGNATURE = 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';

    /**
     * @return non-empty-array<non-empty-string, string>
     */
    private function sign(
        string|WebhookSecrets $secret = self::SECRET,
        string $payload = self::PAYLOAD,
        int $timestamp = self::TIMESTAMP,
        string $eventId = self::EVENT_ID,
        ?StandardWebhooksSigner $signer = null,
    ): array {
        return ($signer ?? new StandardWebhooksSigner())->sign(
            event: new WebhookEvent(id: $eventId, type: 'order.created', payload: $payload, occurredAt: new DateTimeImmutable('@1')),
            endpoint: new WebhookEndpoint(url: 'https://partner.example.com/webhook', secret: $secret),
            at: new DateTimeImmutable('@' . $timestamp),
        );
    }

    /**
     * The test vector of the specification: the bytes every Standard Webhooks
     * library produces for this input.
     */
    public function theSpecificationVectorIsReproduced(): void
    {
        Assert::same($this->sign(), [
            'webhook-id' => self::EVENT_ID,
            'webhook-timestamp' => '1614265330',
            'webhook-signature' => self::SIGNATURE,
        ]);
    }

    public function theSignatureIsHmacSha256OfIdTimestampAndPayloadInBase64(): void
    {
        $key = base64_decode('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', strict: true);
        \assert(\is_string($key));
        $expected = 'v1,' . base64_encode(hash_hmac('sha256', 'evt-1.1700000000.{}', $key, binary: true));

        Assert::same($this->sign(payload: '{}', timestamp: 1700000000, eventId: 'evt-1')['webhook-signature'], $expected);
    }

    public function thePrefixOfTheSecretIsOptional(): void
    {
        Assert::same($this->sign(secret: 'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw')['webhook-signature'], self::SIGNATURE);
    }

    public function onlyALeadingPrefixIsTakenOffTheSecret(): void
    {
        $thrown = null;

        try {
            // `whsec_` in the middle is not base64 and is not a prefix either
            $this->sign(secret: 'MfKQ9r8Gwhsec_KYqrTwjU');
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::notNull($thrown);
    }

    public function everySecretOfTheEndpointSignsTheCurrentOneFirst(): void
    {
        $both = $this->sign(secret: new WebhookSecrets(self::OTHER_SECRET, self::SECRET))['webhook-signature'];

        Assert::same($both, $this->sign(secret: self::OTHER_SECRET)['webhook-signature'] . ' ' . self::SIGNATURE);
    }

    #[DataProvider('notBase64Provider')]
    public function rejectsASecretThatIsNotBase64(string $secret): void
    {
        $thrown = null;

        try {
            $this->sign(secret: $secret);
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'A Standard Webhooks secret must be base64, optionally prefixed with "whsec_"');
    }

    public static function notBase64Provider(): iterable
    {
        yield 'characters outside the alphabet' => ['whsec_not base64!'];
        yield 'nothing after the prefix' => ['whsec_'];
        yield 'a plain passphrase' => ['correct-horse-battery'];
    }

    #[DataProvider('dottedIdProvider')]
    public function rejectsAnEventIdWithADot(string $eventId): void
    {
        $thrown = null;

        try {
            $this->sign(eventId: $eventId);
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'An event id must not contain "." in the Standard Webhooks format');
    }

    public static function dottedIdProvider(): iterable
    {
        yield 'in the middle' => ['order.1755600000'];
        yield 'at the start' => ['.order'];
        yield 'at the end' => ['order.'];
    }

    /**
     * Why the dot is refused: without the check these two deliveries would be
     * the same signed bytes — one signature, two different messages.
     */
    public function aDottedIdWouldMakeTwoMessagesShareOneSignature(): void
    {
        $key = StandardWebhooksFormat::key(self::SECRET);

        Assert::same(
            StandardWebhooksFormat::mac(eventId: 'order.1', timestamp: 2, payload: 'x', key: $key),
            StandardWebhooksFormat::mac(eventId: 'order', timestamp: 1, payload: '2.x', key: $key),
        );
    }

    #[DataProvider('epochProvider')]
    public function theTimeMustBeAfterTheUnixEpoch(int $timestamp, bool $accepted): void
    {
        $thrown = null;

        try {
            $this->sign(timestamp: $timestamp);
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), $accepted ? null : 'Signature timestamp must be positive');
    }

    public static function epochProvider(): iterable
    {
        yield 'before the epoch' => [-1, false];
        yield 'the epoch itself' => [0, false];
        yield 'the first second' => [1, true];
    }

    public function theHeaderPrefixIsTheSignersToChoose(): void
    {
        $headers = $this->sign(signer: new StandardWebhooksSigner(headerPrefix: 'svix'));

        Assert::same($headers, [
            'svix-id' => self::EVENT_ID,
            'svix-timestamp' => '1614265330',
            'svix-signature' => self::SIGNATURE,
        ]);
    }

    #[DataProvider('invalidPrefixProvider')]
    public function rejectsAPrefixThatIsNotAFieldName(string $prefix): void
    {
        $thrown = null;

        try {
            new StandardWebhooksSigner(headerPrefix: $prefix);
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), \sprintf('Invalid header name "%s"', $prefix));
    }

    public static function invalidPrefixProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['web hook'];
        yield 'line break' => ["webhook\r\n"];
    }

    public function aGeneratedSecretIsPrefixedBase64Of32RandomBytes(): void
    {
        $first = StandardWebhooksSigner::generateSecret();
        $second = StandardWebhooksSigner::generateSecret();

        Assert::true(str_starts_with($first, 'whsec_'));
        Assert::same(\strlen(StandardWebhooksFormat::key($first)), 32);
        Assert::same(base64_encode(StandardWebhooksFormat::key($first)), substr($first, 6));
        Assert::false($first === $second);
        Assert::same(\count($this->sign(secret: $first)), 3);
    }
}
