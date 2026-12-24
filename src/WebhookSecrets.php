<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks;

use InvalidArgumentException;

/**
 * The secrets an endpoint's webhooks are signed with: the current one first,
 * then the ones still accepted while a rotation is under way.
 *
 * A sender signs with every secret it holds, a receiver accepts a signature
 * made with any of them, so a key is rotated without a window in which
 * deliveries fail: add the new secret in front, wait until the other side has
 * it, drop the old one.
 *
 * @api
 */
final readonly class WebhookSecrets
{
    /** @var non-empty-list<non-empty-string> */
    private array $secrets;

    /**
     * @param string $current the secret new signatures are made with
     * @param string ...$previous secrets still valid during a rotation, newest first
     */
    public function __construct(
        #[\SensitiveParameter]
        string $current,
        #[\SensitiveParameter]
        string ...$previous,
    ) {
        if ($current === '') {
            throw new InvalidArgumentException('Secret must not be empty');
        }

        $secrets = [$current];

        foreach ($previous as $secret) {
            if ($secret === '') {
                throw new InvalidArgumentException('Secret must not be empty');
            }

            if (!\in_array($secret, $secrets, strict: true)) {
                $secrets[] = $secret;
            }
        }

        $this->secrets = $secrets;
    }

    /**
     * @return non-empty-string
     */
    public function current(): string
    {
        return $this->secrets[0];
    }

    /**
     * @return non-empty-list<non-empty-string> the current secret first
     */
    public function all(): array
    {
        return $this->secrets;
    }

    /**
     * Keeps the secrets out of `var_dump()` and of debuggers that honour it.
     *
     * @return array{secrets: string}
     */
    public function __debugInfo(): array
    {
        return ['secrets' => \sprintf('*** (%d)', \count($this->secrets))];
    }
}
