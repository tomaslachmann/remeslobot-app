<?php

namespace App\Domain\Proposals\Commands\SetCompanyWorkingHours;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\WorkingWeek;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Nastavit pracovní dobu firmy?“ (#1644): týden, který řemeslník řekl Báře, zapíše až jeho souhlas
 * ({@see SetCalendarSettings}). Návrh zakládá nástroj `propose_working_hours`. Vstup nese celý výsledný týden, verzi
 * nastavení, kterou Bára viděla (`null` = první nastavení), a délku zaměření, která se nemění; novější zápis jinde
 * proto zastaralou kartu nepřepíše, skončí konfliktem. Podpis zařízení příkaz nechce (zakladatel 25. 11. 2026:
 * žádná operace seznámení nechce podpis).
 */
final readonly class SetCompanyWorkingHoursCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'set_company_working_hours';

    private const array FIELDS = ['expected_version', 'survey_minutes', 'working_hours'];

    public function __construct(private Actions $actions) {}

    /**
     * @param  array<int, list<array{string, string}>>  $week
     * @return array<string, mixed>
     */
    public static function input(?int $version, int $surveyMinutes, array $week): array
    {
        return ['expected_version' => $version, 'survey_minutes' => $surveyMinutes, 'working_hours' => $week];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'pracovní doba firmy';
    }

    public function text(array $input): ?string
    {
        try {
            return 'Nastavit pracovní dobu firmy? '.self::week($input)->text().'.';
        } catch (Rejection) {
            return null;
        }
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        $week = self::week($input);
        if ($week->isEmpty()) {
            throw new Rejection('empty_working_hours', 'Pracovní doba bez jediného dne se nenastavuje; dny, kdy řemeslník nepracuje, se jen vynechají.');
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
        try {
            $week = self::week($command->input);
            $minutes = PayloadFields::count($command->input, 'survey_minutes', 'invalid_payload');
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }
        $version = $command->input['expected_version'];

        return $this->actions->run($actor, new SetCalendarSettings($week->toArray(), $minutes, is_int($version) ? $version : null), $command->idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection vstup nemá platný tvar
     */
    private static function week(array $input): WorkingWeek
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
        if (PayloadFields::count($input, 'survey_minutes', 'invalid_payload') < 1) {
            throw new Rejection('invalid_payload', 'Pole survey_minutes musí být kladné.');
        }

        return WorkingWeek::ofCard(Company::current()->timezone, $input);
    }
}
