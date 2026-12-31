<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use GuzzleHttp\Psr7\HttpFactory;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\Webhooks\Examples\HttpWebhookDispatcher;
use Rasuvaeff\Webhooks\HmacSha256Signer;
use Rasuvaeff\Webhooks\InMemoryDeliveryStorage;
use Rasuvaeff\Webhooks\Tests\Support\Sim\FaultyDeliveryStorage;
use Rasuvaeff\Webhooks\Tests\Support\Sim\ReceiverClient;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookDispatcher;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookRetryPolicy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * The worker loop of the README with every call to the storage and every
 * POST failing in turn, and every pair of them. A storage failure kills the
 * worker; the next one starts after the lease. The receiver answers 503 to
 * the first POST of `d1`, so the retry branch runs too.
 */
#[Test]
#[Covers(InMemoryDeliveryStorage::class)]
#[Covers(WebhookRetryPolicy::class)]
final class WorkerProtocolFaultSweepTest
{
    private const int LEASE_SECONDS = 300;

    private const int ROUNDS = 8;

    public function everyDeliveryReachesTheReceiverAndIsSettled(): void
    {
        $report = (new FaultSweep(depth: 2))->run(function (Faults $faults): void {
            $clock = new SimClock();
            $memory = new InMemoryDeliveryStorage();
            $received = new EffectLedger();
            $rejected = false;

            foreach (['d1', 'd2'] as $id) {
                $memory->save(WebhookDelivery::create(
                    event: $this->event($id),
                    endpoint: $this->endpoint(),
                    createdAt: $clock->now(),
                    id: $id,
                ));
            }

            $client = new ReceiverClient(faults: $faults, received: $received, rejectsOnce: 'evt_d1');
            $dispatcher = new HttpWebhookDispatcher(
                httpClient: $client,
                requestFactory: new HttpFactory(),
                streamFactory: new HttpFactory(),
                signer: new HmacSha256Signer(),
                clock: $clock,
            );

            for ($round = 0; $round < self::ROUNDS; ++$round) {
                try {
                    $this->work(storage: new FaultyDeliveryStorage(inner: $memory, faults: $faults), clock: $clock, dispatcher: $dispatcher);
                } catch (\RuntimeException) {
                    // the worker died; the supervisor starts another one
                }

                $clock->advance(self::LEASE_SECONDS + 1);
            }

            foreach (['d1', 'd2'] as $id) {
                Assert::same($memory->getById($id)?->getStatus(), WebhookDeliveryStatus::Delivered);
                Assert::true($received->count('evt_' . $id) >= 1, 'a delivered webhook was received');
                Assert::true($received->count('evt_' . $id) <= 1 + \count($faults->fired()), 'a second copy needs a fault to explain it');
            }
        });

        Assert::same($report->operations, ['claimReady', 'post', 'save', 'releaseClaim', 'markDelivered']);
    }

    private function work(FaultyDeliveryStorage $storage, SimClock $clock, WebhookDispatcher $dispatcher): void
    {
        $policy = WebhookRetryPolicy::fixed(maxAttempts: 5, delaySeconds: 60);
        $now = $clock->now();

        foreach ($storage->claimReady(
            now: $now,
            readyThresholds: $policy->readyThresholds($now),
            maxAttempts: $policy->getMaxAttempts(),
            leaseSeconds: self::LEASE_SECONDS,
        ) as $claimed) {
            $delivery = $dispatcher->dispatch($this->event($claimed->getId()), $this->endpoint(), $claimed);

            if ($delivery->getStatus() === WebhookDeliveryStatus::Delivered) {
                $storage->markDelivered($delivery);
            } elseif (!$policy->shouldRetry($delivery)) {
                $storage->markFailed($delivery);
            } else {
                $storage->save($delivery);
                $storage->releaseClaim($delivery);
            }
        }
    }

    private function event(string $deliveryId): WebhookEvent
    {
        return WebhookEvent::create(type: 'evt', payload: '{}', id: 'evt_' . $deliveryId);
    }

    private function endpoint(): WebhookEndpoint
    {
        return new WebhookEndpoint(url: 'https://receiver.example.com/hook', secret: 'whsec_c2lt');
    }
}
