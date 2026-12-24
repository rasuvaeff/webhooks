<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use InvalidArgumentException;

/**
 * The `t=<unix time>,v1=<hex>[,v1=<hex>...]` header of the HMAC-SHA256 format,
 * and the message it signs.
 *
 * @internal
 */
final readonly class HmacSignatureHeader
{
    private const string HEADER_NAME = '/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+\z/';

    /**
     * @param positive-int $timestamp
     * @param non-empty-list<non-empty-string> $values one signature per secret, the current secret's first
     */
    public function __construct(
        public int $timestamp,
        public array $values,
    ) {}

    /**
     * Null for anything that is not a well-formed header: a part without `=`,
     * no `t` or more than one, a `t` that is not a positive integer, no `v1`,
     * an empty `v1`. Unknown fields are ignored, so the format can grow.
     */
    public static function parse(string $header): ?self
    {
        $timestamp = null;
        $values = [];

        foreach (explode(',', $header) as $part) {
            $segments = explode('=', $part, 2);

            if (\count($segments) !== 2) {
                return null;
            }

            $key = trim($segments[0]);
            $value = trim($segments[1]);

            if ($key === 't') {
                if ($timestamp !== null || preg_match('/^\d{1,18}\z/', $value) !== 1) {
                    return null;
                }

                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                if ($value === '') {
                    return null;
                }

                $values[] = $value;
            }
        }

        if ($timestamp === null || $timestamp < 1 || $values === []) {
            return null;
        }

        return new self(timestamp: $timestamp, values: $values);
    }

    public function toString(): string
    {
        return 't=' . $this->timestamp . ',v1=' . implode(',v1=', $this->values);
    }

    /**
     * HMAC-SHA256 over `len(eventId).eventId.timestamp.len(payload).payload`.
     *
     * The length prefixes are what makes the message canonical. Without them,
     * `.` is both the separator and a legal character inside an event id, so
     * one signed string parses into several different (eventId, timestamp,
     * payload) triples: an event id `order.1755600000` signed at `1755600300`
     * produces exactly the bytes that an attacker can re-frame as event id
     * `order`, timestamp `1755600000` and a payload of their choosing — same
     * signature, different message, and a different replay-guard nonce. With
     * the prefixes, every parse of the canonical string yields one triple.
     *
     * @return non-empty-string 64 lowercase hex characters
     */
    public static function mac(
        string $eventId,
        int $timestamp,
        string $payload,
        #[\SensitiveParameter]
        string $secret,
    ): string {
        $canonical = \strlen($eventId) . '.' . $eventId . '.' . $timestamp . '.' . \strlen($payload) . '.' . $payload;

        return hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * @return non-empty-string
     */
    public static function headerName(string $name): string
    {
        if ($name === '' || preg_match(self::HEADER_NAME, $name) !== 1) {
            throw new InvalidArgumentException(\sprintf('Invalid header name "%s"', $name));
        }

        return $name;
    }
}
