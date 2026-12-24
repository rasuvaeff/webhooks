<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\Webhooks\HmacSha256Signer;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookSecrets;

$event = WebhookEvent::create(
    type: 'order.created',
    payload: json_encode(['orderId' => 42, 'total' => 99.95], JSON_THROW_ON_ERROR),
    id: 'evt_42',
);
$at = new DateTimeImmutable('2026-06-01 12:00:00 UTC');
$signer = new HmacSha256Signer();

$endpoint = new WebhookEndpoint(
    url: 'https://partner.example.com/webhook',
    secret: 'whsec_test_secret',
    headers: ['X-Tenant-Id' => 'tenant-1'],
);

echo "Event ID:   {$event->getId()}\n";
echo "Event type: {$event->getType()}\n";
echo "Payload:    {$event->getPayload()}\n\n";

// The signer returns the headers to put on the request; the body to send is
// exactly $event->getPayload().
echo "One secret:\n";

foreach ($signer->sign(event: $event, endpoint: $endpoint, at: $at) as $name => $value) {
    echo "  {$name}: {$value}\n";
}

// A key rotation: the new secret first, the old one still accepted. The header
// carries one v1 per secret, so a receiver holding either of them verifies it.
$rotating = new WebhookEndpoint(
    url: 'https://partner.example.com/webhook',
    secret: new WebhookSecrets('whsec_new_secret', 'whsec_test_secret'),
);

echo "\nDuring a rotation:\n";

foreach ($signer->sign(event: $event, endpoint: $rotating, at: $at) as $name => $value) {
    echo "  {$name}: {$value}\n";
}
