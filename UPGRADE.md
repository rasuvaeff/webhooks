# Upgrade guide

## 0.1 → 1.0

### Writes of `WebhookDeliveryStorage` return `bool`

`save()`, `markDelivered()` and `markFailed()` answer whether the write landed,
as `releaseClaim()` already did. Callers need no change; a worker should log a
`false` — it means the lease was taken over while it was delivering.

If you implement the interface, change the three return types and return
whether a row was written: `false` for a copy whose claim token is no longer
the current one, and for `mark*()` also when the delivery is not pending. Take
the updated storage package rather than patching: `rasuvaeff/webhooks-pdo`,
`rasuvaeff/yii3-webhooks-db`.

A `limit` below 1 now claims and lists nothing in every implementation.

### An event id is validated

`WebhookEvent` accepts 1 to 255 printable ASCII characters with no space at
either end and throws `InvalidArgumentException` for anything else. Hex ids,
UUIDs, ULIDs and ids like `order.created:42` are unaffected. An id with a line
break, a tab, a non-ASCII character or a space at an end was accepted before
and could not be delivered correctly.

### `WebhookRetryPolicy::exponential(cap:)` is `capSeconds:`

Rename the named argument. Positional calls are unaffected.

## From `rasuvaeff/yii3-webhooks` 3.0.0 to `rasuvaeff/webhooks`

The package was renamed; the code is the same.

1. Upgrade `rasuvaeff/yii3-webhooks` to 3.0.0 first if you are on an older version, and follow its own upgrade notes.
2. Replace the requirement: `composer remove rasuvaeff/yii3-webhooks`, then `composer require rasuvaeff/webhooks`. The new package conflicts with the old one, so every package that still requires `rasuvaeff/yii3-webhooks` has to move in the same update (`rasuvaeff/yii3-webhooks-db`, the outbox bridge).
3. Replace the namespace in application code, configuration and tests. There are no class aliases.

| Before | After |
|---|---|
| `Rasuvaeff\Yii3Webhooks\*` | `Rasuvaeff\Webhooks\*` |

Status values, stored data and the bytes of the signature are unchanged: no
data migration is needed, and receivers keep verifying what you send.

### Signing and verifying

| Before | After |
|---|---|
| `$signer->sign(payload:, secret:, timestamp:, eventId:)` returning `WebhookSignature` | `$signer->sign(event:, endpoint:, at:)` returning the request headers |
| `->withHeader('X-Webhook-Signature', $signature->toHeaderValue())`, `->withHeader('X-Webhook-Id', $event->getId())` | `foreach ($headers as $name => $value) { $request = $request->withHeader($name, $value); }` |
| `new WebhookVerifier(signer:, clock:, toleranceSeconds:)` | `new HmacSha256Verifier(clock:, toleranceSeconds:)` |
| `WebhookSignature::fromHeaderValue(...)` + `$verifier->verify(payload:, secret:, signature:, eventId:)` returning `bool` | `$verifier->verify(payload:, headers:, secrets:)` returning `?VerifiedWebhook` |
| `$endpoint->getSecret()` | `$endpoint->getSecrets()->current()` |
| `ReplayGuard::accept($request->getHeaderLine('X-Webhook-Id'))` | `ReplayGuard::accept($verified->eventId)` |

A receiver before and after:

```php
// before
$signature = WebhookSignature::fromHeaderValue($request->getHeaderLine('X-Webhook-Signature')); // threw on a malformed header
$valid = $verifier->verify(
    payload: (string) $request->getBody(),
    secret: $secret,
    signature: $signature,
    eventId: $request->getHeaderLine('X-Webhook-Id'),
);

// after
$verified = $verifier->verify(
    payload: (string) $request->getBody(),
    headers: $request->getHeaders(),
    secrets: new WebhookSecrets($secret),
);
// null = reject; nothing is thrown for a malformed request
```

`new WebhookEndpoint(url: ..., secret: 'whsec_...')` keeps working: the
`secret` argument accepts a string or `WebhookSecrets`.

If you implemented `WebhookSigner` yourself, return the headers your format
uses and write the matching `WebhookVerifier`.

### Dispatching

`WebhookDispatcher::dispatch()` takes the delivery as its third argument and no
longer creates one:

```php
// before
$delivery = $dispatcher->dispatch($event, $endpoint);

// after
$delivery = $dispatcher->dispatch($event, $endpoint, WebhookDelivery::create(event: $event, endpoint: $endpoint));
// a retry passes the delivery it claimed from the storage instead
```

In your dispatcher, drop the `WebhookDelivery::create()` call, record the
attempt on the delivery you were given, and take the headers from the signer.
`examples/HttpWebhookDispatcher.php` is the reference.

### Storage

`ClaimingDeliveryStorage` is merged into `WebhookDeliveryStorage`. Replace the
type, and remove `instanceof ClaimingDeliveryStorage` checks — every storage
claims now. A storage of your own has to implement `claimReady()` and
`releaseClaim()`.
