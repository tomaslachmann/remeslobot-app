<?php

namespace App\Domain\Proposals\Commands\CorrectAccountNameForms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\People\Names\NameForms;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Users\Actions\CorrectAccountNameForms;

/**
 * Karta s tvary jména řemeslníka (#1651, UC-3): „říkej o mně Petr, ne pan Hájek“. Tvary (krátké jméno, iniciála a čtyři pády)
 * dodal model, kód je jen ukládá ({@see CorrectAccountNameForms}, ADR 0041). Čí jméno to je, ve vstupu není: jde to za člena,
 * který kartu schválil (`Actor::user`), takže cizí jméno karta změnit nemůže. Jméno účtu a tvary jmen lidí se nemění.
 * Bez podpisu zařízení, jako ostatní operace seznámení (zakladatel 25. 11. 2026).
 */
final readonly class CorrectAccountNameFormsCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'correct_account_name_forms';

    public function __construct(private Actions $actions) {}

    /**
     * @param  array<array-key, mixed>  $forms  tvary od modelu ({@see NameForms::toArray()})
     * @return array<string, mixed>
     *
     * @throws Rejection tvary nejsou úplné
     */
    public static function input(array $forms): array
    {
        return NameForms::forAction($forms, '')->toArray();
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'tvary jména';
    }

    public function text(array $input): ?string
    {
        try {
            $forms = self::forms($input);
        } catch (Rejection) {
            return null;
        }

        return sprintf('Jméno v textech: %s (%s)?', $forms->shortName, implode(', ', $forms->cases));
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        self::forms($input);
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
        try {
            $forms = self::forms($command->input);
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->actions->run($actor, new CorrectAccountNameForms($forms->toArray()), $command->idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection vstup nemá platný tvar
     */
    private static function forms(array $input): NameForms
    {
        PayloadFields::only($input, array_keys(NameForms::schemaProperties()), [], 'invalid_payload');

        return NameForms::forAction($input, '');
    }
}
