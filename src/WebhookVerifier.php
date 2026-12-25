<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

/**
 * Checks an incoming webhook against the secrets of its sender.
 *
 * The receiving half of a {@see WebhookSigner}: it knows the same wire format,
 * so it takes the request headers as they came and finds its own in them.
 *
 * @api
 */
interface WebhookVerifier
{
    /**
     * Null when the webhook must not be trusted — a header is missing, repeated
     * or malformed, the timestamp is outside the tolerance, or no signature
     * matches any secret. The reasons are deliberately not told apart: a
     * receiver answers all of them the same way, and the difference is of use
     * only to whoever is forging the request.
     *
     * A verified webhook can still be a replay of a genuine one inside the
     * tolerance window: pass {@see VerifiedWebhook::$eventId} to
     * {@see ReplayGuard}.
     *
     * @param string $payload the raw request body, byte for byte — not a
     *                        re-encoded copy of the decoded JSON
     * @param array<array-key, string|list<string>> $headers the request headers,
     *        as `$request->getHeaders()` of PSR-7 returns them or as a plain
     *        name => value map; names are matched case-insensitively
     *
     * @throws \InvalidArgumentException when the secrets cannot be used in
     *         the verifier's format. That is a mistake in the receiver's
     *         configuration, reported whatever the request looks like — never
     *         a property of the request
     */
    public function verify(
        string $payload,
        array $headers,
        WebhookSecrets $secrets,
    ): ?VerifiedWebhook;
}
