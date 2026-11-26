<?php

namespace App\Domain\Proposals\Commands\SetMemberWorkingHours;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Calendar\Actions\SetMemberWorkingHours;
use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Calendar\WorkingWeek;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\SetCompanyWorkingHours\SetCompanyWorkingHoursCommand;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Nastavit vlastní pracovní dobu?“ (#1644): doba jen pro řemeslníka, který ji řekl, nahradí firemní
 * ({@see SetMemberWorkingHours}). Čí doba to je, ve vstupu není: zapíše ji člen, který kartu schválil, takže cizí
 * dobu karta změnit nemůže. Jinak jako {@see SetCompanyWorkingHoursCommand}:
 * celý výsledný týden, verze vlastní doby, kterou Bára viděla (`null` = člen ji dosud nemá), bez podpisu.
 */
final readonly class SetMemberWorkingHoursCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'set_member_working_hours';

    private const array FIELDS = ['expected_version', 'working_hours'];

    public function __construct(private Actions $actions) {}

    /**
     * @param  array<int, list<array{string, string}>>  $week
     * @return array<string, mixed>
     */
    public static function input(?int $version, array $week): array
    {
        return ['expected_version' => $version, 'working_hours' => $week];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'vlastní pracovní doba';
    }

    public function text(array $input): ?string
    {
        try {
            return 'Nastavit tvou vlastní pracovní dobu, firemní nahradí? '.self::week($input)->text().'.';
        } catch (Rejection) {
            return null;
        }
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        if (self::week($input)->isEmpty()) {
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
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }
        $version = $command->input['expected_version'];

        return $this->actions->run($actor, new SetMemberWorkingHours($command->approvedBy, $week->toArray(), is_int($version) ? $version : null), $command->idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection vstup nemá platný tvar
     * @throws InvalidCalendarSettings
     */
    private static function week(array $input): WorkingWeek
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');

        return WorkingWeek::ofCard(Company::current()->timezone, $input);
    }
}
