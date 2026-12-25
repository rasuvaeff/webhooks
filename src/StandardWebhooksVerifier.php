<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Verifies the Standard Webhooks format — what {@see StandardWebhooksSigner}
 * and the Standard Webhooks libraries of other languages send.
 *
 * Every `v1` signature in the header is compared with the signature each
 * secret would have made, so a key rotation on either side keeps working.
 * Signatures of other versions (the asymmetric ones) are skipped.
 *
 * @api
 */
final readonly class StandardWebhooksVerifier implements WebhookVerifier
{
    private StandardWebhooksFormat $format;

    /**
     * @param int $toleranceSeconds how far the signed timestamp may be from
     *                              now, in either direction
     * @param string $headerPrefix `webhook` gives the header names of the
     *                             specification; `svix` reads `svix-id` and so on
     *
     * @throws InvalidArgumentException when the tolerance is negative or the
     *                                  prefix is not a valid HTTP field name
     */
    public function __construct(
        private ClockInterface $clock,
        private int $toleranceSeconds = 300,
        string $headerPrefix = StandardWebhooksFormat::HEADER_PREFIX,
    ) {
        if ($toleranceSeconds < 0) {
            throw new InvalidArgumentException('Tolerance seconds must be non-negative');
        }

        $this->format = new StandardWebhooksFormat($headerPrefix);
    }

    /**
     * @throws InvalidArgumentException when a secret is not base64: that is a
     *                                  mistake in the receiver's configuration,
     *                                  not a property of the request
     */
    #[\Override]
    public function verify(
        string $payload,
        array $headers,
        #[\SensitiveParameter]
        WebhookSecrets $secrets,
    ): ?VerifiedWebhook {
        $keys = [];

        foreach ($secrets->all() as $secret) {
            $keys[] = StandardWebhooksFormat::key($secret);
        }

        $eventId = StandardWebhooksFormat::single($headers, $this->format->idHeader);
        $rawTimestamp = StandardWebhooksFormat::single($headers, $this->format->timestampHeader);
        $rawSignatures = StandardWebhooksFormat::single($headers, $this->format->signatureHeader);

        if ($eventId === null || $eventId === '' || $rawTimestamp === null || $rawSignatures === null) {
            return null;
        }

        // the signed message is not canonical for such an id: see the signer
        if (str_contains($eventId, '.')) {
            return null;
        }

        if (preg_match('/^\d{1,18}\z/', $rawTimestamp) !== 1) {
            return null;
        }

        $timestamp = (int) $rawTimestamp;

        if ($timestamp < 1 || abs($this->clock->now()->getTimestamp() - $timestamp) > $this->toleranceSeconds) {
            return null;
        }

        $candidates = $this->candidates($rawSignatures);
        $matched = false;

        // every pair is compared: how long this takes must not say which secret
        // matched, or whether one did
        foreach ($keys as $key) {
            $expected = StandardWebhooksFormat::mac(
                eventId: $eventId,
                timestamp: $timestamp,
                payload: $payload,
                key: $key,
            );

            foreach ($candidates as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    $matched = true;
                }
            }
        }

        if (!$matched) {
            return null;
        }

        return new VerifiedWebhook(
            eventId: $eventId,
            signedAt: (new DateTimeImmutable())->setTimestamp($timestamp),
        );
    }

    /**
     * The `v1` signatures of a `v1,<base64> v1a,<base64> ...` header.
     *
     * @return list<string>
     */
    private function candidates(string $header): array
    {
        $candidates = [];

        foreach (explode(' ', $header) as $entry) {
            $parts = explode(',', $entry, 2);

            if (\count($parts) === 2 && $parts[0] === StandardWebhooksFormat::VERSION) {
                $candidates[] = $parts[1];
            }
        }

        return $candidates;
    }
}
