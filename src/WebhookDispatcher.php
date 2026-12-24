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
 * Creating the record inside the dispatcher, as earlier versions did, made a
 * retry indistinguishable from a first attempt: every re-send produced a second
 * delivery row instead of a second attempt on the first.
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
