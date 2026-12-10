<?php

namespace App\Http\Controllers\Company;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Subscriptions\Overview\AccountOverview;
use App\Http\Controllers\Controller;
use App\Http\Resources\Company\AccountOverviewResource;

final class AccountOverviewController extends Controller
{
    /**
     * Přehled účtu firmy pro obrazovku Účet (#1630): tarif, minuty měsíce, strop doplatku, útrata
     * modelu proti stropům, stav firmy a důvod úsporného režimu; řádek platby jen se zapnutými platbami.
     *
     * Čte každý uživatel firmy (role se nerozlišují); cizí firma je 404. Nic nezapisuje.
     *
     * @throws Rejection
     */
    public function __invoke(AccountOverview $overview): AccountOverviewResource
    {
        return new AccountOverviewResource($overview->of(Company::current()));
    }
}
