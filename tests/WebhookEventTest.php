<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Webhooks\WebhookEvent;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(WebhookEvent::class)]
final class WebhookEventTest
{
    public function createsViaFactory(): void
    {
        $event = WebhookEvent::create(
            type: 'order.created',
            payload: '{"orderId":1}',
        );

        Assert::same($event->getType(), 'order.created');
        Assert::same($event->getPayload(), '{"orderId":1}');
        Assert::true(preg_match('/^[0-9a-f]{32}$/', $event->getId()) === 1);
    }

    public function factoryGeneratesUniqueIds(): void
    {
        $a = WebhookEvent::create(type: 'test', payload: '{}');
        $b = WebhookEvent::create(type: 'test', payload: '{}');

        Assert::notSame($b->getId(), $a->getId());
    }

    public function factoryAcceptsTheDomainEventId(): void
    {
        // receivers deduplicate on this id: republishing the same domain event
        // must not arrive as a different webhook event
        $event = WebhookEvent::create(type: 'order.created', payload: '{}', id: 'order-created-42');

        Assert::same($event->getId(), 'order-created-42');
    }

    public function factoryKeepsTheHistoricalFormatWithoutAnId(): void
    {
        Assert::same(preg_match('/^[0-9a-f]{32}$/', WebhookEvent::create(type: 't', payload: '{}')->getId()), 1);
    }

    public function createsWithExplicitOccurredAt(): void
    {
        $at = new DateTimeImmutable('2026-06-01 10:00:00');

        $event = WebhookEvent::create(
            type: 'test',
            payload: '{}',
            occurredAt: $at,
        );

        Assert::same($event->getOccurredAt()->format('Y-m-d H:i:s'), '2026-06-01 10:00:00');
    }

    public function throwsOnEmptyId(): void
    {
        try {
            new WebhookEvent(
                id: '',
                type: 'test',
                payload: '{}',
                occurredAt: new DateTimeImmutable(),
            );
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Event id must not be empty');
        }
    }

    /**
     * The id leaves in a header, is signed, and becomes the receiver's nonce:
     * printable ASCII, a space only inside, 255 characters at most.
     */
    #[DataProvider('idProvider')]
    public function acceptsOnlyAnIdThatSurvivesAHeaderAndFitsANonce(string $id, bool $accepted): void
    {
        $thrown = null;

        try {
            new WebhookEvent(id: $id, type: 'test', payload: '{}', occurredAt: new DateTimeImmutable('@1'));
        } catch (InvalidArgumentException $e) {
            $thrown = $e->getMessage();
        }

        Assert::same($thrown, $accepted ? null : 'Event id must be 1 to 255 printable ASCII characters with no space at either end');
    }

    public static function idProvider(): iterable
    {
        yield 'hex' => ['9f86d081884c7d659a2feaa0c55ad015', true];
        yield 'uuid' => ['018f4e3a-7b1c-7d2e-9a3f-5c6d7e8f9a0b', true];
        yield 'a domain id with punctuation' => ['order.created:42/retry#1', true];
        yield 'one character' => ['a', true];
        yield 'the lowest printable character' => ['!', true];
        yield 'the highest printable character' => ['~', true];
        yield 'two characters' => ['ab', true];
        yield 'a space inside' => ['order 42', true];
        yield 'several spaces inside' => ['a  b', true];
        yield '255 characters' => [str_repeat('a', 255), true];
        yield '255 characters with spaces inside' => ['a' . str_repeat(' ', 253) . 'b', true];
        yield '256 characters' => [str_repeat('a', 256), false];
        yield 'a space in front' => [' order-42', false];
        yield 'a space at the end' => ['order-42 ', false];
        yield 'only a space' => [' ', false];
        yield 'a line break inside' => ["order\r\nX-Injected: 1", false];
        yield 'a line break at the end' => ["order-42\n", false];
        yield 'a tab inside' => ["order\t42", false];
        yield 'a tab at the end' => ["order-42\t", false];
        yield 'a NUL byte' => ["order\0", false];
        yield 'the DEL character' => ["order\x7F", false];
        yield 'the character before space, in front' => ["\x1Forder", false];
        yield 'a non-ASCII letter' => ['заказ-42', false];
        yield 'a non-ASCII letter at the end' => ['order-é', false];
    }

