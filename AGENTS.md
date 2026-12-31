# AGENTS.md — webhooks

Guidance for AI agents working on this package. Read before changing code.

## What this is

`rasuvaeff/webhooks` provides Framework-agnostic HMAC-signed webhook infrastructure:
outbound signing, inbound verification, replay protection, and retry policy.
Namespace: `Rasuvaeff\Webhooks`.

Public API:
- `WebhookEvent` — immutable event value object (id, type, payload, occurredAt)
- `WebhookEndpoint` — target URL + secrets + optional headers
- `WebhookSecrets` — the current secret and the ones still accepted during a rotation
- `WebhookSigner` — signing interface: `sign(event, endpoint, at)` returns request headers
- `HmacSha256Signer` — HMAC-SHA256 implementation; signs the length-prefixed
  canonical message (see Invariants)
- `WebhookVerifier` — verification interface: `verify(payload, headers, secrets)` returns `?VerifiedWebhook`
- `HmacSha256Verifier` — verifies what `HmacSha256Signer` produces: timestamp tolerance + every `v1` against every secret
- `VerifiedWebhook` — the signed event id and time
- `HmacSignatureHeader` — `@internal`: the `t=…,v1=…` header and the canonical HMAC
- `StandardWebhooksSigner`, `StandardWebhooksVerifier` — the Standard Webhooks
  format: `webhook-id`, `webhook-timestamp`, `webhook-signature: v1,<base64>`
- `StandardWebhooksFormat` — `@internal`: header names, key of a secret, the
  signed message of that format
- `WebhookDelivery` — delivery attempt record (no secret stored; the endpoint
  URL it does store is still sensitive — see Invariants)
- `WebhookDeliveryStatus` — enum: `Pending`, `Delivered`, `Failed`
- `WebhookDeliveryStorage` — storage interface, lease-based claiming included
- `InMemoryDeliveryStorage` — test implementation
- `WebhookRetryPolicy` — retry logic (maxAttempts, delaySeconds)
- `WebhookDispatcher` — dispatcher interface: one attempt on a delivery the caller owns
- `NonceStorage` — nonce storage interface
- `InMemoryNonceStorage` — test implementation
- `ReplayGuard` — checks and marks nonces, throws on duplicate

HTTP client is NOT a dependency. `WebhookDispatcher` implementations live in
adapter packages.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Secrets must not leak.** `WebhookDelivery` stores only `endpointUrl`, never
   the secret. Use `#[\SensitiveParameter]` on all secret parameters.
4. **Preserve the public contract.** Update README + tests with any API change.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`composer.lock` is gitignored (library).
`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- **Event id belongs to the domain, not to this package.** It leaves in
  `X-Webhook-Id` and is the receiver's deduplication key, so
  `WebhookEvent::create(id: ...)` should carry the domain event's identifier;
  omitted, it falls back to 32 random hex characters. There is deliberately no
  id-generator interface (unlike `outbox`): `WebhookDispatcher` is an
  interface, so no object in this package could hold one — the application owns
  id policy and the README shows the wrapper-factory recipe.
- **The core does not limit a delivery id; a storage does** — `webhooks-pdo`
  and `yii3-webhooks-db` hold 32 characters. Nothing derives meaning from the
  id's shape (the storage uses it only as an equality condition), so
  `create(id: ...)` is pure convenience. Do not move that limit into the core:
  it is a column width, not a property of a delivery.
- **An event id is validated, because of where it goes** (1.0): 1–255
  printable ASCII characters, a space only inside. It is a header value, part
  of the signed message and the receiver's nonce. A line break would end the
  header; a space at an end is signed by the sender and trimmed in transit, so
  the receiver computes another MAC and the delivery never verifies — with no
  error on the sender's side. Loosening the rule brings that silent failure
  back.
- **Every write of `WebhookDeliveryStorage` answers `bool`** (1.0): `save()`,
  `markDelivered()`, `markFailed()` and `releaseClaim()` say whether the write
  landed. They always dropped a stale write silently; the answer is how a
  worker learns its lease was taken over. `save()` of a copy without a token
  is always `true`. Do not turn a `false` into an exception: it is the
  expected outcome of a lease overrun, not a storage failure. The answer of
  `save()` is about the lease, not about the row: the same copy saved twice
  changes nothing and still landed. `webhooks-testing` checks exactly that,
  because MySQL counts changed rows and both database storages had to add a
  lease lookup for it.
- **`leaseSeconds` is a staleness threshold of the claimer, not a duration of
  the holder.** A storage records when a lease was taken, so the worker that
  claims decides how old is old enough. The interface says so; do not document
  it again as "how long the claim holds".
- Canonical message for signing:
  `"{strlen(eventId)}.{eventId}.{timestamp}.{strlen(payload)}.{payload}"`, where
  `eventId` is sent as the `X-Webhook-Id` header and `payload` is the exact raw
  body string. Do not re-encode JSON before verification. **The length prefixes
  are load-bearing**: `.` is legal inside an event id, so without them one signed
  string parses into several (eventId, timestamp, payload) triples and an
  intercepted delivery can be re-framed around the same signature with a payload
  of the attacker's choosing (and a different replay-guard nonce). Any change to
  the canonical message breaks every deployed receiver — treat it as such.
- **Storage contract.** `save()` must never write the status of a delivery that
  already exists (a stale copy would resurrect a finished delivery);
  `markDelivered()`/`markFailed()` are the only writers of a status. A claim is
  not one of them: `claimReady()` writes a lease while the delivery stays
  `Pending`, and a backend that flipped the status while claiming would put
  every claimed delivery outside the `Pending` the two terminal methods compare
  against. Workers take deliveries with `claimReady()` — `findPending()` is a
  read for dashboards, because every worker gets the same batch.
  `claimReady()` must also hand out deliveries with
  `attempts >= maxAttempts` — nothing else can terminate them.
  `markDelivered()`/`markFailed()` are a compare-and-set on `Pending`: the loser
  of a race must not overwrite the winner's outcome. **Claims are fenced (3.0,
  #38):** `claimReady()` stamps each copy with its lease token, and `save()`,
  `mark*()`, `releaseClaim()` drop a token-carrying copy whose token is no
  longer the stored one — otherwise a worker whose lease overran frees the new
  holder's lease and rolls `attempts` back. Token-less copies stay unfenced;
  an expired but unreclaimed lease still accepts its worker. The token is never
  stored with the delivery. `WorkerPoolSimulationTest`
  (rasuvaeff/property-testing-sim) runs past the lease assumption and is the
  guard: raise its `runs`/`maxLength` locally (20000 × 80) after touching the
  claim path. `InMemoryDeliveryStorage`
  obeys the same rule, so a consumer debugged against it behaves the same in
  production.
- **`WebhookEndpoint` treats the URL as attacker-controlled**: http/https only,
  a host that is a host name or IP literal, no credentials, and no loopback /
  private / link-local / reserved IP literal unless `allowPrivateNetwork: true`.
  A single trailing dot is the DNS root label and is stripped before every host
  check — `localhost.` and `127.0.0.1.` are the same names as `localhost` and
  `127.0.0.1` to a resolver, and used to walk straight past the loopback check;
  the normalisation touches the comparison only, never the stored URL. It
  deliberately does not resolve host names — resolving guards, redirect policy
  and timeouts belong to the dispatcher (README Security section).
- **The endpoint URL is sensitive, and a `WebhookDelivery` is not safe to log
  as-is.** Credentials are rejected but a query string is accepted and stored
  verbatim, so `https://host/hook?token=…` is a receiver credential sitting in
  the delivery row. Anything logging a delivery must redact query and fragment;
  never re-add the "safe to log" phrasing that used to be here.
