<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use DateTimeImmutable;

/**
 * What a {@see WebhookVerifier} learned from a webhook whose signature holds.
 *
 * Both values are covered by the signature. The event id is the nonce for
 * {@see ReplayGuard} and the key a receiver deduplicates on.
 *
 * @api
 */
final readonly class VerifiedWebhook
{
    /**
     * @param non-empty-string $eventId
     */
    public function __construct(
        public string $eventId,
        public DateTimeImmutable $signedAt,
    ) {}
}
