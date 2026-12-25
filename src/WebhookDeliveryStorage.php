<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use DateTimeImmutable;

/**
 * Where deliveries are kept, and how exactly one worker gets each of them.
 *
 * {@see self::findPending()} is a plain read: two workers polling it get the
 * same deliveries and both POST them. Workers take deliveries with
 * {@see self::claimReady()} instead — taking ownership of a row is something
 * only the backend can do atomically.
 *
 * Ownership is a lease, not a status: a claimed delivery stays `Pending` and
 * becomes claimable again once its lease expires, so a worker killed mid-flight
 * never strands a delivery in a state nothing recovers from.
 *
 * A lease that expires under a worker still delivering lets a second worker
 * claim the delivery, and the receiver gets it twice — that much is the price
 * of a lease. The late worker must not do more damage than that, so every
 * claim is fenced: each copy {@see self::claimReady()} hands out carries the
 * token of its lease ({@see WebhookDelivery::getClaimToken()}), and
 * {@see self::save()}, {@see self::markDelivered()}, {@see self::markFailed()}
 * and {@see self::releaseClaim()} apply a claimed copy only while that token is
 * still the delivery's current lease. Once another worker has claimed it, or it
 * was finished or released, the write is dropped: a stale release cannot free
 * the new holder's lease, and a stale copy cannot roll the attempt count back.
 * A copy without a token — created, read with {@see self::findPending()} or
 * {@see self::getById()} — is not fenced. An expired lease nobody has reclaimed
 * still belongs to its worker: an overrun alone does not cost the late worker
 * its write.
 *
 * @api
 */
interface WebhookDeliveryStorage
{
    /**
     * Stores a new delivery, or updates the attempt state of one already stored.
     *
     * The status of a delivery that already exists is *not* written: it is
     * changed by {@see self::markDelivered()} and {@see self::markFailed()},
     * and by nothing else. An unconditional write would let a stale copy held by
     * a worker that lost the race put a finished delivery back into `Pending` —
     * and deliver the same webhook twice.
     *
     * {@see self::claimReady()} is not an exception to that
     * rule and an implementation must not make it one: a claim writes a lease,
     * the delivery it hands out stays `Pending`, and the two terminal methods
     * above remain the only writers of the status. A backend that flipped the
     * status while claiming would put every claimed delivery outside the
     * `WHERE status = pending` those methods compare against, and their
     * compare-and-set would silently stop recording outcomes.
     *
     * A copy carrying a claim token ({@see WebhookDelivery::getClaimToken()})
     * is written only while that token is the delivery's current lease — see
     * the interface description. The token itself is never stored as part of
     * the delivery.
     *
     * @return bool true when the delivery was written; false when the copy
     *              carries a token that is no longer the delivery's current
     *              lease, and nothing was changed. A copy without a token is
     *              always written. The answer is about the lease, not about
     *              the row: the same copy saved twice changes nothing the
     *              second time and still landed — a backend must not answer
     *              from a count of changed rows, which MySQL reports as zero
     */
    public function save(WebhookDelivery $delivery): bool;

    /**
     * The oldest pending deliveries, regardless of whether their backoff has
     * elapsed and regardless of whether another worker is already delivering
     * them.
     *
     * A read for dashboards and diagnostics, not a worker's fetch: every worker
     * polling this method gets the same batch and POSTs all of it, so the
     * receiver sees each webhook once per worker. Workers use
     * {@see self::claimReady()}.
     *
     * @param int $limit maximum number of deliveries to list; below 1 lists
     *        nothing
     *
     * @return list<WebhookDelivery>
     */
    public function findPending(int $limit = 100): array;

    /**
     * Marks the delivery as delivered, if it is still pending — and, for a
     * copy carrying a claim token, if that token is still the delivery's
     * current lease.
     *
     * The attempt state (attempts, last attempt, last error) of the passed
     * delivery is persisted along with the status.
     *
     * @return bool true when the delivery became delivered; false when it is
     *              unknown, no longer pending, or held under another lease,
     *              and nothing was changed. A false after a successful
     *              request means the receiver may see this webhook twice:
     *              another worker took the delivery over
     */
    public function markDelivered(WebhookDelivery $delivery): bool;

