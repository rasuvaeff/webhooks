<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use ArrayIterator;
use Countable;
use DateTimeImmutable;
use IteratorAggregate;
use Traversable;

/**
 * @api
 *
 * @implements IteratorAggregate<string, WebhookDelivery>
 */
final class InMemoryDeliveryStorage implements WebhookDeliveryStorage, IteratorAggregate, Countable
{
    /** @var array<string, WebhookDelivery> */
    private array $deliveries = [];

    /**
     * Leases, by delivery id — the in-memory equivalent of the `claimed_at` and
     * `claimed_by` columns a database backend keeps.
     *
     * @var array<string, array{at: DateTimeImmutable, token: non-empty-string}>
     */
    private array $claims = [];

    private int $claimBatches = 0;

    #[\Override]
    public function save(WebhookDelivery $delivery): bool
    {
        if (!$this->mayWrite($delivery)) {
            return false;
        }

        $existing = $this->deliveries[$delivery->getId()] ?? null;
        $delivery = $delivery->withClaimToken(null);

        // the status of a delivery already stored belongs to mark*/claim, not
        // to whoever holds a copy of it: an unconditional write lets a worker
        // that lost the race resurrect a finished delivery
        $this->deliveries[$delivery->getId()] = $existing instanceof WebhookDelivery
            ? $delivery->withStatus($existing->getStatus())
            : $delivery;

        return true;
    }

    #[\Override]
    public function findPending(
        int $limit = 100,
    ): array {
        $pending = array_filter(
            $this->deliveries,
            static fn(WebhookDelivery $d): bool => $d->getStatus() === WebhookDeliveryStatus::Pending,
        );

        usort($pending, $this->compareQueueOrder(...));

        return array_slice($pending, 0, max(0, $limit));
    }

    #[\Override]
    public function claimReady(
        DateTimeImmutable $now,
        array $readyThresholds,
        int $maxAttempts,
        int $leaseSeconds = 300,
        int $limit = 100,
    ): array {
        $leaseExpiry = $now->modify('-' . $leaseSeconds . ' seconds');

        $claimable = array_filter(
            $this->deliveries,
            fn(WebhookDelivery $d): bool => $d->getStatus() === WebhookDeliveryStatus::Pending
                && $this->isLeaseFree(id: $d->getId(), leaseExpiry: $leaseExpiry)
                && $this->isReady(delivery: $d, readyThresholds: $readyThresholds, maxAttempts: $maxAttempts),
        );

        usort($claimable, $this->compareQueueOrder(...));

        $claimed = [];
        // one token per call, as a database backend writes one per UPDATE;
        // a counter keeps runs against this storage reproducible
        $token = 'claim-' . ++$this->claimBatches;

        foreach (array_slice($claimable, 0, max(0, $limit)) as $delivery) {
            $this->claims[$delivery->getId()] = ['at' => $now, 'token' => $token];
            $claimed[] = $delivery->withClaimToken($token);
        }

        return $claimed;
    }

    #[\Override]
    public function releaseClaim(WebhookDelivery $delivery): bool
    {
        $id = $delivery->getId();
        $stored = $this->deliveries[$id] ?? null;

        if (!$stored instanceof WebhookDelivery
            || $stored->getStatus() !== WebhookDeliveryStatus::Pending
            || !isset($this->claims[$id])
            || !$this->mayWrite($delivery)
        ) {
            return false;
        }

        unset($this->claims[$id]);

        return true;
    }

    #[\Override]
    public function markDelivered(WebhookDelivery $delivery): bool
    {
        return $this->markTerminal(delivery: $delivery, status: WebhookDeliveryStatus::Delivered);
    }

    #[\Override]
    public function markFailed(WebhookDelivery $delivery): bool
    {
        return $this->markTerminal(delivery: $delivery, status: WebhookDeliveryStatus::Failed);
    }

    #[\Override]
    public function getById(string $id): ?WebhookDelivery
    {
        return $this->deliveries[$id] ?? null;
    }

    #[\Override]
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->deliveries);
    }

    #[\Override]
    public function count(): int
    {
        return count($this->deliveries);
    }

    public function clear(): void
    {
        $this->deliveries = [];
        $this->claims = [];
        $this->claimBatches = 0;
    }

    /**
     * The terminal transition is a compare-and-set on `Pending`, the same one a
     * database backend writes as `UPDATE … WHERE id = ? AND status = 'pending'`.
     * The loser of a race must not overwrite the winner's outcome, and a test
     * suite that lets it here would pass on this storage and fail in production.
     */
    private function markTerminal(WebhookDelivery $delivery, WebhookDeliveryStatus $status): bool
    {
        $id = $delivery->getId();
        $stored = $this->deliveries[$id] ?? null;

        if (!$stored instanceof WebhookDelivery
            || $stored->getStatus() !== WebhookDeliveryStatus::Pending
            || !$this->mayWrite($delivery)
        ) {
            return false;
        }

        $this->deliveries[$id] = $delivery->withStatus($status)->withClaimToken(null);
        unset($this->claims[$id]);

        return true;
    }

    private function isLeaseFree(string $id, DateTimeImmutable $leaseExpiry): bool
    {
        $claim = $this->claims[$id] ?? null;

        return $claim === null || $claim['at'] <= $leaseExpiry;
    }

    /**
     * A claimed copy writes only while its lease is the delivery's current one:
     * once another worker has claimed the delivery, or it was finished or
     * released, the copy is stale and the write is dropped. An unclaimed copy
     * is not fenced.
     */
    private function mayWrite(WebhookDelivery $delivery): bool
    {
        $token = $delivery->getClaimToken();

        return $token === null || ($this->claims[$delivery->getId()]['token'] ?? null) === $token;
    }

    /**
     * The same predicate a database backend expresses as SQL — see
     * {@see WebhookDeliveryStorage::claimReady()} for why an exhausted
     * delivery counts as ready.
     *
     * @param array<int, DateTimeImmutable> $readyThresholds ascending by key
     */
    private function isReady(WebhookDelivery $delivery, array $readyThresholds, int $maxAttempts): bool
    {
        $attempts = $delivery->getAttempts();

        if ($attempts >= $maxAttempts || $attempts < 1) {
            return true;
        }

        $lastAttemptAt = $delivery->getLastAttemptAt();

        if (!$lastAttemptAt instanceof DateTimeImmutable) {
            return true;
        }

        $applicable = null;

        // the highest key at or below this attempt count wins: the map ends
        // where the delay stopped growing
        foreach ($readyThresholds as $count => $threshold) {
            if ($count <= $attempts) {
                $applicable = $threshold;
            }
        }

        return !$applicable instanceof DateTimeImmutable || $lastAttemptAt <= $applicable;
    }

    private function compareQueueOrder(WebhookDelivery $a, WebhookDelivery $b): int
    {
        $cmp = $a->getCreatedAt() <=> $b->getCreatedAt();

        return $cmp !== 0 ? $cmp : ($a->getId() <=> $b->getId());
    }
}
