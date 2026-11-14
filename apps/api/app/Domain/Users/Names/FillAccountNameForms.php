<?php

namespace App\Domain\Users\Names;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\ModelFailed;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\People\Names\FillPersonNameForms;
use App\Domain\People\Names\PersonNameAsk;
use App\Domain\People\PersonKind;
use App\Domain\Users\Actions\RecordAccountNameForms;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Navrhne účtu, který vstoupil do firmy, krátké jméno, iniciálu a pády jména (#1060). Stejný vzor
 * jako tvary jména zákazníka ({@see FillPersonNameForms}) a stejná otázka na model ({@see PersonNameAsk},
 * člen firmy je osoba): fronta `assistant`, pokusy z konfigurace fronty, platí firma `$companyId`.
 * Po vyčerpání pokusů tvary chybí a řemeslník je doplní v Nastavení.
 *
 * Model se nevolá, když není co doplnit: účet bez jména, nebo s tvary (opravil je v Nastavení, nebo
 * je má z dřívější firmy), a účet, který ve firmě aktivní člen není (politika `user_company_select`
 * ho nepustí). Zápis nepřepíše nic novějšího ({@see RecordAccountNameForms}).
 */
final class FillAccountNameForms implements ShouldQueue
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
    public function handle(PersonNameAsk $ask, Actions $actions): void
    {
        $user = CompanyContext::run($this->companyId, fn () => User::query()->whereKey($this->userId)->first(['id', 'name', 'short_name']));
        $name = TradesmanProfile::clean($user?->name);
        if ($user === null || $name === null || $user->short_name !== null) {
            return;
        }
        $forms = CompanyContext::actingFor($this->companyId, fn () => $ask->ask($name, PersonKind::Individual))
            ?? throw new RuntimeException('Model vrátil tvary jména mimo tvar.');

        $actions->run(Actor::user($this->userId), new RecordAccountNameForms($forms->toArray(), (string) $user->name));
    }
}
