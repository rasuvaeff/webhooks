---
name: rasuvaeff-webhooks
description: >-
  Framework-agnostic HMAC-signed webhook infrastructure with rasuvaeff/webhooks —
  HmacSha256Signer, HmacSha256Verifier, StandardWebhooksSigner, StandardWebhooksVerifier, WebhookSecrets, ReplayGuard,
  WebhookDelivery, WebhookRetryPolicy. Use when writing, reviewing or debugging
  webhook signing, inbound signature verification, replay protection or
  delivery retries in a project that has this package installed, or when a
  webhook endpoint accepts requests without verifying `X-Webhook-Signature`.
---

# rasuvaeff/webhooks

Outbound HMAC-SHA256 signing, inbound verification, replay protection and
retry policy for webhooks. No HTTP client dependency — you implement
`WebhookDispatcher`. Namespace `Rasuvaeff\Webhooks\`.

## Safety rules — verify these on every change

1. **Never hand-roll signing or comparison.** The canonical signed message is
   `"{strlen(eventId)}.{eventId}.{timestamp}.{strlen(payload)}.{payload}"` where
   `payload` is the exact raw HTTP body string — do not re-encode JSON before
   verifying. The length prefixes keep the message canonical: `.` is legal
   inside an event id, and a scheme without them lets an intercepted delivery be
   re-framed around the same signature. Comparison must be constant-time; the
   package uses `hash_equals()` internally.

   ```php
   $verifier->verify(payload: $rawBody, headers: $request->getHeaders(), secrets: $secrets); // correct
   hash_hmac('sha256', $payload, $secret) === $received;                                     // wrong: timing leak, wrong message
   ```

   **Rotate a secret without downtime.** Give the endpoint
   `new WebhookSecrets('new', 'old')`: the sender signs with both, and a
   receiver verifying with `HmacSha256Verifier` accepts either. A receiver that
   reads a single `v1` has to switch at the same moment as the sender.

   **Standard Webhooks is a different pair, not an option.** When the other
   side uses a Standard Webhooks library, use `StandardWebhooksSigner` and
   `StandardWebhooksVerifier` (`webhook-id`, `webhook-timestamp`,
   `webhook-signature: v1,<base64>`). The secret there is base64 with an
   optional `whsec_` prefix — `StandardWebhooksSigner::generateSecret()` makes
   one — and an event id must not contain `.`: that format has no length
   prefixes, so the signer throws and the verifier returns `null`. Never mix
   the pairs: a signer of one format with a verifier of the other never
   verifies.

2. **Replay protection is mandatory on inbound endpoints.** A valid signature
   alone is replayable within the timestamp tolerance. Use the event ID from
   the verified webhook as the nonce: `ReplayGuard::accept($verified->eventId)`
   throws `RuntimeException` on a duplicate; `NonceStorage::add()` must be
   atomic and return `false` on duplicates.

3. **Secrets never go in URLs or logs — and the endpoint URL counts as one.**
   The signature travels in the headers the signer returns
   (`X-Webhook-Signature: t={ts},v1={hex}` by default) and the secret comes from config/DI. `WebhookDelivery` deliberately stores only
   `endpointUrl` — never add the secret to it. That does **not** make a delivery
   safe to log as-is: `WebhookEndpoint` rejects credentials in the URL but
   accepts a query string, and stores the URL verbatim, so
   `https://host/hook?token=…` puts the receiver's credential into every log
   line, metric label and error report that echoes the delivery. Redact query
   and fragment first:

   ```php
   $parts = parse_url($delivery->getEndpointUrl());
   $safe = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');
   ```

4. **The endpoint URL is attacker-controlled input.** `WebhookEndpoint` blocks
   loopback/private/link-local/reserved IP literals — including the root-label
   spellings `localhost.` and `127.0.0.1.`, which resolvers treat as the same
   names (`allowPrivateNetwork: true` opts back in) — but does not resolve host
   names: your dispatcher must resolve-and-filter, pin the connection to the checked
   addresses, refuse redirects (or re-check every hop) and set timeouts. Guzzle's
   defaults do none of it: use `rasuvaeff/pinned-http-client` as the PSR-18 client
   (`examples/dispatcher.php`) and write only fixed text to `lastError`.

5. **Workers claim, they do not poll.** `findPending()` hands the same
   deliveries to every worker and ignores backoff; a worker takes its batch
   with `claimReady()`. Pass each claimed delivery to
   `dispatch($event, $endpoint, $claimed)` — the dispatcher records the attempt
   on that record; never create a new `WebhookDelivery` for a retry. Mark or
   `releaseClaim()` everything `claimReady()` returned. Every write
   (`save()`, `markDelivered()`, `markFailed()`, `releaseClaim()`) returns `bool`:
   `false` means the lease was taken over and nothing was written — log it. `save()` never changes the status of a
   delivery that already exists, and neither does a claim — only
   `markDelivered()`/`markFailed()` write a status, which is what stops a stale
   copy from resurrecting a finished delivery.

6. **`WebhookVerifier::verify()` returns `?VerifiedWebhook` — it does not throw.**
   Reject the request yourself on `null`; do not try to tell the reasons apart. Timestamp tolerance
   (`toleranceSeconds`, default in examples 300) bounds the replay window.

7. **Pass the domain event's id to `WebhookEvent::create(id: ...)`.** That id
   leaves in `X-Webhook-Id` and is the receiver's deduplication key — if the
   package generates one, a republish of the same domain event arrives under a
   new id and the receiver cannot tell it is a duplicate. Omitted, the id is 32
   random hex characters. An event id is 1–255 printable ASCII
   characters with no space at either end. `WebhookDelivery::create(id: ...)`
   exists too; the bundled storages hold 32 characters for it.

8. **Finalize exhausted deliveries.** When `WebhookRetryPolicy::shouldRetry()`
   is `false`, call `$storage->markFailed($delivery)` — otherwise the delivery
   stays `Pending` forever.

## Canonical usage

```php
use Rasuvaeff\Webhooks\{HmacSha256Signer, HmacSha256Verifier, WebhookSecrets};

// Outbound: the signer returns the headers to send; the body is $event->getPayload()
$headers = (new HmacSha256Signer())->sign(event: $event, endpoint: $endpoint, at: $clock->now());
// ['X-Webhook-Id' => '<event id>', 'X-Webhook-Signature' => 't=1717228800,v1=<hex>']

// Inbound: verify the raw body and the headers as they came, then guard against replay
$verifier = new HmacSha256Verifier(clock: $clock, toleranceSeconds: 300);
$verified = $verifier->verify(payload: $rawBody, headers: $request->getHeaders(), secrets: new WebhookSecrets($secret));

if ($verified === null) {
    // reject: 401
}

$guard->accept($verified->eventId);
```

## Full API

The complete reference — `WebhookEvent`/`WebhookEndpoint` value objects,
delivery tracking, `WebhookRetryPolicy::fixed()`/`exponential()`, storage
interfaces — ships with the package: read
`vendor/rasuvaeff/webhooks/llms.txt` before guessing a method name.
