<?php

namespace App\Domain\Proposals\Commands\SetTradesmanSalutation;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\SetTradesmanSalutation;
use App\Domain\People\Names\NameForms;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „říkej mi Pepo“ (#1651, UC-3): jak parťák oslovuje řemeslníka v rozhovoru s ním. Čí oslovení to je, ve vstupu není:
 * zapíše ho člen, který kartu schválil ({@see SetTradesmanSalutation}). Bez podpisu zařízení (zakladatel 25. 11. 2026).
 * Prázdné oslovení ho zruší (zpátky jméno účtu). Texty zákazníkům se nemění.
 */
final readonly class SetTradesmanSalutationCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'set_tradesman_salutation';

    private const array FIELDS = ['salutation'];

    public function __construct(private Actions $actions) {}

    /** @return array<string, mixed> */
    public static function input(string $salutation): array
    {
        return ['salutation' => trim($salutation)];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'oslovení v rozhovoru';
    }

    public function text(array $input): ?string
    {
        try {
            $salutation = self::salutation($input);

            return $salutation === '' ? 'Oslovovat v rozhovoru zase jménem?' : sprintf('Oslovovat v rozhovoru „%s“?', $salutation);
        } catch (Rejection) {
            return null;
        }
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        self::salutation($input);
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
        try {
            $salutation = self::salutation($command->input);
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->actions->run($actor, new SetTradesmanSalutation($salutation), $command->idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection vstup nemá platný tvar
     */
    private static function salutation(array $input): string
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
        $salutation = is_string($input['salutation']) ? trim($input['salutation']) : null;

        return $salutation !== null && NameForms::salutationAllowed($salutation) ? $salutation : throw new Rejection('invalid_payload', 'Oslovení musí být krátké a bez řídicích znaků (prázdné ho zruší).');
    }
}
