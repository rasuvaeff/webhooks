<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests\Support\Sim;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\Webhooks\HmacSha256Signer;

/**
 * The network and the receiver behind it: the receiver records what it takes
 * by event id, and answers 503 to the first POST of one event.
 */
final class ReceiverClient implements ClientInterface
{
    private bool $rejected = false;

    public function __construct(
        private readonly Faults $faults,
        private readonly EffectLedger $received,
        private readonly string $rejectsOnce,
    ) {}

    #[\Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->faults->around('post', function () use ($request): ResponseInterface {
            $id = $request->getHeaderLine(HmacSha256Signer::ID_HEADER);

            if ($id === $this->rejectsOnce && !$this->rejected) {
                $this->rejected = true;

                return new Response(503);
            }

            $this->received->record($id);

            return new Response(204);
        });
    }
}
