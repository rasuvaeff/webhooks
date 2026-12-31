<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests\Support\Sim;

use DateTimeImmutable;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStorage;

/**
 * Every call a worker makes to its storage is a fault point named after it.
 */
final readonly class FaultyDeliveryStorage implements WebhookDeliveryStorage
{
    public function __construct(
        private WebhookDeliveryStorage $inner,
        private Faults $faults,
    ) {}

    #[\Override]
    public function save(WebhookDelivery $delivery): bool
    {
        return $this->faults->around('save', fn(): bool => $this->inner->save($delivery));
    }

    #[\Override]
    public function findPending(int $limit = 100): array
    {
        return $this->inner->findPending($limit);
    }

    #[\Override]
    public function markDelivered(WebhookDelivery $delivery): bool
    {
        return $this->faults->around('markDelivered', fn(): bool => $this->inner->markDelivered($delivery));
    }

    #[\Override]
    public function markFailed(WebhookDelivery $delivery): bool
    {
        return $this->faults->around('markFailed', fn(): bool => $this->inner->markFailed($delivery));
    }

    #[\Override]
    public function claimReady(
        DateTimeImmutable $now,
        array $readyThresholds,
        int $maxAttempts,
        int $leaseSeconds = 300,
        int $limit = 100,
    ): array {
        return $this->faults->around(
            'claimReady',
            fn(): array => $this->inner->claimReady($now, $readyThresholds, $maxAttempts, $leaseSeconds, $limit),
        );
    }

    #[\Override]
    public function releaseClaim(WebhookDelivery $delivery): bool
    {
        return $this->faults->around('releaseClaim', fn(): bool => $this->inner->releaseClaim($delivery));
    }

    #[\Override]
    public function getById(string $id): ?WebhookDelivery
    {
        return $this->inner->getById($id);
    }
}
