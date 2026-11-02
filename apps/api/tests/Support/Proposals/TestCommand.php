<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use Tests\Support\Akce\VratData;

/**
 * Odložený příkaz registrovaný jen v testu: `{"fail": true}` ho nechá odmítnout pevnou
 * hranicí, jinak provede prázdný příkaz s klíčem od exekutoru.
 */
final class TestCommand implements DeferredCommand
{
    /** @var list<ApprovedCommand> */
    public static array $executed = [];

    public function name(): string
    {
        return 'test_command';
    }

    public function validate(array $input): void
    {
        if (array_diff(array_keys($input), ['fail']) !== []) {
            throw new Rejection('invalid_payload', 'Testovací příkaz bere jen fail.');
        }
    }

    public function execute(ApprovedCommand $command): Result
    {
        self::$executed[] = $command;

        return app(Actions::class)->run($command->actor, ($command->input['fail'] ?? false) === true ? new RejectedByLimit : new VratData, $command->idempotencyKey);
    }
}