    /**
     * Marks the delivery as failed, if it is still pending — and, for a
     * copy carrying a claim token, if that token is still the delivery's
     * current lease.
     *
     * The attempt state (attempts, last attempt, last error) of the passed
     * delivery is persisted along with the status.
     *
     * @return bool true when the delivery became failed; false when it is
     *              unknown, no longer pending, or held under another lease,
     *              and nothing was changed
     */
    public function markFailed(WebhookDelivery $delivery): bool;

    /**
     * Atomically leases up to $limit pending deliveries that are ready for
     * another attempt, and returns them.
     *
     * The claim owns the lease and only the lease. It must leave the status
     * alone: a claimed delivery is still `Pending`, and
     * {@see self::markDelivered()} /
     * {@see self::markFailed()} stay the only methods that
     * ever write one. An implementation that moved the status into a
     * "claimed"/"in-flight" value would take every claimed delivery out of the
     * `Pending` those two compare against, and every outcome after a claim
     * would be dropped as a no-op.
     *
     * A delivery qualifies when its lease is free — never claimed, or claimed
     * longer than $leaseSeconds ago — and any of the following holds:
     *
     * - it has never been attempted (`getLastAttemptAt() === null`);
     * - its last attempt is at or before the threshold for its attempt count;
     * - it has already spent $maxAttempts attempts.
     *
     * The last clause is not an optimisation and must not be dropped. A
     * delivery out of attempts can only ever be marked `Failed`, and the caller
     * can only mark what it was given. Filter it out and nothing terminates it:
     * it stays `Pending` forever, invisible to an alert watching `Failed`.
     *
     * $readyThresholds comes from {@see WebhookRetryPolicy::readyThresholds()}
     * — an implementation must not derive the delays itself, the backoff is the
     * core's business. The threshold of the highest key applies to every larger
     * attempt count as well: the delay stops growing once it reaches the cap.
     *
     * Every returned delivery carries the token of the lease just written
     * ({@see WebhookDelivery::withClaimToken()}); one token per call is enough,
     * as long as no two calls share one. The stored delivery itself carries
     * none.
     *
     * Every returned delivery must be moved on by the caller — with
     * {@see self::markDelivered()},
     * {@see self::markFailed()}, or {@see self::releaseClaim()}
     * — or it waits out the whole lease before anyone sees it again.
     *
     * @param array<int, DateTimeImmutable> $readyThresholds attempt count => the
     *        latest `lastAttemptAt` that is ready at $now
     * @param positive-int $maxAttempts attempts after which a delivery is exhausted
     * @param positive-int $leaseSeconds how old a lease has to be before this
     *        call may take it over. The storage keeps when a lease was taken,
     *        not when it ends: it is the claiming worker's value that decides,
     *        so a worker asking for 10 takes over a lease another worker took
     *        expecting 600. Give every worker of one queue the same value, and
     *        make it outlive the slowest delivery attempt, or two workers get
     *        the same delivery
     * @param int $limit maximum number of deliveries to claim; below 1 claims
     *        nothing
     *
     * @return list<WebhookDelivery>
     */
    public function claimReady(
        DateTimeImmutable $now,
        array $readyThresholds,
        int $maxAttempts,
        int $leaseSeconds = 300,
        int $limit = 100,
    ): array;

    /**
     * Gives a lease back before it expires, so the delivery is claimable again
     * as soon as its backoff allows instead of after the full lease.
     *
     * Call it for a delivery this worker has claimed and is not terminating,
     * after saving its attempt — the release ends the lease, and a later write
     * of the same claimed copy is dropped. Returns true when a lease was
     * actually cleared — false means the delivery is unknown, no longer
     * pending, not leased at all, or leased under another token than the one
     * the passed copy carries.
     */
    public function releaseClaim(WebhookDelivery $delivery): bool;

    public function getById(string $id): ?WebhookDelivery;
}
