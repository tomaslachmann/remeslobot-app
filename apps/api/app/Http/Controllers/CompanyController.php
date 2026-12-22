<?php

namespace App\Http\Controllers;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\CompanyAssistant;
use App\Domain\Users\CompanyMembership;
use App\Http\Middleware\ActForCompany;
use App\Http\Resources\CompanyMembershipResource;
use Illuminate\Http\Request;
use LogicException;

final class CompanyController extends Controller
{
    /**
     * Firma, ve které má přihlášený uživatel aktivní členství, jeho role v ní, časové pásmo firmy a parťák firmy.
     */
    public function show(Request $request): CompanyMembershipResource
    {
        $company = Company::current();

        return new CompanyMembershipResource(new CompanyMembership(
            $company->id, $company->name, ActForCompany::role($request) ?? throw new LogicException('Roli ve firmě ověřuje middleware company.'),
            $company->timezone,
            CompanyAssistant::of($company->id),
        ));
    }
}
