<?php

namespace App\Domain\Users\Gender;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\ModelFailed;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\People\Names\FillPersonNameForms;
use App\Domain\Users\Actions\RecordAccountGender;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Doplní účtu, který vstoupil do firmy, rod od modelu (#992, zakladatel 11. 11. 2026: „Model při
 * vstupu do firmy“). Stejný vzor jako tvary jména zákazníka ({@see FillPersonNameForms}):
 * fronta `assistant`, pokusy z konfigurace fronty, platí firma `$companyId`. Řemeslníka se na nic neptá.
 *
 * Model se nevolá, když není co doplnit: účet bez jména, účet s rodem (z dřívější firmy), nebo účet,
 * který ve firmě aktivní člen není (politika `user_company_select` ho nepustí). Když model rod ze
 * jména jistě nepozná, účet ho nedostane a mluví se o něm jako dosud. Zápis nepřepíše nic novějšího
 * ({@see RecordAccountGender}).
 */
final class FillAccountGender implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $companyId,
        public string $userId,
    ) {
        $this->onQueue('assistant');
    }

    /**
     * @throws ModelFailed
     */
    public function handle(AccountGenderAsk $ask, Actions $actions): void
    {
        $user = CompanyContext::run($this->companyId, fn () => User::query()->whereKey($this->userId)->first(['id', 'name', 'gender']));
        $name = TradesmanProfile::clean($user?->name);
        if ($user === null || $name === null || $user->gender !== null) {
            return;
        }
        $gender = CompanyContext::actingFor($this->companyId, fn () => $ask->ask($name));
        if ($gender !== null) {
            $actions->run(Actor::user($this->userId), new RecordAccountGender($gender->value, (string) $user->name));
        }
    }
}
