<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use DateTimeImmutable;

/**
 * Signs one delivery of an event and says which request headers carry the
 * result.
 *
 * The signer owns the wire format: the header names, how the signature is
 * encoded, how several secrets are represented. A dispatcher copies what it
 * gets onto the request and knows none of it, so switching the format is
 * replacing the signer — and the {@see WebhookVerifier} on the other side.
 *
 * @api
 */
interface WebhookSigner
{
    /**
     * @param DateTimeImmutable $at the moment of this attempt; a retry is signed anew
     *
     * @return non-empty-array<non-empty-string, string> header name => value. The
     *         payload to send is exactly {@see WebhookEvent::getPayload()}: the
     *         signature covers those bytes
     */
    public function sign(WebhookEvent $event, WebhookEndpoint $endpoint, DateTimeImmutable $at): array;
}
