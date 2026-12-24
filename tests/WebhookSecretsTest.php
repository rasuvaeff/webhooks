<?php

declare(strict_types=1);

namespace Rasuvaeff\Webhooks\Tests;

use InvalidArgumentException;
use Rasuvaeff\Webhooks\WebhookSecrets;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(WebhookSecrets::class)]
final class WebhookSecretsTest
{
    public function aSingleSecretIsTheCurrentOne(): void
    {
        $secrets = new WebhookSecrets('whsec_only');

        Assert::same($secrets->current(), 'whsec_only');
        Assert::same($secrets->all(), ['whsec_only']);
    }

    public function theCurrentSecretComesFirstThenThePreviousOnesInOrder(): void
    {
        $secrets = new WebhookSecrets('new', 'old', 'older');

        Assert::same($secrets->current(), 'new');
        Assert::same($secrets->all(), ['new', 'old', 'older']);
    }

    public function aSecretListedTwiceIsKeptOnceAtItsFirstPosition(): void
    {
        Assert::same((new WebhookSecrets('new', 'old', 'new', 'old', 'older'))->all(), ['new', 'old', 'older']);
    }

    public function previousSecretsMayBePassedByName(): void
    {
        // a spread of a string-keyed array must not leak its keys into all()
        Assert::same((new WebhookSecrets('new', ...['a' => 'old']))->all(), ['new', 'old']);
    }

    /**
     * @param non-empty-list<string> $secrets
     */
    #[DataProvider('emptySecretProvider')]
    public function rejectsAnEmptySecretWhereverItIs(array $secrets): void
    {
        $thrown = null;

        try {
            new WebhookSecrets(...$secrets);
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'Secret must not be empty');
    }

    public static function emptySecretProvider(): iterable
    {
        yield 'the current one' => [['']];
        yield 'the current one, with a previous' => [['', 'old']];
        yield 'a previous one' => [['new', '']];
        yield 'the last previous one' => [['new', 'old', '']];
    }

    public function debugOutputDoesNotShowTheSecrets(): void
    {
        $secrets = new WebhookSecrets('whsec_super_secret', 'whsec_previous');

        Assert::same($secrets->__debugInfo(), ['secrets' => '*** (2)']);

        ob_start();
        var_dump($secrets);
        $dump = (string) ob_get_clean();

        Assert::string($dump)->notContains('whsec_super_secret');
        Assert::string($dump)->notContains('whsec_previous');
    }
}
