<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Verifies the format {@see HmacSha256Signer} produces.
 *
 * Every `v1` in the signature header is compared with the signature each
 * secret would have made, so a sender in the middle of a key rotation — and a
 * receiver holding both the new secret and the old — keep working.
 *
 * @api
 */
final readonly class HmacSha256Verifier implements WebhookVerifier
{
    /** @var non-empty-string */
    private string $signatureHeader;

    /** @var non-empty-string */
    private string $idHeader;

    /**
     * @param int $toleranceSeconds how far the signed timestamp may be from
     *                              now, in either direction
     *
     * @throws InvalidArgumentException when the tolerance is negative, a header
     *                                  name is not a valid HTTP field name, or
     *                                  both names are the same
     */
    public function __construct(
        private ClockInterface $clock,
        private int $toleranceSeconds = 300,
        string $signatureHeader = HmacSha256Signer::SIGNATURE_HEADER,
        string $idHeader = HmacSha256Signer::ID_HEADER,
    ) {
        if ($toleranceSeconds < 0) {
            throw new InvalidArgumentException('Tolerance seconds must be non-negative');
        }

        $this->signatureHeader = HmacSignatureHeader::headerName($signatureHeader);
        $this->idHeader = HmacSignatureHeader::headerName($idHeader);

        if (strcasecmp($this->signatureHeader, $this->idHeader) === 0) {
            throw new InvalidArgumentException('The signature header and the id header must differ');
        }
    }

    #[\Override]
    public function verify(
        string $payload,
        array $headers,
        #[\SensitiveParameter]
        WebhookSecrets $secrets,
    ): ?VerifiedWebhook {
        $eventId = $this->single($headers, $this->idHeader);
        $rawSignature = $this->single($headers, $this->signatureHeader);

        if ($eventId === null || $eventId === '' || $rawSignature === null) {
            return null;
        }

        $signature = HmacSignatureHeader::parse($rawSignature);

        if (!$signature instanceof \Rasuvaeff\Webhooks\HmacSignatureHeader) {
            return null;
        }

        $age = abs($this->clock->now()->getTimestamp() - $signature->timestamp);

        if ($age > $this->toleranceSeconds) {
            return null;
        }

        $matched = false;

        // every pair is compared: how long this takes must not say which secret
        // matched, or whether one did
        foreach ($secrets->all() as $secret) {
            $expected = HmacSignatureHeader::mac(
                eventId: $eventId,
                timestamp: $signature->timestamp,
                payload: $payload,
                secret: $secret,
            );

            foreach ($signature->values as $value) {
                if (hash_equals($expected, $value)) {
                    $matched = true;
                }
            }
        }

        if (!$matched) {
            return null;
        }

        return new VerifiedWebhook(
            eventId: $eventId,
            signedAt: (new DateTimeImmutable())->setTimestamp($signature->timestamp),
        );
    }

    /**
     * The value of a header that occurs exactly once; null when it is absent
     * or repeated. Two ids or two signature headers on one request are not a
     * choice this verifier makes for the sender.
     *
     * @param array<array-key, string|list<string>> $headers
     */
    private function single(array $headers, string $name): ?string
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
