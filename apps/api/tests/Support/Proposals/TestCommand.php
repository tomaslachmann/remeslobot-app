<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use RuntimeException;
use Tests\Support\Actions\LockCompany;
use Tests\Support\Actions\ReturnData;

/**
 * Odložený příkaz registrovaný jen v testu, za řemeslníka, který souhlasil: `{"fail": true}`
 * ho nechá odmítnout akcí, `{"no_reason": true}` vrátí odmítnutí bez důvodu a bez záznamu příkazu,
 * `{"throw_once": true}` při prvním provedení vyhodí výjimku (porušení kontraktu), `{"lookup_missing": true}` vyhodí
 * `ModelNotFoundException` mimo akci (chyba programu, ne zmizelý agregát akce, #1874), `{"missing_aggregate": true}`
 * pustí akci nad firmou {@see self::MISSING_COMPANY}, která neexistuje (zmizelý agregát akce), jinak provede prázdný příkaz s klíčem od exekutoru.
 */
final class TestCommand implements LabelsKind
{
    /** @var list<array{actor: Actor, command: ApprovedCommand}> */
    public static array $executed = [];

    public static bool $thrown = false;

    public const string MISSING_COMPANY = '00000000-0000-4000-8000-000000001874';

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
        if (array_diff(array_keys($input), ['fail', 'no_reason', 'throw_once', 'lookup_missing', 'missing_aggregate']) !== []) {
            throw new Rejection('invalid_payload', 'Testovací příkaz bere jen fail, no_reason, throw_once, lookup_missing a missing_aggregate.');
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

        if (($command->input['lookup_missing'] ?? false) === true) {
            throw (new ModelNotFoundException)->setModel(Company::class, [$command->companyId]);
        }
        if (($command->input['missing_aggregate'] ?? false) === true) {
            return app(Actions::class)->run($actor, new LockCompany(self::MISSING_COMPANY), $command->idempotencyKey);
        }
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