- Signature header format: `t={timestamp},v1={hmac_hex}`, with one more
  `,v1={hmac_hex}` per additional secret (current secret first).
- **The signer owns the wire format; nothing else may know it.** `sign()`
  returns the request headers, `verify()` takes the request headers. Do not add
  a method that exposes a "signature value" or a header name to the dispatcher:
  that is exactly what made a second format (Standard Webhooks) a breaking
  change in `yii3-webhooks`. A new format is a new `WebhookSigner` +
  `WebhookVerifier` pair and must not touch the existing ones.
- **`HmacSha256Signer` output with one secret is frozen.** Receivers in the
  field verify it. `HmacSha256SignerTest::theWireFormatIsTheOneReceiversAlreadyVerify`
  pins a vector taken from `yii3-webhooks` 3.0.0; a change that needs that test
  edited is a wire break, whatever roave says.
- **A verifier never throws on a bad request and does not say why it refused.**
  Missing, repeated or malformed headers, a timestamp out of tolerance and a
  wrong signature all return `null`. A repeated id or signature header is
  refused rather than "first one wins".
- **Standard Webhooks: no dot in the event id, base64 secrets.** The message
  `id.timestamp.payload` has no length prefixes, so `StandardWebhooksSigner`
  throws on an id with `.` and `StandardWebhooksVerifier` returns `null` — do
  not relax either: `order.1` at time 2 and `order` at time 1 with a payload
  starting `2.` are the same signed bytes. A secret is base64 with an optional
  `whsec_` prefix, read the way the reference libraries read it; a secret that
  is not base64 throws from both classes, the verifier included — that is a
  configuration error and the one case a verifier throws, before it looks at
  the request. `StandardWebhooksSignerTest::theSpecificationVectorIsReproduced`
  pins the specification's vector and `StandardWebhooksInteropTest` runs both
  directions against `standard-webhooks/standard-webhooks` (a dev dependency
  for that reason; it reads the system clock, so those tests sign at `time()`).
  Asymmetric signatures (`v1a`) are skipped, not verified.
- **`dispatch()` must not create the delivery.** It records an attempt on the
  one it is given; creating one inside made every retry a second record.
- Signature comparison MUST use `hash_equals()` — never `===`.
- `NonceStorage::add()` must be atomic and return false on duplicate nonce;
  `ReplayGuard::accept()` throws `RuntimeException` when storage rejects it.
- `WebhookDelivery::withAttempt(DateTimeImmutable, ?string)` increments attempts and
  sets `lastAttemptAt`; `lastError` is cleared when null is passed.
- `WebhookRetryPolicy::isReadyForRetry()` takes `DateTimeImmutable $now` — caller provides clock.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types, `#[\SensitiveParameter]` on secrets.

- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.

## When you finish

- Update `README.md` (and `examples/` if usage changed); update `CHANGELOG.md`
  when releasing.
- Re-run `composer build`; if the change affects the public API or release
  process, also run `make release-check`. Paste the output.
