<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * @api
 */
final readonly class WebhookEvent
{
    public function __construct(
        private string $id,
        private string $type,
        private string $payload,
        private DateTimeImmutable $occurredAt,
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('Event id must not be empty');
        }

        if ($type === '') {
            throw new InvalidArgumentException('Event type must not be empty');
        }
    }

    /**
     * @param ?string $id the domain event's identifier when this webhook mirrors
     *                    one — receivers deduplicate on it, so a republish of the
     *                    same domain event must not arrive under a new id;
     *                    null generates 32 random hex characters
     */
    public static function create(
        string $type,
        string $payload,
        ?DateTimeImmutable $occurredAt = null,
        ?string $id = null,
    ): self {
        return new self(
            id: $id ?? bin2hex(random_bytes(16)),
            type: $type,
            payload: $payload,
            occurredAt: $occurredAt ?? new DateTimeImmutable(),
        );
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
