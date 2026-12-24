<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The package's own format: HMAC-SHA256 over
 * `len(eventId).eventId.timestamp.len(payload).payload`, sent as
 *
 * ```
 * X-Webhook-Id: <event id>
 * X-Webhook-Signature: t=<unix time>,v1=<hex>
 * ```
 *
 * An endpoint with several secrets ({@see WebhookSecrets}) gets one `v1` per
 * secret, the current secret's first: `t=…,v1=<current>,v1=<previous>`. A
 * receiver that checks every `v1` ({@see HmacSha256Verifier}) accepts the
 * webhook throughout a rotation. A receiver that reads a single `v1` does not
 * — rotate with such a receiver by switching both sides at once.
 *
 * @api
 */
final readonly class HmacSha256Signer implements WebhookSigner
{
    public const string SIGNATURE_HEADER = 'X-Webhook-Signature';
    public const string ID_HEADER = 'X-Webhook-Id';

    /** @var non-empty-string */
    private string $signatureHeader;

    /** @var non-empty-string */
    private string $idHeader;

    /**
     * @throws InvalidArgumentException when a header name is not a valid HTTP
     *                                  field name, or both names are the same
     */
    public function __construct(
        string $signatureHeader = self::SIGNATURE_HEADER,
        string $idHeader = self::ID_HEADER,
    ) {
        $this->signatureHeader = HmacSignatureHeader::headerName($signatureHeader);
        $this->idHeader = HmacSignatureHeader::headerName($idHeader);

        if (strcasecmp($this->signatureHeader, $this->idHeader) === 0) {
            throw new InvalidArgumentException('The signature header and the id header must differ');
        }
    }

    #[\Override]
    public function sign(WebhookEvent $event, WebhookEndpoint $endpoint, DateTimeImmutable $at): array
    {
        $timestamp = $at->getTimestamp();

        if ($timestamp < 1) {
            throw new InvalidArgumentException('Signature timestamp must be positive');
        }

        $values = [];

        foreach ($endpoint->getSecrets()->all() as $secret) {
            $values[] = HmacSignatureHeader::mac(
                eventId: $event->getId(),
                timestamp: $timestamp,
                payload: $event->getPayload(),
                secret: $secret,
            );
        }

        return [
            $this->idHeader => $event->getId(),
            $this->signatureHeader => (new HmacSignatureHeader(timestamp: $timestamp, values: $values))->toString(),
        ];
    }
}
