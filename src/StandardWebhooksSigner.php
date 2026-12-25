<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The Standard Webhooks format (https://www.standardwebhooks.com):
 * HMAC-SHA256 over `eventId.timestamp.payload`, sent as
 *
 * ```
 * webhook-id: <event id>
 * webhook-timestamp: <unix time>
 * webhook-signature: v1,<base64>
 * ```
 *
 * Use it when the receiver verifies with a Standard Webhooks library. An
 * endpoint with several secrets ({@see WebhookSecrets}) gets one signature per
 * secret, separated by spaces, the current secret's first — the rotation
 * scheme of the specification.
 *
 * A secret here is base64 text, optionally prefixed with `whsec_`, and the
 * decoded bytes are the key: {@see self::generateSecret()} makes one. A
 * secret that is not base64 is refused when the delivery is signed.
 *
 * @api
 */
final readonly class StandardWebhooksSigner implements WebhookSigner
{
    private const int SECRET_BYTES = 32;

    private StandardWebhooksFormat $format;

    /**
     * @param string $headerPrefix `webhook` gives the header names of the
     *                             specification; some services keep their own
     *                             (`svix` gives `svix-id` and so on)
     *
     * @throws InvalidArgumentException when the prefix is not a valid HTTP field name
     */
    public function __construct(string $headerPrefix = StandardWebhooksFormat::HEADER_PREFIX)
    {
        $this->format = new StandardWebhooksFormat($headerPrefix);
    }

    /**
     * A new secret in the form the specification recommends: `whsec_` and 32
     * random bytes in base64.
     *
     * @return non-empty-string
     */
    public static function generateSecret(): string
    {
        return StandardWebhooksFormat::SECRET_PREFIX . base64_encode(random_bytes(self::SECRET_BYTES));
    }

    /**
     * @throws InvalidArgumentException when the event id holds a `.`, the time
     *                                  is not after the Unix epoch, or a secret
     *                                  of the endpoint is not base64
     */
    #[\Override]
    public function sign(WebhookEvent $event, WebhookEndpoint $endpoint, DateTimeImmutable $at): array
    {
        $eventId = $event->getId();

        // `.` separates the id from the timestamp in the signed message, and
        // nothing else does: `a.1` at time 2 and `a` at time 1 with a payload
        // that starts with `2.` would be the same bytes under one signature
        if (str_contains($eventId, '.')) {
            throw new InvalidArgumentException('An event id must not contain "." in the Standard Webhooks format');
        }

        $timestamp = $at->getTimestamp();

        if ($timestamp < 1) {
            throw new InvalidArgumentException('Signature timestamp must be positive');
        }

        $signatures = [];

        foreach ($endpoint->getSecrets()->all() as $secret) {
            $signatures[] = StandardWebhooksFormat::VERSION . ',' . StandardWebhooksFormat::mac(
                eventId: $eventId,
                timestamp: $timestamp,
                payload: $event->getPayload(),
                key: StandardWebhooksFormat::key($secret),
            );
        }

        return [
            $this->format->idHeader => $eventId,
            $this->format->timestampHeader => (string) $timestamp,
            $this->format->signatureHeader => implode(' ', $signatures),
        ];
    }
}
