# rasuvaeff/webhooks

[![Stable Version](https://poser.pugx.org/rasuvaeff/webhooks/v/stable)](https://packagist.org/packages/rasuvaeff/webhooks)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/webhooks/downloads)](https://packagist.org/packages/rasuvaeff/webhooks)
[![Build](https://github.com/rasuvaeff/webhooks/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/webhooks/actions)
[![Static analysis](https://github.com/rasuvaeff/webhooks/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/webhooks/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/webhooks/level.svg)](https://shepherd.dev/github/rasuvaeff/webhooks)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/webhooks/php)](https://packagist.org/packages/rasuvaeff/webhooks)
[![License](https://poser.pugx.org/rasuvaeff/webhooks/license)](https://packagist.org/packages/rasuvaeff/webhooks)
[Русская версия](README.ru.md)

Framework-agnostic HMAC-signed webhook infrastructure: outbound signing, inbound
verification, replay protection, and delivery retry policy. It signs the exact
payload bytes you send or receive; no hard HTTP client dependency — bring your
own dispatcher.

> Using an AI coding assistant? [llms.txt](llms.txt) has a compact API reference you can use.
> Projects using the [llm/skills](https://github.com/roxblnfk/skills) Composer plugin also get this package's agent skill synced into `.agents/skills/` automatically on install.

## Requirements

- PHP 8.3 – 8.6
- `psr/clock` ^1.0

## Installation

```bash
composer require rasuvaeff/webhooks
```

## Usage

### Signing an outbound webhook

```php
use Rasuvaeff\Webhooks\HmacSha256Signer;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;

$signer = new HmacSha256Signer();
$endpoint = new WebhookEndpoint(
    url: 'https://partner.example.com/webhook',
    secret: 'whsec_...',
);

$event = WebhookEvent::create(
    type: 'order.created',
    payload: json_encode(['orderId' => 42]),
);

$headers = $signer->sign(event: $event, endpoint: $endpoint, at: $clock->now());
// [
//     'X-Webhook-Id' => '<event id>',
//     'X-Webhook-Signature' => 't=1717228800,v1=<hmac hex>',
// ]

foreach ($headers as $name => $value) {
    $request = $request->withHeader($name, $value);
}
// the body is exactly $event->getPayload(): the signature covers those bytes
```

The signer owns the wire format — header names included — and a dispatcher
copies what it returns onto the request. Switching the format is replacing the
signer on one side and the verifier on the other; nothing else knows it. The
header names of `HmacSha256Signer` are constructor arguments
(`signatureHeader`, `idHeader`), with the defaults shown above.

A retry is signed anew, with the time of that attempt.

### Event ids

The event id travels to the receiver in `X-Webhook-Id` and is what they
deduplicate on. When a webhook mirrors a domain event that already has an
identifier, pass it — otherwise a republish of the same domain event arrives
under a new id and the receiver's retry handling is defeated:

```php
$event = WebhookEvent::create(
    type: 'order.created',
    payload: $json,
    id: $domainEvent->getId(),
);
```

Omitted, the id is 32 random hex characters.

An id is 1 to 255 printable ASCII characters with no space at either end;
anything else is an `InvalidArgumentException`. The id leaves in an HTTP
header, is part of what is signed and becomes the receiver's replay nonce: a
line break would end the header, and a space at an end is signed by the sender
and trimmed on the way, so such a delivery would never verify. A UUID, a ULID
or `order.created:42` all fit.

Unlike [rasuvaeff/outbox](https://github.com/rasuvaeff/outbox), this
package binds no id generator: `WebhookDispatcher` is an interface and the
application owns the object that would hold one. For a house-wide id scheme,
wrap the factory:

```php
final readonly class EventFactory
{
    public function __construct(private ClockInterface $clock) {}

    public function create(string $type, string $payload): WebhookEvent
    {
        return WebhookEvent::create(
            type: $type,
            payload: $payload,
            occurredAt: $this->clock->now(),
            id: Uuid::v7()->toRfc4122(), // symfony/uid or ramsey/uuid, your call
        );
    }
}
```

`WebhookDelivery::create()` takes `id` too, for applications that generate
delivery record ids themselves. The core does not limit it; the storage does —
`rasuvaeff/webhooks-pdo` and `rasuvaeff/yii3-webhooks-db` hold 32 characters.

### Verifying an inbound webhook

```php
use Rasuvaeff\Webhooks\HmacSha256Verifier;
use Rasuvaeff\Webhooks\WebhookSecrets;

$verifier = new HmacSha256Verifier(clock: $clock, toleranceSeconds: 300);

$verified = $verifier->verify(
    payload: (string) $request->getBody(),   // the raw body, not re-encoded JSON
    headers: $request->getHeaders(),         // PSR-7, or a plain name => value map
    secrets: new WebhookSecrets('whsec_...'),
);

if ($verified === null) {
    // 401: a header is missing, repeated or malformed, the timestamp is outside
    // the tolerance, or no signature matches
}

$verified->eventId;  // covered by the signature
$verified->signedAt; // DateTimeImmutable
```

The verifier finds its headers itself, matching names case-insensitively. A
header sent twice is rejected: two ids or two signature headers on one request
are not a choice the receiver should make for the sender. The reasons for a
refusal are deliberately not told apart — a receiver answers them all the same
way, and the difference helps only whoever is forging the request.

### Standard Webhooks

When the other side uses a [Standard Webhooks](https://www.standardwebhooks.com)
library — in any language — swap the pair. Nothing else changes: the
dispatcher, the storages and `ReplayGuard` do not know the format.

```php
use Rasuvaeff\Webhooks\StandardWebhooksSigner;
use Rasuvaeff\Webhooks\StandardWebhooksVerifier;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookSecrets;

$endpoint = new WebhookEndpoint(
    url: 'https://partner.example.com/webhook',
    secret: StandardWebhooksSigner::generateSecret(), // 'whsec_<base64>'; store it, share it with the receiver
);

$headers = (new StandardWebhooksSigner())->sign(event: $event, endpoint: $endpoint, at: $clock->now());
// [
//     'webhook-id' => '<event id>',
//     'webhook-timestamp' => '1614265330',
//     'webhook-signature' => 'v1,<hmac base64>',
// ]

$verified = (new StandardWebhooksVerifier(clock: $clock))->verify(
    payload: (string) $request->getBody(),
    headers: $request->getHeaders(),
    secrets: new WebhookSecrets('whsec_...'),
);
```

What differs from the package's own format:

- **The secret is base64**, optionally prefixed with `whsec_`, and the decoded
  bytes are the key — the way the reference libraries read it, so one secret
  string works on both sides. A secret that is not base64 is an
  `InvalidArgumentException`, from the signer and from the verifier alike: it
  is a configuration mistake, not a property of a request.
- **An event id must not contain `.`** The signed message is
  `id.timestamp.payload` with no length prefixes, so a dotted id makes one
  signature fit two different messages. The signer throws; the verifier returns
  `null`. `WebhookEvent::create()` without `id` gives 32 hex characters and is
  fine.
- **During a rotation** the header carries one `v1,<base64>` per secret,
  separated by spaces. Signatures of other versions (the asymmetric ones) are
  skipped; this package neither makes nor verifies them.
- **The header prefix is a constructor argument** of both classes:
  `headerPrefix: 'svix'` gives `svix-id`, `svix-timestamp`, `svix-signature`.

The tests check both classes against the test vector of the specification and
against `standard-webhooks/standard-webhooks` in both directions.

### Rotating a secret

An endpoint can hold several secrets at once — the current one first, then the
ones still accepted:

```php
use Rasuvaeff\Webhooks\WebhookSecrets;

// sender: sign with the new secret and the old one
$endpoint = new WebhookEndpoint(url: $url, secret: new WebhookSecrets('whsec_new', 'whsec_old'));
// X-Webhook-Signature: t=1717228800,v1=<made with whsec_new>,v1=<made with whsec_old>

// receiver: accept either
$verified = $verifier->verify($body, $headers, new WebhookSecrets('whsec_new', 'whsec_old'));
```

The sender puts one `v1` per secret into the header, and `HmacSha256Verifier`
compares every `v1` with every secret it was given, so each side can move to the
new secret in its own time:

1. the sender adds the new secret in front of the old one;
2. the receiver switches to the new secret (or accepts both);
3. the sender drops the old secret.

A receiver that reads a single `v1` and takes the last one verifies only
against the old secret during step 1 and
fails as soon as it switches. Rotate with such a receiver by changing both
sides at once.

### Replay protection

A verified webhook can still be a replay of a genuine one inside the tolerance
window. The event id is covered by the signature, so use it as the nonce:

```php
use Rasuvaeff\Webhooks\InMemoryNonceStorage;
use Rasuvaeff\Webhooks\ReplayGuard;

$guard = new ReplayGuard(new InMemoryNonceStorage());

if ($verified !== null) {
    $guard->accept($verified->eventId); // throws RuntimeException if already seen
    // process the webhook...
}
```

A nonce is needed for as long as its signature would still verify — the
verifier's tolerance, 300 seconds by default, in both directions. Prune the
nonce storage on a schedule, but never delete a nonce younger than **twice the
tolerance**: delete it sooner and the same request passes again. Decide on
`accept()` alone; checking `isReplayed()` first and accepting afterwards lets
two copies of one request through between the two calls.

### Tracking deliveries

```php
use Rasuvaeff\Webhooks\InMemoryDeliveryStorage;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookRetryPolicy;

$storage = new InMemoryDeliveryStorage();
$policy = WebhookRetryPolicy::fixed(maxAttempts: 3, delaySeconds: 60);
// or: WebhookRetryPolicy::exponential(maxAttempts: 5, baseSeconds: 10, capSeconds: 3600)

$delivery = WebhookDelivery::create(event: $event, endpoint: $endpoint);
$storage->save($delivery);

// After attempt:
$delivery = $delivery->withAttempt($clock->now(), error: 'Connection refused');
$storage->save($delivery);

if ($policy->isReadyForRetry($delivery, $clock->now())) {
    // retry...
}
```

### Delivering with more than one worker

`findPending()` hands the same deliveries to every worker that asks, and it knows nothing about backoff — so two workers deliver the same event twice, and a backlog of deliveries waiting out their backoff fills every batch while ready ones behind them starve. Workers take deliveries with `claimReady()` instead:

```php
$now = $clock->now();

$batch = $storage->claimReady(
    now: $now,
    readyThresholds: $policy->readyThresholds($now),
    maxAttempts: $policy->getMaxAttempts(),
    leaseSeconds: 300,
    limit: 100,
);

foreach ($batch as $claimed) {
    // $event and $endpoint: looked up by $claimed->getEventId() / getEndpointUrl()
    $delivery = $dispatcher->dispatch($event, $endpoint, $claimed);

    if ($delivery->getStatus() === WebhookDeliveryStatus::Delivered) {
        $landed = $storage->markDelivered($delivery);
    } elseif (!$policy->shouldRetry($delivery)) {
        $landed = $storage->markFailed($delivery);
    } else {
        $landed = $storage->save($delivery);   // the attempt and its error
        $storage->releaseClaim($delivery);     // claimable again once the backoff allows
    }

    if (!$landed) {
        // the lease was taken over while this worker was delivering: another
        // worker holds the delivery now, and the receiver may get it twice
        $logger->warning('Webhook delivery lease was lost', ['delivery' => $delivery->getId()]);
    }
}
```

Every write answers whether it landed. `false` means the storage dropped it:
the copy carries the token of a lease that is no longer the current one, or —
for `markDelivered()` / `markFailed()` — the delivery is no longer pending.
Nothing is wrong with the storage then; it is the signal that `leaseSeconds`
is too short for the slowest attempt.

A dispatcher may also return the delivery as `Failed` — for an answer that no
retry will change, such as `410 Gone`. The loop above handles it:
`shouldRetry()` is false for a delivery that is not pending, so it goes to
`markFailed()`.

`dispatch()` records the attempt on the delivery it was given — the claimed one — so a retry is a second attempt on the same record, not a second record. The claim token travels with it through `withAttempt()` and `withStatus()`.

`leaseSeconds` is how old a lease has to be before a claim may take it over. The storage keeps when a lease was taken, not when it ends, so it is the claiming worker's value that decides: give every worker of one queue the same one. It must outlive the slowest delivery attempt: a lease that expires while its worker is still delivering lets a second worker claim the same delivery, and the receiver gets it twice. That duplicate is all an overrun costs: each claimed copy carries its lease's token, and once another worker has claimed the delivery, the late worker's `save()`, `markDelivered()`, `markFailed()` and `releaseClaim()` are dropped — it can neither free the new holder's lease nor roll the attempt count back. Save before you release, and every claimed delivery must be marked or released, or it waits out the whole lease before anyone sees it again.

A `WebhookDelivery` carries the event's id, type and destination — not its payload, and no way to reach the endpoint's secret. That split is deliberate: payloads are large and secrets should not sit next to a table anyone queries for delivery status. It does mean a worker needs two lookups of its own, and both should be done per batch rather than per delivery:

- **the payloads**, from your own event store, by the list of `getEventId()` values;
- **the endpoints**, from wherever you keep registrations, by `getEndpointUrl()` — that is where the secrets and the extra headers come from.

`examples/delivery_tracking.php` retries objects still alive in memory, which a real worker cannot rely on; `examples/claiming_worker.php` shows the batch shape.

## API reference

### WebhookEvent

| Method | Description |
|---|---|
| `create(type, payload, occurredAt?, id?)` | Factory; `id` = the domain event's id, omitted → 32-char hex. 1–255 printable ASCII characters, no space at either end |
| `getId()` | The id passed in, or the generated 32-char hex |
| `getType()` | Event type string |
| `getPayload()` | Raw payload bytes to sign and deliver |
| `getOccurredAt()` | `DateTimeImmutable` |

### WebhookEndpoint

| Method | Description |
|---|---|
| `__construct(url, secret, headers?, allowPrivateNetwork?)` | http/https scheme, a host, no credentials in the URL. `secret` is a non-empty string or `WebhookSecrets` |
| `getUrl()` | Endpoint URL |
| `getSecrets()` | `WebhookSecrets` (not stored in delivery) |
| `getHeaders()` | Additional request headers |
| `allowsPrivateNetwork()` | Whether this endpoint may point inside the perimeter |

A URL whose host is a loopback, private, link-local or otherwise reserved IP literal (`127.0.0.1`, `10.0.0.5`, `169.254.169.254`, `[::1]`, `localhost`) is rejected — see [Security](#security). Pass `allowPrivateNetwork: true` for endpoints that are meant to stay inside the perimeter. Credentials in the URL (`https://user:pass@host/`) are rejected outright: they are a secret, and the delivery record stores the URL verbatim. Use `headers` for authentication.

The host is compared as a resolver sees it: a single trailing dot is the DNS root label, so `localhost.` and `127.0.0.1.` are rejected exactly like `localhost` and `127.0.0.1`, and `https://./hook` is rejected as a URL with no host. Public hosts written with a root label (`https://partner.example.com./hook`) are accepted, and `getUrl()` returns whatever was passed in — the normalisation is for the checks only, never for the stored URL.

### WebhookSecrets

The secrets an endpoint signs with: the current one first, then the ones still accepted during a rotation. Duplicates are dropped; `var_dump()` shows a count, not the values.

| Method | Description |
|---|---|
| `__construct(current, ...previous)` | Every secret must be non-empty |
| `current()` | The secret new signatures are made with |
| `all()` | Every secret, the current one first |

### WebhookSigner

Interface for outbound signature implementations. A signer signs the exact payload bytes and returns the request headers that carry the result.

| Method | Description |
|---|---|
| `sign(event, endpoint, at)` | Returns `array<header name, value>` |

### HmacSha256Signer

Signs `"{len(eventId)}.{eventId}.{timestamp}.{len(payload)}.{payload}"` with HMAC-SHA256 and returns `X-Webhook-Id: <event id>` and `X-Webhook-Signature: t=<unix time>,v1=<hex>`, with one `v1` per secret of the endpoint. `payload` is the exact HTTP body string, not a re-encoded JSON value.

The length prefixes are what makes the message canonical: `.` is legal inside an event id, so without them one signed string parses into several different (eventId, timestamp, payload) triples and an intercepted delivery can be re-framed around the same signature.

With one secret the header is `t=<unix time>,v1=<hex>` and nothing else; that form is frozen, and receivers already in the field (including those built on `rasuvaeff/yii3-webhooks` 2.x and 3.x) need no change.

| Method | Description |
|---|---|
| `__construct(signatureHeader?, idHeader?)` | Defaults: `X-Webhook-Signature`, `X-Webhook-Id`. A name that is not an HTTP field name, or the same name twice, is rejected |
| `sign(event, endpoint, at)` | Returns the two headers; `at` must be after the Unix epoch |

### WebhookVerifier

Interface for inbound verification — the receiving half of a `WebhookSigner`.

| Method | Description |
|---|---|
| `verify(payload, headers, secrets)` | Returns `?VerifiedWebhook`; `null` when the webhook must not be trusted |

### HmacSha256Verifier

Verifies the format `HmacSha256Signer` produces.

| Method | Description |
|---|---|
| `__construct(clock, toleranceSeconds?, signatureHeader?, idHeader?)` | Default tolerance: 300s, in both directions, inclusive |
| `verify(payload, headers, secrets)` | Compares every `v1` with every secret, using `hash_equals` |

### StandardWebhooksSigner

Signs `"{eventId}.{timestamp}.{payload}"` with HMAC-SHA256 and returns `webhook-id`, `webhook-timestamp` and `webhook-signature: v1,<base64>`, with one signature per secret of the endpoint, separated by spaces — the [Standard Webhooks](https://www.standardwebhooks.com) format.

| Method | Description |
|---|---|
| `__construct(headerPrefix?)` | Default: `webhook`. A prefix that is not an HTTP field name is rejected |
| `sign(event, endpoint, at)` | Returns the three headers. Throws `InvalidArgumentException` for an event id with `.`, a time not after the Unix epoch, or a secret that is not base64 |
| `generateSecret()` | Static. `whsec_` and 32 random bytes in base64 |

### StandardWebhooksVerifier

Verifies the Standard Webhooks format, whoever sent it.

| Method | Description |
|---|---|
| `__construct(clock, toleranceSeconds?, headerPrefix?)` | Default tolerance: 300s, in both directions, inclusive |
| `verify(payload, headers, secrets)` | Compares every `v1` signature with every secret, using `hash_equals`; returns `null` for an event id with `.`. Throws `InvalidArgumentException` for a secret that is not base64 |

### VerifiedWebhook

| Property | Description |
|---|---|
| `$eventId` | The signed event id — the nonce for `ReplayGuard` |
| `$signedAt` | `DateTimeImmutable`: the signed timestamp |

### WebhookRetryPolicy

| Method | Description |
|---|---|
| `fixed(maxAttempts?, delaySeconds?)` | Constant delay; default: 3 attempts, 60s |
| `exponential(maxAttempts?, baseSeconds?, capSeconds?, multiplier?)` | Doubling delay; default: 5 attempts, 10s base, 3600s cap |
| `getMaxAttempts()` | Attempts in all, the first one included |
| `nextDelaySeconds(attempts)` | Delay before next attempt; `attempts` = current attempt count |
| `shouldRetry(delivery)` | Returns `true` when status is Pending and attempts < maxAttempts |
| `isReadyForRetry(delivery, now)` | Returns `true` when delay has elapsed |
| `readyThresholds(now)` | The same rule as data a storage can query: attempt count => the latest `lastAttemptAt` that is ready now |

### WebhookDelivery

| Method | Description |
|---|---|
| `create(event, endpoint, createdAt?, id?)` | Factory; stores URL only (no secret). `id` omitted → 32-char hex; the bundled storages hold 32 characters |
| `getId()` | The id passed in, or the generated 32-char hex |
| `getEventId()` | Source event ID |
| `getEventType()` | Source event type |
| `getEndpointUrl()` | Endpoint URL |
| `getStatus()` | `WebhookDeliveryStatus` enum |
| `getCreatedAt()` | `DateTimeImmutable` creation time |
| `getAttempts()` | Attempt count |
| `getLastAttemptAt()` | `?DateTimeImmutable` |
| `getLastError()` | `?string` |
| `withAttempt(at, error?)` | Returns new instance with incremented attempts |
| `withStatus(status)` | Returns new instance with updated status |
| `getClaimToken()` | `?string` — the lease a claimed copy was handed out under; `null` for an unclaimed copy |
| `withClaimToken(token)` | For storage implementations: stamps (or strips, with `null`) the claim token |

### WebhookDeliveryStorage

Interface for persistence backends. Core ships `InMemoryDeliveryStorage` for tests; `rasuvaeff/webhooks-pdo` (plain PDO) and `rasuvaeff/yii3-webhooks-db` (Yii DB) are persistent ones, and `rasuvaeff/webhooks-testing` checks a storage against the contract.

| Method | Description |
|---|---|
| `save(delivery)` | Stores a new delivery, or updates the attempt state of one already stored — never its status. `false` when the copy's lease is no longer the current one and nothing was written |
| `findPending(limit)` | Returns pending deliveries, ready or not, claimed or not. For dashboards, not for workers |
| `claimReady(now, readyThresholds, maxAttempts, leaseSeconds?, limit?)` | Leases the deliveries that are ready for another attempt, skipping the ones still backing off. A `limit` below 1 claims nothing |
| `releaseClaim(delivery)` | Gives a lease back early; `true` when one was cleared |
| `markDelivered(delivery)` | Marks a delivery as delivered, if it is still pending; `true` when it did |
| `markFailed(delivery)` | Marks a delivery as failed, if it is still pending; `true` when it did |
| `getById(id)` | Loads a delivery by ID |

The status of a delivery that already exists is deliberately not written by `save()`: a worker holding a stale copy would otherwise put a finished delivery back into `Pending` and deliver the same webhook again. `markDelivered()` and `markFailed()` are the only methods that ever write a status — claiming is not one of them.

Ownership is a lease, not a status: a claimed delivery stays `Pending`, and a worker that dies never strands it — the lease simply expires. Exhausted deliveries (`attempts >= maxAttempts`) are handed out too, because only the caller can mark them `Failed`.

If you implement this interface, `claimReady()` writes the lease and nothing else. Moving the status to a "claimed"/"in-flight" value instead would put every claimed delivery outside the `Pending` that `markDelivered()`/`markFailed()` compare against, and their compare-and-set would silently stop recording outcomes.

Every claim is fenced. `claimReady()` returns copies stamped with the token of the lease it wrote (`withClaimToken()`), and `save()`, `markDelivered()`, `markFailed()` and `releaseClaim()` apply a copy carrying a token only while that token is the delivery's current lease; the stored delivery carries none. A copy without a token is not fenced. An expired lease nobody reclaimed still belongs to its worker.

### ReplayGuard

| Method | Description |
|---|---|
| `__construct(NonceStorage)` | Storage must atomically reject duplicate nonces |
| `isReplayed(nonce)` | Returns `bool` |
| `accept(nonce)` | Marks as seen; throws `RuntimeException` if duplicate |

### WebhookDeliveryStatus

Backed string enum with three cases:

| Case | Value |
|---|---|
| `Pending` | `'pending'` |
| `Delivered` | `'delivered'` |
| `Failed` | `'failed'` |

### WebhookDispatcher

Interface for HTTP transport implementations. The package ships no concrete dispatcher — bring your own (Guzzle, PSR-18, etc.); `examples/HttpWebhookDispatcher.php` is one over any PSR-18 client.

| Method | Description |
|---|---|
| `dispatch(event, endpoint, delivery)` | Makes one attempt and returns `delivery` with it recorded — `Delivered` on success. Writes nothing to a storage |

The delivery is the caller's: `WebhookDelivery::create()` for a first attempt, the claimed copy for a retry.

### NonceStorage

Interface for replay-protection storage backends. Implementations must reject duplicate nonces atomically.

| Method | Description |
|---|---|
| `has(nonce)` | Returns `true` if nonce was already seen |
| `add(nonce)` | Stores nonce; returns `false` if duplicate |

### InMemoryNonceStorage

Test-only `NonceStorage` implementation. Not safe for production use.

| Method | Description |
|---|---|
| `has(nonce)` | Returns `bool` |
| `add(nonce)` | Returns `false` on duplicate |
| `clear()` | Removes all stored nonces |

### InMemoryDeliveryStorage

Test-only `WebhookDeliveryStorage` implementation, with the same claim and fencing contract as a database backend. Implements `IteratorAggregate` and `Countable` for easy inspection.

| Method | Description |
|---|---|
| `save(delivery)` | Stores a delivery record; keeps the stored status of one already there |
| `findPending(limit)` | Returns pending deliveries |
| `claimReady(now, readyThresholds, maxAttempts, leaseSeconds?, limit?)` | Leases ready deliveries — same contract as the database backends |
| `releaseClaim(delivery)` | Gives a lease back early |
| `markDelivered(delivery)` | Sets status to `Delivered`, if the stored delivery is still pending |
| `markFailed(delivery)` | Sets status to `Failed`, if the stored delivery is still pending |
| `getById(id)` | Loads a delivery by ID |
| `clear()` | Removes all records and leases |

## Security

- Signature comparison uses `hash_equals()` — safe against timing attacks.
- The canonical message is length-prefixed, so it parses into exactly one
  (eventId, timestamp, payload) triple. A custom `WebhookSigner` must keep that
  property: concatenating variable-length components with a separator that can
  occur inside them lets an intercepted delivery be re-framed around the same
  signature, with a different payload and a different replay-guard nonce.
- The Standard Webhooks message has no length prefixes. `StandardWebhooksSigner` and `StandardWebhooksVerifier` restore the one-triple property by refusing an event id that contains `.`.
- `WebhookDelivery` stores only the endpoint URL, never the secret. Credentials
  in the URL are rejected for that reason — the URL is stored verbatim on every
  delivery row; use `headers` for authentication.
- **The endpoint URL is itself sensitive — it is not safe to log as-is.** A
  query string is accepted (`https://host/hook?token=…` is how a receiver with
  no other channel identifies itself) and stored verbatim, so a delivery record
  can carry the receiver's credential in plain sight. Redact query and fragment
  before the URL reaches a log, a metric label, an error report or a support
  screen:

  ```php
  $parts = parse_url($delivery->getEndpointUrl());
  $safe = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');
  ```
- All secret parameters are marked `#[\SensitiveParameter]` — they do not appear in stack traces — and `WebhookSecrets` hides its values from `var_dump()`.
- A request that carries the id header or the signature header twice is rejected, and so is a signature header with two timestamps.
- Always validate timestamps (tolerance) to prevent replay of old signatures.
- Use `ReplayGuard` with a persistent `NonceStorage` in production; storage
  implementations must reject duplicates atomically.

### SSRF: the endpoint URL is untrusted input

Wherever users register their own webhook endpoints, the destination URL is
attacker-controlled and your delivery worker runs inside the trusted network.
`WebhookEndpoint` therefore rejects credentials in the URL and hosts that are
loopback, private, link-local or otherwise reserved IP literals — including
`169.254.169.254`, the cloud metadata address. `allowPrivateNetwork: true` opts
a single endpoint back in.

That check alone is not an anti-SSRF policy, and the constructor deliberately
does not resolve host names. The dispatcher owns the rest:

- **Resolve and filter at delivery time.** A name that resolves into a private
  range is an SSRF target whatever the URL looks like, and DNS can change
  between registration and delivery.
- **Pin the connection to what you checked.** Resolving, checking and then
  letting the HTTP client resolve again is the DNS-rebinding window: the second
  answer can be an internal address.
- **Refuse redirects, or re-check every hop.** A URL that passed every check can
  redirect into the internal network. Guzzle follows up to 5 redirects by
  default.
- **Set timeouts.** Guzzle's default `timeout` is `0` — a receiver that accepts
  the connection and never answers parks the worker forever.
- **Do not hand response bodies back to the registrant.** `lastError` is returned
  by delivery-status APIs; an internal response echoed there is the payoff of
  the attack.

[`rasuvaeff/pinned-http-client`](https://github.com/rasuvaeff/pinned-http-client)
is a PSR-18 client that does the first three: it resolves the host at delivery
time, checks **every** address (private, loopback, link-local including the
metadata address, CGNAT, reserved, multicast; an IPv4-in-IPv6 address is judged
as the embedded IPv4), pins the connection to the checked addresses and never
follows redirects. A refusal is a `RequestRefused` (a PSR-18
`RequestExceptionInterface`), which a dispatcher records as a failed attempt:

```php
use Rasuvaeff\PinnedHttpClient\PinnedClient;

$dispatcher = new HttpWebhookDispatcher(
    httpClient: new PinnedClient(timeoutSeconds: 5.0, connectTimeoutSeconds: 3.0),
    // request/stream factories, signer, clock
);
```

The timeouts above are the last bullet's answer. The recording is the
dispatcher's part: the example [`HttpWebhookDispatcher`](examples/HttpWebhookDispatcher.php)
writes only fixed text to `lastError` (the status code, or "request not sent"),
never the response body, the exception message or the resolved address. See
[examples/dispatcher.php](examples/dispatcher.php) for the wiring; it runs
without network and shows a delivery to a private host refused as a failed
attempt.

## Examples

See [examples/](examples/) for complete usage examples.

## Development

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
