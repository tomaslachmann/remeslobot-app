<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use Tests\Support\Actions\UpdateUserName;

/**
 * Odložený příkaz registrovaný jen v testu nad daty uživatele: přejmenuje řemeslníka, který
 * souhlasil, za něj samotného (`Actor::user`), ne za firmu.
 */
final class RenameUserCommand implements LabelsKind
{
    public function name(): string
    {
        return 'test_rename_user';
    }

    public function kindLabel(): string
    {
        return 'přejmenování uživatele';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        if (array_keys($input) !== ['name'] || ! is_string($input['name'])) {
            throw new Rejection('invalid_payload', 'Přejmenování bere jen jméno.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::user($command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return app(Actions::class)->run($actor, new UpdateUserName($command->approvedBy, (string) $command->input['name']), $command->idempotencyKey);
    }
}
