<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(WebhookDelivery::class)]
final class WebhookDeliveryTest
{
    private WebhookEvent $event;
    private WebhookEndpoint $endpoint;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->event = WebhookEvent::create(type: 'order.created', payload: '{"orderId":1}');
        $this->endpoint = new WebhookEndpoint(
            url: 'https://example.com/webhook',
            secret: 'secret',
        );
    }

    public function createsViaDomainFactory(): void
    {
        $delivery = WebhookDelivery::create(
            event: $this->event,
            endpoint: $this->endpoint,
        );

        Assert::same($delivery->getEventId(), $this->event->getId());
        Assert::same($delivery->getEventType(), $this->event->getType());
        Assert::same($delivery->getEndpointUrl(), 'https://example.com/webhook');
        Assert::same($delivery->getStatus(), WebhookDeliveryStatus::Pending);
        Assert::same($delivery->getAttempts(), 0);
        Assert::null($delivery->getLastAttemptAt());
        Assert::null($delivery->getLastError());
        Assert::true(preg_match('/^[0-9a-f]{32}$/', $delivery->getId()) === 1);
    }

    public function factoryAcceptsAnExplicitId(): void
    {
        $delivery = WebhookDelivery::create(
            event: $this->event,
            endpoint: $this->endpoint,
            id: 'delivery-1',
        );

        Assert::same($delivery->getId(), 'delivery-1');
    }

    public function factoryKeepsTheHistoricalFormatWithoutAnId(): void
    {
        $delivery = WebhookDelivery::create(event: $this->event, endpoint: $this->endpoint);

        Assert::same(preg_match('/^[0-9a-f]{32}$/', $delivery->getId()), 1);
    }

    public function createsWithExplicitCreatedAt(): void
    {
        $at = new DateTimeImmutable('2026-06-01 10:00:00');

        $delivery = WebhookDelivery::create(
            event: $this->event,
            endpoint: $this->endpoint,
            createdAt: $at,
        );

        Assert::same($delivery->getCreatedAt()->format('Y-m-d H:i:s'), '2026-06-01 10:00:00');
    }

    public function withAttemptIncrementsAndSetsTimestamp(): void
    {
        $delivery = WebhookDelivery::create(event: $this->event, endpoint: $this->endpoint);
        $at = new DateTimeImmutable('2026-06-01 12:00:00');

        $attempted = $delivery->withAttempt($at);

        Assert::same($attempted->getAttempts(), 1);
        Assert::same($delivery->getAttempts(), 0);
        Assert::same($attempted->getLastAttemptAt()?->format('Y-m-d H:i:s'), '2026-06-01 12:00:00');
        Assert::null($attempted->getLastError());
    }

    public function withAttemptSetsError(): void
    {
        $delivery = WebhookDelivery::create(event: $this->event, endpoint: $this->endpoint);
        $attempted = $delivery->withAttempt(new DateTimeImmutable(), error: 'Connection refused');

        Assert::same($attempted->getLastError(), 'Connection refused');
    }

    public function withStatusReturnsNewInstance(): void
    {
        $delivery = WebhookDelivery::create(event: $this->event, endpoint: $this->endpoint);
        $delivered = $delivery->withStatus(WebhookDeliveryStatus::Delivered);

        Assert::same($delivered->getStatus(), WebhookDeliveryStatus::Delivered);
        Assert::same($delivery->getStatus(), WebhookDeliveryStatus::Pending);
    }

    public function throwsOnEmptyId(): void
    {
        try {
            new WebhookDelivery(
                id: '',
                eventId: 'evt-1',
                eventType: 'test',
                endpointUrl: 'https://example.com',
                status: WebhookDeliveryStatus::Pending,
                createdAt: new DateTimeImmutable(),
            );
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Delivery id must not be empty');
        }
    }

    public function throwsOnEmptyEventId(): void
    {
        try {
            new WebhookDelivery(
                id: 'del-1',
                eventId: '',
                eventType: 'test',
                endpointUrl: 'https://example.com',
                status: WebhookDeliveryStatus::Pending,
                createdAt: new DateTimeImmutable(),
            );
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Delivery eventId must not be empty');
        }
    }

    public function throwsOnNegativeAttempts(): void
    {
        try {
            new WebhookDelivery(
                id: 'del-1',
                eventId: 'evt-1',
                eventType: 'test',
                endpointUrl: 'https://example.com',
                status: WebhookDeliveryStatus::Pending,
                createdAt: new DateTimeImmutable(),
                attempts: -1,
            );
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Attempts must be non-negative');
        }
    }

    public function secretNotStoredInDelivery(): void
    {
        $delivery = WebhookDelivery::create(event: $this->event, endpoint: $this->endpoint);
        $serialized = serialize($delivery);

        Assert::same($delivery->getEndpointUrl(), 'https://example.com/webhook');
        Assert::string($serialized)->notContains('secret');
    }

    public function theClaimTokenSurvivesEveryCopyButItsOwnWither(): void
    {
        $delivery = new WebhookDelivery(
            id: 'd0',
            eventId: 'evt-1',
            eventType: 'test',
            endpointUrl: 'https://example.com',
            status: WebhookDeliveryStatus::Pending,
            createdAt: new DateTimeImmutable('2026-08-22 10:00:00'),
        );

        Assert::null($delivery->getClaimToken());

        $claimed = $delivery->withClaimToken('claim-1');

        Assert::same($claimed->getClaimToken(), 'claim-1');
        Assert::same($claimed->withAttempt(new DateTimeImmutable('2026-08-22 10:01:00'))->getClaimToken(), 'claim-1');
        Assert::same($claimed->withStatus(WebhookDeliveryStatus::Delivered)->getClaimToken(), 'claim-1');
        Assert::null($claimed->withClaimToken(null)->getClaimToken());
        Assert::same($claimed->getId(), 'd0');
        Assert::same($claimed->getAttempts(), 0);
    }

    public function rejectsAnEmptyClaimToken(): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage('Claim token must not be empty');

        new WebhookDelivery(
            id: 'd0',
            eventId: 'evt-1',
            eventType: 'test',
            endpointUrl: 'https://example.com',
            status: WebhookDeliveryStatus::Pending,
            createdAt: new DateTimeImmutable('2026-08-22 10:00:00'),
            claimToken: '',
        );
    }
}
