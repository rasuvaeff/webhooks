<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Psr\Clock\ClockInterface;
use Rasuvaeff\Webhooks\HmacSha256Signer;
use Rasuvaeff\Webhooks\HmacSha256Verifier;
use Rasuvaeff\Webhooks\InMemoryNonceStorage;
use Rasuvaeff\Webhooks\ReplayGuard;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookSecrets;

$clock = new class implements ClockInterface {
    public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-06-01 12:00:00 UTC'); }
};

// --- the sender's side, to have a request to verify -------------------------
$event = WebhookEvent::create(type: 'order.created', payload: '{"orderId":42}', id: 'evt_42');
$requestHeaders = (new HmacSha256Signer())->sign(
    event: $event,
    endpoint: new WebhookEndpoint(url: 'https://partner.example.com/webhook', secret: 'whsec_test_secret'),
    at: $clock->now(),
) + ['Content-Type' => 'application/json'];
$requestBody = $event->getPayload();

// --- the receiver -------------------------------------------------------------
$verifier = new HmacSha256Verifier(clock: $clock, toleranceSeconds: 300);
$guard = new ReplayGuard(new InMemoryNonceStorage());
// both the new secret and the one being retired: the sender may be on either
$secrets = new WebhookSecrets('whsec_new_secret', 'whsec_test_secret');

// Pass the raw body and the headers as they came — with PSR-7:
// $verifier->verify((string) $request->getBody(), $request->getHeaders(), $secrets)
$verified = $verifier->verify($requestBody, $requestHeaders, $secrets);

echo 'Signature valid: ' . ($verified !== null ? 'yes' : 'no') . "\n";

if ($verified !== null) {
    echo "Event ID:        {$verified->eventId}\n";
    echo 'Signed at:       ' . $verified->signedAt->format(DATE_ATOM) . "\n";

    // The event id is covered by the signature: use it as the nonce.
    $guard->accept($verified->eventId);
    echo "Nonce accepted — processing event\n";
}

echo "\nA tampered body:\n";
echo '  valid: ' . ($verifier->verify('{"orderId":43}', $requestHeaders, $secrets) !== null ? 'yes' : 'no') . "\n";

echo "\nThe same request again:\n";
$replayed = $verifier->verify($requestBody, $requestHeaders, $secrets);

if ($replayed !== null) {
    try {
        $guard->accept($replayed->eventId);
        echo "  accepted (should not happen)\n";
    } catch (\RuntimeException $e) {
        echo "  REPLAY BLOCKED: {$e->getMessage()}\n";
    }
}
