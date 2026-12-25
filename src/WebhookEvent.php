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
    public const int MAX_ID_LENGTH = 255;

    /** Printable ASCII, a space allowed only inside; 255 characters at most. */
    private const string ID_PATTERN = '/^[\x21-\x7E](?:[\x20-\x7E]{0,253}[\x21-\x7E])?\z/';

    public function __construct(
        private string $id,
        private string $type,
        private string $payload,
        private DateTimeImmutable $occurredAt,
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('Event id must not be empty');
        }

        // The id leaves in an HTTP header, is part of what is signed, and is
        // the receiver's replay nonce. A line break would end the header; a
        // space at either end is signed here and trimmed by whatever carries
        // the header, so the receiver computes another signature and the
        // delivery never verifies; and a storage holds a nonce of this length.
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Event id must be 1 to %d printable ASCII characters with no space at either end',
                self::MAX_ID_LENGTH,
            ));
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
