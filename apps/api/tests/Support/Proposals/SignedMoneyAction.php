<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\RequiresSignature;

/**
 * Vnitřní akce peněžního odloženého příkazu v testu: bez platného podpisu souhlasu
 * se neprovede.
 */
final readonly class SignedMoneyAction implements RequiresSignature
{
    public function __construct(public string $message) {}

    public function signedMessage(Actor $actor): string
    {
        return $this->message;
    }

    public function handle(ActionContext $context): array
    {
        return ['charged' => true];
    }
}
