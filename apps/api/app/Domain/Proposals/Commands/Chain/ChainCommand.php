<?php

namespace App\Domain\Proposals\Commands\Chain;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\StepwiseCommand;
use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use LogicException;

/**
 * Řetěz kroků schválení (#352, rozhodnutí orchestrátora 22. 11. 2026, D7): `{"steps": [{"type": …, "input": {…}}, …]}`,
 * dva odložené příkazy z registru v pořadí, ve kterém se po souhlasu provedou. Řemeslník schvaluje celý řetěz
 * a exekutor ({@see ProposalExecutor}) provede kroky po jednom, každý ve vlastní transakci. Na prvním selhání
 * skončí: dřívější kroky platí a návrh je `failed`. Pořadí volí ten, kdo kartu skládá, tak, aby selhání
 * pozdějšího kroku nikoho nenechalo hůř, než byl.
 *
 * Krok je běžný odložený příkaz: zvolí si aktéra a provede se svou akcí. Řetěz v řetězu ani krok s podpisem
 * zařízení se nepřijme (podpis patří k celému návrhu, ne ke kroku).
 */
final readonly class ChainCommand implements StepwiseCommand
{
    public const string NAME = 'chain';

    public const int STEPS = 2;

    private const string CODE = 'invalid_payload';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['steps'], [], self::CODE);
        $steps = $input['steps'];
        if (! is_array($steps) || ! array_is_list($steps) || count($steps) !== self::STEPS) {
            throw new Rejection(self::CODE, 'Řetěz má právě '.self::STEPS.' kroky.');
        }
        foreach ($steps as $step) {
            $call = self::call($step);
            // Registr se čte až tady: řetěz je sám v registru příkazů.
            $command = app(DeferredCommands::class)->find($call->name)
                ?? throw new Rejection(self::CODE, "Odložený příkaz {$call->name} neexistuje.");
            if ($command instanceof StepwiseCommand || $command->requiresSignature()) {
                throw new Rejection(self::CODE, 'Krokem řetězu nemůže být další řetěz ani příkaz s podpisem.');
            }
            $command->validate($call->input, $subject);
        }
    }

    public function steps(array $input): array
    {
        /** @var non-empty-list<mixed> $steps ověřený vstup */
        $steps = $input['steps'];

        return array_map(function (mixed $step): CommandCall {
            try {
                return self::call($step);
            } catch (Rejection $rejection) {
                throw new LogicException("Krok řetězu neprošel ověřením při vzniku návrhu: {$rejection->getMessage()}", previous: $rejection);
            }
        }, $steps);
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    /** Řetěz za nikoho neběží: aktéra volí každý krok sám. */
    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::system($command->companyId);
    }

    /** Řetěz se sám neprovádí, kroky provádí exekutor po jednom; přímé provedení se odmítne (fail-closed). */
    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return new Result(Outcome::Rejected, null, ['code' => 'stepwise_command'], 'Řetěz provádí exekutor po krocích.');
    }

    /** @throws Rejection */
    private static function call(mixed $step): CommandCall
    {
        /** @var array<string, mixed> $fields */
        $fields = is_array($step) ? $step : [];
        PayloadFields::only($fields, ['type', 'input'], [], self::CODE);

        return new CommandCall(PayloadFields::text($fields, 'type', self::CODE), PayloadFields::object($fields, 'input', self::CODE));
    }
}
