<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use DateTimeImmutable;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\Webhooks\StandardWebhooksFormat;
use Rasuvaeff\Webhooks\StandardWebhooksSigner;
use Rasuvaeff\Webhooks\StandardWebhooksVerifier;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookSecrets;
use StandardWebhooks\Exception\WebhookVerificationException;
use StandardWebhooks\Webhook;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * The format against its reference implementation,
 * `standard-webhooks/standard-webhooks`: what one side signs the other
 * verifies, and what one refuses the other refuses.
 *
 * The reference library reads the system clock, so these tests sign at the
 * current time.
 */
#[Test]
#[Covers(StandardWebhooksSigner::class)]
#[Covers(StandardWebhooksVerifier::class)]
#[Covers(StandardWebhooksFormat::class)]
final class StandardWebhooksInteropTest
{
    /**
     * @return non-empty-array<non-empty-string, string>
     */
    private function sign(string $payload, string $eventId, WebhookSecrets $secrets, int $timestamp): array
    {
        return (new StandardWebhooksSigner())->sign(
            event: new WebhookEvent(id: $eventId, type: 'order.created', payload: $payload, occurredAt: new DateTimeImmutable('@1')),
            endpoint: new WebhookEndpoint(url: 'https://partner.example.com/webhook', secret: $secrets),
            at: new DateTimeImmutable('@' . $timestamp),
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function referenceAccepts(string $secret, string $payload, array $headers): bool
    {
        try {
            (new Webhook($secret))->verify($payload, $headers);
        } catch (WebhookVerificationException) {
            return false;
        }

        return true;
    }

    #[Property(runs: 100)]
    public function theReferenceLibraryVerifiesWhatThisPackageSigns(string $payload, string $eventId, string $key): void
    {
        $secret = 'whsec_' . base64_encode($key);
        $other = 'whsec_' . base64_encode($key . '-previous');
        $headers = $this->sign($payload, $eventId, new WebhookSecrets($secret), time());
        $rotating = $this->sign($payload, $eventId, new WebhookSecrets($other, $secret), time());

        Assert::true($this->referenceAccepts($secret, $payload, $headers));
        // mid-rotation the reference receiver may hold either secret
        Assert::true($this->referenceAccepts($secret, $payload, $rotating));
        Assert::true($this->referenceAccepts($other, $payload, $rotating));
        Assert::false($this->referenceAccepts($other, $payload, $headers));
        Assert::false($this->referenceAccepts($secret, $payload . 'x', $headers));
    }

    #[Property(runs: 100)]
    public function thisPackageVerifiesWhatTheReferenceLibrarySigns(string $payload, string $eventId, string $key): void
    {
        $now = time();
        $secret = 'whsec_' . base64_encode($key);
        $other = 'whsec_' . base64_encode($key . '-previous');
        $verifier = new StandardWebhooksVerifier(clock: new SimClock($now));
        $headers = [
            'webhook-id' => $eventId,
            'webhook-timestamp' => (string) $now,
            'webhook-signature' => (new Webhook($secret))->sign($eventId, $now, $payload),
        ];

        Assert::same($verifier->verify($payload, $headers, new WebhookSecrets($secret))?->eventId, $eventId);
        Assert::notNull($verifier->verify($payload, $headers, new WebhookSecrets($other, $secret)));
        Assert::null($verifier->verify($payload, $headers, new WebhookSecrets($other)));
        Assert::null($verifier->verify($payload . 'x', $headers, new WebhookSecrets($secret)));
    }

    /** @return array<string, ArbitraryInterface> */
    public static function generators(): array
    {
        return [
            'payload' => Gen::string(),
            'eventId' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-', minLength: 1, maxLength: 32),
            'key' => Gen::bytes(minLength: 1, maxLength: 64),
        ];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function theReferenceLibraryVerifiesWhatThisPackageSignsGenerators(): array
    {
        return self::generators();
    }

    /** @return array<string, ArbitraryInterface> */
    public static function thisPackageVerifiesWhatTheReferenceLibrarySignsGenerators(): array
    {
        return self::generators();
    }
}