    public function theLongestIdIsAPublicConstant(): void
    {
        Assert::same(WebhookEvent::MAX_ID_LENGTH, 255);
    }

    public function throwsOnEmptyType(): void
    {
        try {
            new WebhookEvent(
                id: 'some-id',
                type: '',
                payload: '{}',
                occurredAt: new DateTimeImmutable(),
            );
            Assert::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            Assert::string($e->getMessage())->contains('Event type must not be empty');
        }
    }

    /**
     * The constructor is the storage boundary between the domain (which picks
     * the id and timestamp) and the dispatcher (which reads them back when
     * signing). Verify that getters return exactly what was passed in, for any
     * non-empty id and type, any payload including empty, and any timestamp.
     */
    #[Property(runs: 200)]
    public function constructorRoundTripsAllFields(string $id, string $type, string $payload, DateTimeImmutable $occurredAt): void
    {
        $event = new WebhookEvent(
            id: $id,
            type: $type,
            payload: $payload,
            occurredAt: $occurredAt,
        );

        Assert::same($event->getId(), $id);
        Assert::same($event->getType(), $type);
        Assert::same($event->getPayload(), $payload);
        Assert::same($event->getOccurredAt(), $occurredAt);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function constructorRoundTripsAllFieldsGenerators(): array
    {
        return [
            // non-empty — constructor rejects empty id and empty type
            'id' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-', minLength: 1, maxLength: 32),
            'type' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyz.', minLength: 1, maxLength: 32),
            // payload may be empty; webhook contract does not require valid JSON here
            'payload' => Gen::stringAscii(),
            'occurredAt' => Gen::datetime(),
        ];
    }

    /**
     * @return iterable<array{0: string, 1: string, 2: string, 3: DateTimeImmutable}>
     */
    public static function constructorRoundTripsAllFieldsExamples(): iterable
    {
        yield 'minimum-length id and type, empty payload' => ['a', 't', '', new DateTimeImmutable('2026-01-01 00:00:00')];
        yield 'typical webhook event with JSON payload' => [
            'order-42',
            'order.created',
            '{"orderId":42,"total":1234}',
            new DateTimeImmutable('2026-06-15 12:34:56'),
        ];
        yield 'historical 32-hex id format' => [
            '4f3a8c2b1e0d5a6f7c9b8e2d1a4f5c6b',
            'user.deleted',
            '{"userId":99}',
            new DateTimeImmutable('2025-12-31 23:59:59'),
        ];
        yield 'payload with embedded quotes' => ['id-1', 't', '{"msg":"hi \"world\""}', new DateTimeImmutable('2026-06-01 10:00:00')];
    }

    /**
     * The factory must defer to caller-supplied id and timestamp, and only
     * generate the missing ones. Verifies the README contract that a
     * republish of the same domain event arrives under the same id.
     */
    #[Property(runs: 100)]
    public function factoryHonoursExplicitIdAndTimestamp(string $id, string $type, DateTimeImmutable $occurredAt): void
    {
        $event = WebhookEvent::create(
            type: $type,
            payload: '{}',
            occurredAt: $occurredAt,
            id: $id,
        );

        Assert::same($event->getId(), $id);
        Assert::same($event->getOccurredAt(), $occurredAt);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function factoryHonoursExplicitIdAndTimestampGenerators(): array
    {
        return [
            'id' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyz0123456789-', minLength: 1, maxLength: 32),
            'type' => Gen::stringFrom(alphabet: 'abcdefghijklmnopqrstuvwxyz.', minLength: 1, maxLength: 32),
            'occurredAt' => Gen::datetime(),
        ];
    }
}
