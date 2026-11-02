<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Odložený příkaz registrovaný jen v testu, který mění částku pro zákazníka: souhlas s ním
 * musí podepsat zařízení, ať volající žádá cokoli. Běží za řemeslníka, který souhlasil,
 * a vnitřní akce ověří podpis souhlasu.
 */
final class MoneyCommand implements DeferredCommand
{
    public function name(): string
    {
        return 'test_money';
    }

    public function validate(array $input, SubjectRef $subject): void {}

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return app(Actions::class)->run($actor, new SignedMoneyAction($command->signedMessage()), $command->idempotencyKey, $command->signature);
    }
}
