<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use RuntimeException;
use Tests\Support\Actions\ReturnData;

/**
 * Odložený příkaz registrovaný jen v testu, za řemeslníka, který souhlasil: `{"fail": true}`
 * ho nechá odmítnout akcí, `{"no_reason": true}` vrátí odmítnutí bez důvodu a bez záznamu příkazu,
 * `{"throw_once": true}` při prvním provedení vyhodí výjimku (porušení kontraktu), jinak provede prázdný příkaz s klíčem od exekutoru. Smí být krokem řetězu.
 */
final class TestCommand implements ChainableCommand, LabelsKind
{
    /** @var list<array{actor: Actor, command: ApprovedCommand}> */
    public static array $executed = [];

    public static bool $thrown = false;

    public function name(): string
    {
        return 'test_command';
    }

    public function kindLabel(): string
    {
        return 'testovací příkaz';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        if (array_diff(array_keys($input), ['fail', 'no_reason', 'throw_once']) !== []) {
            throw new Rejection('invalid_payload', 'Testovací příkaz bere jen fail, no_reason a throw_once.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        self::$executed[] = ['actor' => $actor, 'command' => $command];

        if (($command->input['no_reason'] ?? false) === true) {
            return new Result(Outcome::Rejected, null);
        }
        $result = app(Actions::class)->run($actor, ($command->input['fail'] ?? false) === true ? new RejectedByLimit : new ReturnData, $command->idempotencyKey);

        if (($command->input['throw_once'] ?? false) === true && ! self::$thrown) {
            self::$thrown = true;

            throw new RuntimeException('Testovací příkaz selhal výjimkou.');
        }

        return $result;
    }
}
