<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use InvalidArgumentException;

/**
 * What the signer and the verifier of the Standard Webhooks format share: the
 * header names, the key inside a secret, the signed message.
 *
 * @internal
 */
final readonly class StandardWebhooksFormat
{
    public const string HEADER_PREFIX = 'webhook';
    public const string SECRET_PREFIX = 'whsec_';
    public const string VERSION = 'v1';

    /** @var non-empty-string */
    public string $idHeader;

    /** @var non-empty-string */
    public string $timestampHeader;

    /** @var non-empty-string */
    public string $signatureHeader;

    /**
     * @throws InvalidArgumentException when the prefix is not a valid HTTP field name
     */
    public function __construct(string $headerPrefix)
    {
        $prefix = HmacSignatureHeader::headerName($headerPrefix);

        $this->idHeader = $prefix . '-id';
        $this->timestampHeader = $prefix . '-timestamp';
        $this->signatureHeader = $prefix . '-signature';
    }

    /**
     * The HMAC key of a secret: the base64 text after an optional `whsec_`,
     * decoded. The reference libraries read a secret the same way, which is
     * what makes one secret string work on both sides.
     *
     * @return non-empty-string
     *
     * @throws InvalidArgumentException when the secret is not base64
     */
    public static function key(#[\SensitiveParameter] string $secret): string
    {
        $encoded = str_starts_with($secret, self::SECRET_PREFIX)
            ? substr($secret, \strlen(self::SECRET_PREFIX))
            : $secret;

        $key = base64_decode($encoded, strict: true);

        if ($key === false || $key === '') {
            throw new InvalidArgumentException('A Standard Webhooks secret must be base64, optionally prefixed with "whsec_"');
        }

        return $key;
    }

    /**
     * HMAC-SHA256 over `eventId.timestamp.payload`, in base64.
     *
     * The message has no length prefixes, so it is canonical only while the
     * event id holds no `.`: the callers refuse such an id.
     *
     * @param non-empty-string $key
     *
     * @return non-empty-string
     */
    public static function mac(
        string $eventId,
        int $timestamp,
        string $payload,
        #[\SensitiveParameter]
        string $key,
    ): string {
        return base64_encode(hash_hmac('sha256', $eventId . '.' . $timestamp . '.' . $payload, $key, binary: true));
    }

    /**
     * The value of a header that occurs exactly once; null when it is absent
     * or repeated.
     *
     * @param array<array-key, string|list<string>> $headers
     */
    public static function single(array $headers, string $name): ?string
    {
        $found = [];

        foreach ($headers as $header => $value) {
            if (strcasecmp((string) $header, $name) !== 0) {
                continue;
            }

            foreach ((array) $value as $line) {
                $found[] = $line;
            }
        }

        return \count($found) === 1 ? trim($found[0]) : null;
    }
}
