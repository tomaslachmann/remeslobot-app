<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Subjects\SubjectRef;
use Tests\Support\Proposals;

/**
 * Krok příkazu v řetězu jen pro test (#352): chová se jako {@see TestCommand} (stejný vstup, záznam v
 * `TestCommand::$executed`), ale do řetězu se hlásí a jinou schopnost nemá. TestCommand sám má popis druhu,
 * který by se v řetězu ztratil, takže ho řetěz odmítne.
 */
final class ChainStepCommand implements ChainableCommand
{
    public const string NAME = 'test_chain_step';

    /** Zaregistruje krok vedle testovacích modulů ({@see Proposals::registerTestModules()}). */
    public static function register(): void
    {
        app()->tag([self::class], ProposalsServiceProvider::COMMANDS);
        app()->forgetInstance(DeferredCommands::class);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        (new TestCommand)->validate($input, $subject);
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return (new TestCommand)->actor($command);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return (new TestCommand)->execute($actor, $command);
    }
}
