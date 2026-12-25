<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\Target;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookRetryPolicy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(WebhookRetryPolicy::class)]
final class WebhookRetryPolicyTest
{
    private WebhookRetryPolicy $fixture;
    private WebhookEvent $event;
    private WebhookEndpoint $endpoint;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->fixture = WebhookRetryPolicy::fixed(maxAttempts: 3, delaySeconds: 60);
        $this->event = WebhookEvent::create(type: 'test', payload: '{}');
        $this->endpoint = new WebhookEndpoint(url: 'https://example.com', secret: 'secret');
    }

    private function delivery(int $attempts, ?DateTimeImmutable $lastAttemptAt = null): WebhookDelivery
    {
        $d = WebhookDelivery::create(event: $this->event, endpoint: $this->endpoint);

        for ($i = 0; $i < $attempts; $i++) {
            $d = $d->withAttempt($lastAttemptAt ?? new DateTimeImmutable());
        }

        return $d;
    }

    // ── fixed() ──────────────────────────────────────────────────────────────

    public function fixedReturnsConfiguredValues(): void
    {
        Assert::same($this->fixture->getMaxAttempts(), 3);
    }

    public function fixedHasConstantDelay(): void
    {
        Assert::same($this->fixture->nextDelaySeconds(1), 60);
        Assert::same($this->fixture->nextDelaySeconds(2), 60);
        Assert::same($this->fixture->nextDelaySeconds(3), 60);
    }

    public function fixedDefaultValues(): void
    {
        $policy = WebhookRetryPolicy::fixed();

        Assert::same($policy->getMaxAttempts(), 3);
        Assert::same($policy->nextDelaySeconds(1), 60);
    }

    public function shouldRetryWhenAttemptsNotExhausted(): void
    {
        Assert::true($this->fixture->shouldRetry($this->delivery(attempts: 2)));
    }

    public function shouldNotRetryWhenAttemptsExhausted(): void
    {
        Assert::false($this->fixture->shouldRetry($this->delivery(attempts: 3)));
    }

    public function shouldNotRetryWhenAlreadyDelivered(): void
    {
        $delivery = $this->delivery(attempts: 0)->withStatus(WebhookDeliveryStatus::Delivered);

        Assert::false($this->fixture->shouldRetry($delivery));
    }

    public function shouldNotRetryWhenFailed(): void
    {
        $delivery = $this->delivery(attempts: 0)->withStatus(WebhookDeliveryStatus::Failed);

        Assert::false($this->fixture->shouldRetry($delivery));
    }

    public function isReadyForRetryWithNoLastAttempt(): void
    {
        Assert::true($this->fixture->isReadyForRetry($this->delivery(attempts: 0), new DateTimeImmutable()));
    }

    public function isReadyAfterDelayElapsed(): void
    {
        $lastAttempt = new DateTimeImmutable('2026-06-01 12:00:00');
        $now = new DateTimeImmutable('2026-06-01 12:02:00');

        $delivery = $this->delivery(attempts: 1, lastAttemptAt: $lastAttempt);

        Assert::true($this->fixture->isReadyForRetry($delivery, $now));
    }

    public function isReadyExactlyWhenDelayElapsed(): void
    {
        $lastAttempt = new DateTimeImmutable('2026-06-01 12:00:00');
        $now = new DateTimeImmutable('2026-06-01 12:01:00'); // exactly 60s later

        $delivery = $this->delivery(attempts: 1, lastAttemptAt: $lastAttempt);

        Assert::true($this->fixture->isReadyForRetry($delivery, $now));
    }

    public function isNotReadyBeforeDelay(): void
    {
        $lastAttempt = new DateTimeImmutable('2026-06-01 12:00:00');
        $now = new DateTimeImmutable('2026-06-01 12:00:30');

        $delivery = $this->delivery(attempts: 1, lastAttemptAt: $lastAttempt);

        Assert::false($this->fixture->isReadyForRetry($delivery, $now));
    }

    public function isNotReadyOneSecondBeforeDelay(): void
    {
        $lastAttempt = new DateTimeImmutable('2026-06-01 12:00:00');
        $now = new DateTimeImmutable('2026-06-01 12:00:59'); // 1s before 60s delay

        $delivery = $this->delivery(attempts: 1, lastAttemptAt: $lastAttempt);

        Assert::false($this->fixture->isReadyForRetry($delivery, $now));
    }

    public function throwsOnMaxAttemptsLessThanOne(): void
    {
        try {
            WebhookRetryPolicy::fixed(maxAttempts: 0);
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Max attempts must be at least 1');
        }
    }

    public function allowsMaxAttemptsOfOne(): void
    {
        $policy = WebhookRetryPolicy::fixed(maxAttempts: 1);

        Assert::same($policy->getMaxAttempts(), 1);
        Assert::true($policy->shouldRetry($this->delivery(attempts: 0)));
        Assert::false($policy->shouldRetry($this->delivery(attempts: 1)));
    }

    public function throwsOnNegativeDelay(): void
    {
        try {
            WebhookRetryPolicy::fixed(delaySeconds: -1);
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Base delay seconds must be non-negative');
        }
    }

    public function allowsZeroDelay(): void
    {
        $policy = WebhookRetryPolicy::fixed(delaySeconds: 0);
        $delivery = $this->delivery(attempts: 1, lastAttemptAt: new DateTimeImmutable());

        Assert::true($policy->isReadyForRetry($delivery, new DateTimeImmutable()));
    }

    /**
     * A terminal delivery is never ready, even with no attempt recorded — the
     * `shouldRetry()` gate runs before the "never attempted" shortcut.
     */
    public function isNotReadyForRetryWhenAlreadyDelivered(): void
    {
        $delivery = $this->delivery(attempts: 0)->withStatus(WebhookDeliveryStatus::Delivered);

        Assert::false($this->fixture->isReadyForRetry($delivery, new DateTimeImmutable()));
    }

    public function isNotReadyForRetryWhenMaxAttemptsExhausted(): void
    {
        $delivery = $this->delivery(attempts: 3);

        Assert::false($this->fixture->isReadyForRetry($delivery, new DateTimeImmutable()));
    }

    // ── exponential() ────────────────────────────────────────────────────────

    public function exponentialDefaultValues(): void
    {
        $policy = WebhookRetryPolicy::exponential();

        Assert::same($policy->getMaxAttempts(), 5);
        Assert::same($policy->nextDelaySeconds(1), 10);
    }

    public function exponentialDoublesDelayByAttempt(): void
    {
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 5, baseSeconds: 10, capSeconds: 3600);

        Assert::same($policy->nextDelaySeconds(1), 10);
        Assert::same($policy->nextDelaySeconds(2), 20);
        Assert::same($policy->nextDelaySeconds(3), 40);
        Assert::same($policy->nextDelaySeconds(4), 80);
    }

    public function exponentialRespectsCapSeconds(): void
    {
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 10, baseSeconds: 10, capSeconds: 30);

        Assert::same($policy->nextDelaySeconds(1), 10);
        Assert::same($policy->nextDelaySeconds(2), 20);
        Assert::same($policy->nextDelaySeconds(3), 30); // would be 40 without cap
        Assert::same($policy->nextDelaySeconds(4), 30); // capped
    }

    public function exponentialIsReadyAfterBaseDelay(): void
    {
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 5, baseSeconds: 10, capSeconds: 3600);
        $lastAttempt = new DateTimeImmutable('2026-06-01 12:00:00');

        $delivery = $this->delivery(attempts: 1, lastAttemptAt: $lastAttempt);

        $notYet = new DateTimeImmutable('2026-06-01 12:00:09');
        $ready  = new DateTimeImmutable('2026-06-01 12:00:10');

        Assert::false($policy->isReadyForRetry($delivery, $notYet));
        Assert::true($policy->isReadyForRetry($delivery, $ready));
    }

    public function exponentialGrowsDelayOnSubsequentAttempts(): void
    {
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 5, baseSeconds: 10, capSeconds: 3600);
        $lastAttempt = new DateTimeImmutable('2026-06-01 12:00:00');

        $delivery = $this->delivery(attempts: 2, lastAttemptAt: $lastAttempt);

        // After 2 attempts: delay = 10 * 2^1 = 20s
        $notYet = new DateTimeImmutable('2026-06-01 12:00:19');
        $ready  = new DateTimeImmutable('2026-06-01 12:00:20');

        Assert::false($policy->isReadyForRetry($delivery, $notYet));
        Assert::true($policy->isReadyForRetry($delivery, $ready));
    }

    public function throwsWhenCapLessThanBase(): void
    {
        try {
            WebhookRetryPolicy::exponential(baseSeconds: 10, capSeconds: 5);
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Cap seconds must be >= base delay seconds');
        }
    }

    public function throwsOnMultiplierLessThanOne(): void
    {
        try {
            WebhookRetryPolicy::exponential(multiplier: 0.5);
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Multiplier must be at least 1.0');
        }
    }

    public function nextDelayRoundsToNearestWhenFractionalPartIsLessThanHalf(): void
    {
        // 7 * 1.3^3 = 15.379 → round() = 15, ceil() = 16, floor() = 15
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 5, baseSeconds: 7, capSeconds: 100, multiplier: 1.3);

        Assert::same($policy->nextDelaySeconds(4), 15);
    }

    public function nextDelayRoundsUpWhenFractionalPartIsHalf(): void
    {
        // 10 * 1.5^2 = 22.5 → round() = 23, floor() = 22
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 5, baseSeconds: 10, capSeconds: 3600, multiplier: 1.5);

        Assert::same($policy->nextDelaySeconds(3), 23);
    }

    public function exponentialDefaultCapIsThreeThousandSixHundred(): void
    {
        // 10 * 2^9 = 5120 > 3600 — capped
        $policy = WebhookRetryPolicy::exponential();

        Assert::same($policy->nextDelaySeconds(10), 3600);
    }

    #[Property(runs: 400)]
    public function nextDelayStaysWithinZeroAndCap(int $maxAttempts, int $baseSeconds, int $capExtra, float $multiplier, int $attempts): void
    {
        $policy = WebhookRetryPolicy::exponential(
            maxAttempts: $maxAttempts,
            baseSeconds: $baseSeconds,
            capSeconds: $baseSeconds + $capExtra,
            multiplier: $multiplier,
        );
        $delay = $policy->nextDelaySeconds($attempts);

        Assert::true($delay >= 0);
        Assert::true($delay <= $baseSeconds + $capExtra);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function nextDelayStaysWithinZeroAndCapGenerators(): array
    {
        return [
            'maxAttempts' => Gen::intBetween(1, 50),
            'baseSeconds' => Gen::intBetween(0, 300),
            'capExtra' => Gen::intBetween(0, 3_300),
            'multiplier' => Gen::floatBetween(1.0, 3.0),
            'attempts' => Gen::intBetween(1, 30),
        ];
    }

    /**
     * Boundary cases for the delay envelope: zero base, exact cap, multiplier
     * of 1.0 (fixed), and the maximum generated attempts value.
     *
     * @return iterable<array{0: int, 1: int, 2: int, 3: float, 4: int}>
     */
    public static function nextDelayStaysWithinZeroAndCapExamples(): iterable
    {
        yield 'base=0 → delay is always 0' => [1, 0, 0, 1.0, 1];
        yield 'base=0 with cap > 0' => [1, 0, 100, 2.0, 5];
        yield 'multiplier=1.0 → delay == base regardless of attempts' => [5, 60, 0, 1.0, 10];
        yield 'attempts large enough to hit cap (capped)' => [10, 10, 3_590, 2.0, 30];
        yield 'attempts=1, base=300, cap=0 → delay==base' => [1, 300, 0, 2.0, 1];
        // the float passes PHP_INT_MAX long before this attempt count; casting
        // it before applying the cap used to yield PHP_INT_MIN
        yield 'exponential overflows PHP_INT_MAX before the cap applies' => [100, 3_600, 0, 2.0, 80];
    }

    /**
     * Same envelope as {@see nextDelayStaysWithinZeroAndCap}, but the search
     * phase steers the random inputs toward the largest delay it can find
     * instead of relying on uniform sampling to stumble across the boundary.
     * Reuses the same generators — the assertion is unchanged, only how hard
     * the property looks for a violation.
     */
    #[Property(runs: 200, generators: 'nextDelayStaysWithinZeroAndCapGenerators', searchRuns: 200)]
    public function nextDelaySearchClimbsTowardTheCapWithoutExceedingIt(int $maxAttempts, int $baseSeconds, int $capExtra, float $multiplier, int $attempts): void
    {
        $cap = $baseSeconds + $capExtra;
        $policy = WebhookRetryPolicy::exponential(
            maxAttempts: $maxAttempts,
            baseSeconds: $baseSeconds,
            capSeconds: $cap,
            multiplier: $multiplier,
        );
        $delay = $policy->nextDelaySeconds($attempts);

        Target::maximize('delay', $delay);

        Assert::true($delay >= 0);
        Assert::true($delay <= $cap);
    }

    // ── overflow ─────────────────────────────────────────────────────────────

    public function nextDelayIsCappedWhenTheExponentialOverflows(): void
    {
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 100, baseSeconds: 3_600, capSeconds: 7_200);

        Assert::same($policy->nextDelaySeconds(80), 7_200);
    }

    /**
     * With the cap applied after the int cast, the delay came out negative and
     * `isReadyForRetry()` built `modify('+-9223372036854775808 seconds')` — a
     * DateMalformedStringException that takes the worker down.
     */
    public function isReadyForRetryStaysWithinTheCapWhenTheExponentialOverflows(): void
    {
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 100, baseSeconds: 3_600, capSeconds: 7_200);
        $delivery = $this->delivery(attempts: 80, lastAttemptAt: new DateTimeImmutable('2026-01-01 00:00:00'));

        Assert::false($policy->isReadyForRetry($delivery, new DateTimeImmutable('2026-01-01 01:00:00')));
        Assert::true($policy->isReadyForRetry($delivery, new DateTimeImmutable('2026-01-01 03:00:00')));
    }

    // ── readyThresholds() ────────────────────────────────────────────────────

    public function readyThresholdsMapAttemptCountsToBoundaries(): void
    {
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 4, baseSeconds: 60, capSeconds: 600);

        $thresholds = $policy->readyThresholds(new DateTimeImmutable('2026-08-22 12:00:00'));

        Assert::same(array_keys($thresholds), [1, 2, 3]);
        Assert::same($thresholds[1]->format('Y-m-d H:i:s'), '2026-08-22 11:59:00');
        Assert::same($thresholds[2]->format('Y-m-d H:i:s'), '2026-08-22 11:58:00');
        Assert::same($thresholds[3]->format('Y-m-d H:i:s'), '2026-08-22 11:56:00');
    }

    public function readyThresholdsStopWhereTheDelayStopsGrowing(): void
    {
        $thresholds = WebhookRetryPolicy::fixed(maxAttempts: 5, delaySeconds: 60)
            ->readyThresholds(new DateTimeImmutable('2026-08-22 12:00:00'));

        // one entry, and it applies to every larger attempt count
        Assert::same(array_keys($thresholds), [1]);
        Assert::same($thresholds[1]->format('Y-m-d H:i:s'), '2026-08-22 11:59:00');
    }

    public function readyThresholdsStopAtTheCap(): void
    {
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 10, baseSeconds: 60, capSeconds: 120);

        // delays are 60, 120, 120, ... — the map ends at the first capped one
        Assert::same(array_keys($policy->readyThresholds(new DateTimeImmutable('2026-08-22 12:00:00'))), [1, 2]);
    }

    public function readyThresholdsAreEmptyForASingleAttemptPolicy(): void
    {
        $policy = WebhookRetryPolicy::fixed(maxAttempts: 1, delaySeconds: 60);

        Assert::same($policy->readyThresholds(new DateTimeImmutable('2026-08-22 12:00:00')), []);
    }

    /**
     * The thresholds are the same inequality as `isReadyForRetry()`, rearranged
     * so a backend can push it down: a delivery whose last attempt is at or
     * before its threshold is exactly one the per-delivery check accepts.
     */
    #[Property(runs: 300)]
    public function readyThresholdsAgreeWithIsReadyForRetry(int $attempts, int $agoSeconds): void
    {
        $policy = WebhookRetryPolicy::exponential(maxAttempts: 5, baseSeconds: 30, capSeconds: 240);
        $now = new DateTimeImmutable('2026-08-22 12:00:00');
        $lastAttemptAt = $now->modify('-' . $agoSeconds . ' seconds');
        $delivery = $this->delivery(attempts: $attempts, lastAttemptAt: $lastAttemptAt);

        $thresholds = $policy->readyThresholds($now);
        $threshold = $thresholds[min($attempts, array_key_last($thresholds) ?? $attempts)] ?? null;

        $pushedDown = $attempts >= $policy->getMaxAttempts()
            || !$threshold instanceof DateTimeImmutable
            || $lastAttemptAt <= $threshold;

        Assert::same(
            $pushedDown,
            $policy->isReadyForRetry($delivery, $now) || $attempts >= $policy->getMaxAttempts(),
        );
    }

    /** @return array<string, ArbitraryInterface> */
    public static function readyThresholdsAgreeWithIsReadyForRetryGenerators(): array
    {
        return [
            'attempts' => Gen::intBetween(1, 8),
            'agoSeconds' => Gen::intBetween(0, 600),
        ];
    }

    /** @return iterable<array{0: int, 1: int}> */
    public static function readyThresholdsAgreeWithIsReadyForRetryExamples(): iterable
    {
        yield 'first retry, exactly at the boundary' => [1, 30];
        yield 'first retry, one second early' => [1, 29];
        yield 'attempt count past the last threshold key' => [4, 240];
        yield 'exhausted' => [5, 0];
    }

    #[Property(runs: 300)]
    public function exhaustedDeliveryIsNeverRetried(int $maxAttempts, int $extra): void
    {
        $policy = WebhookRetryPolicy::fixed(maxAttempts: $maxAttempts);
        $delivery = $this->delivery(attempts: $maxAttempts + $extra);

        Assert::false($policy->shouldRetry($delivery));
    }

    /** @return array<string, ArbitraryInterface> */
    public static function exhaustedDeliveryIsNeverRetriedGenerators(): array
    {
        return [
            'maxAttempts' => Gen::intBetween(1, 8),
            'extra' => Gen::intBetween(0, 5),
        ];
    }

    /**
     * @return iterable<array{0: int, 1: int}>
     */
    public static function exhaustedDeliveryIsNeverRetriedExamples(): iterable
    {
        yield 'attempts == maxAttempts (boundary)' => [1, 0];
        yield 'attempts == maxAttempts + 1 (one over)' => [1, 1];
        yield 'attempts >> maxAttempts' => [1, 5];
        yield 'maxAttempts at upper range' => [8, 5];
    }

    #[Property(runs: 300)]
    public function pendingDeliveryBelowMaxIsRetried(int $attempts, int $slack): void
    {
        $maxAttempts = $attempts + $slack;
        $policy = WebhookRetryPolicy::fixed(maxAttempts: $maxAttempts);
        $delivery = $this->delivery(attempts: $attempts);

        Assert::true($policy->shouldRetry($delivery));
    }

    /** @return array<string, ArbitraryInterface> */
    public static function pendingDeliveryBelowMaxIsRetriedGenerators(): array
    {
        return [
            'attempts' => Gen::intBetween(0, 8),
            'slack' => Gen::intBetween(1, 5),
        ];
    }

    /**
     * @return iterable<array{0: int, 1: int}>
     */
    public static function pendingDeliveryBelowMaxIsRetriedExamples(): iterable
    {
        yield 'fresh delivery (attempts=0)' => [0, 1];
        yield 'one below max' => [7, 1];
        yield 'minimum slack' => [4, 1];
    }

    /**
     * `shouldRetry()` reduces to "still Pending and under the attempt cap"
     * for every status and every small attempts/maxAttempts pair — walked
     * exhaustively (3 statuses × 6 attempt counts × 5 caps = 90 combinations)
     * instead of sampled, since the whole domain is small enough to fit.
     */
    #[Property(exhaustive: true)]
    public function shouldRetryReducesToPendingAndUnderMaxAttemptsExhaustively(WebhookDeliveryStatus $status, int $attempts, int $maxAttempts): void
    {
        $policy = WebhookRetryPolicy::fixed(maxAttempts: $maxAttempts);
        $delivery = $this->delivery(attempts: $attempts)->withStatus($status);

        Assert::same(
            $policy->shouldRetry($delivery),
            $status === WebhookDeliveryStatus::Pending && $attempts < $maxAttempts,
        );
    }

    /** @return array<string, ArbitraryInterface> */
    public static function shouldRetryReducesToPendingAndUnderMaxAttemptsExhaustivelyGenerators(): array
    {
        return [
            'status' => Gen::enum(WebhookDeliveryStatus::class),
            'attempts' => Gen::intBetween(0, 5),
            'maxAttempts' => Gen::intBetween(1, 5),
        ];
    }
}
