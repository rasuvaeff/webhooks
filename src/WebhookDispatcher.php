<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

/**
 * Makes one attempt to deliver an event to an endpoint.
 *
 * The record of the delivery is the caller's: it creates one with
 * {@see WebhookDelivery::create()} for a first attempt, or passes the one it
 * claimed from a {@see WebhookDeliveryStorage} for a retry. The dispatcher
 * returns that same delivery with the attempt recorded
 * ({@see WebhookDelivery::withAttempt()}) and, on success, the status
 * `Delivered`. It writes nothing to a storage — the caller persists the result
 * with `save()`, `markDelivered()` or `markFailed()`.
 *
 * A failed attempt normally comes back still `Pending`: whether it is retried
 * is the caller's retry policy. A dispatcher may return it as `Failed` when no
 * retry can change the answer — the receiver said `410 Gone`, say — and the
 * caller then records the failure without consulting the policy.
 *
 * A dispatcher does not create the record: one that did would make a retry
 * indistinguishable from a first attempt, every re-send a second delivery row
 * instead of a second attempt on the first.
 *
 * What a {@see WebhookSigner} throws for an event or an endpoint it cannot
 * sign — a configuration error, see there — is not a failed attempt, and a
 * dispatcher lets it through.
 *
 * @api
 */
interface WebhookDispatcher
{
    /**
     * @param WebhookDelivery $delivery the delivery this attempt belongs to; its
     *        id, claim token and attempt count carry over to the result
     */
    public function dispatch(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery;
}
