<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Examples;

use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookDispatcher;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookSigner;

/**
 * Example dispatcher over any PSR-18 client; `examples/dispatcher.php` wires it to `rasuvaeff/pinned-http-client`.
 *
 * What goes into `lastError` is fixed text: the status code, or "the request was not sent". The response body, the
 * exception message (a connection failure names the address that was tried) and the resolved address never get there,
 * because delivery-status APIs hand `lastError` back to whoever registered the endpoint.
 */
final readonly class HttpWebhookDispatcher implements WebhookDispatcher
{
    public const string NOT_SENT = 'Request not sent: refused by the network policy or the connection failed';

    public function __construct(
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private WebhookSigner $signer,
        private ClockInterface $clock,
    ) {}

    #[\Override]
    public function dispatch(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
    {
        $now = $this->clock->now();

        $request = $this->requestFactory
            ->createRequest('POST', $endpoint->getUrl())
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Webhook-Event', $event->getType())
            ->withBody($this->streamFactory->createStream($event->getPayload()));

        // the endpoint's own headers first: whatever the signer returns must win
        foreach ($endpoint->getHeaders() as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        // the signer owns the format — header names included; a retry is signed anew
        foreach ($this->signer->sign(event: $event, endpoint: $endpoint, at: $now) as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        try {
            $statusCode = $this->httpClient->sendRequest($request)->getStatusCode();
        } catch (ClientExceptionInterface) {
            return $delivery->withAttempt(at: $now, error: self::NOT_SENT);
        }

        if ($statusCode >= 200 && $statusCode < 300) {
            return $delivery
                ->withAttempt(at: $now)
                ->withStatus(status: WebhookDeliveryStatus::Delivered);
        }

        return $delivery->withAttempt(at: $now, error: 'HTTP ' . $statusCode);
    }
}
