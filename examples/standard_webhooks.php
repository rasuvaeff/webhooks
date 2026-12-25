<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Psr\Clock\ClockInterface;
use Rasuvaeff\Webhooks\StandardWebhooksSigner;
use Rasuvaeff\Webhooks\StandardWebhooksVerifier;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookSecrets;

$clock = new class implements ClockInterface {
    public function now(): DateTimeImmutable { return new DateTimeImmutable('@1614265330'); }
};

// --- the test vector of the specification ------------------------------------
$secret = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
$event = WebhookEvent::create(type: 'test', payload: '{"test": 2432232314}', id: 'msg_p5jXN8AQM9LWM0D4loKWxJek');

$headers = (new StandardWebhooksSigner())->sign(
    event: $event,
    endpoint: new WebhookEndpoint(url: 'https://partner.example.com/webhook', secret: $secret),
    at: $clock->now(),
);

foreach ($headers as $name => $value) {
    echo $name . ': ' . $value . "\n";
}

// --- the receiver: any Standard Webhooks sender, not only this package -------
$verifier = new StandardWebhooksVerifier(clock: $clock);
$verified = $verifier->verify($event->getPayload(), $headers, new WebhookSecrets($secret));

echo 'Signature valid: ' . ($verified !== null ? 'yes' : 'no') . "\n";
echo 'Event id: ' . ($verified?->eventId ?? '-') . "\n";

// --- a key rotation: one signature per secret, separated by a space ----------
$next = StandardWebhooksSigner::generateSecret();
$rotating = (new StandardWebhooksSigner())->sign(
    event: $event,
    endpoint: new WebhookEndpoint(url: 'https://partner.example.com/webhook', secret: new WebhookSecrets($next, $secret)),
    at: $clock->now(),
);

echo 'Signatures during a rotation: ' . \count(explode(' ', $rotating['webhook-signature'])) . "\n";
echo 'Receiver still on the old secret: ' . ($verifier->verify($event->getPayload(), $rotating, new WebhookSecrets($secret)) !== null ? 'accepted' : 'refused') . "\n";

// --- an event id with a dot is refused in this format -------------------------
try {
    (new StandardWebhooksSigner())->sign(
        event: WebhookEvent::create(type: 'test', payload: '{}', id: 'order.42'),
        endpoint: new WebhookEndpoint(url: 'https://partner.example.com/webhook', secret: $secret),
        at: $clock->now(),
    );
} catch (InvalidArgumentException $e) {
    echo 'Dotted id: ' . $e->getMessage() . "\n";
}
