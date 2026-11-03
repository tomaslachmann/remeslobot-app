<?php

namespace App\Http\Controllers;

use App\Domain\Company\Company;
use App\Domain\Company\MembershipRole;
use App\Domain\Users\CompanyMembership;
use App\Http\Middleware\ActForCompany;
use App\Http\Resources\CompanyMembershipResource;
use Illuminate\Http\Request;
use LogicException;

final class CompanyController extends Controller
{
    /**
     * Firma, ve které má přihlášený uživatel aktivní členství, a jeho role v ní.
     */
    public function show(Request $request): CompanyMembershipResource
    {
        $company = Company::current();
        $role = $request->attributes->get(ActForCompany::ROLE);

        return new CompanyMembershipResource(new CompanyMembership(
            $company->id, $company->name, $role instanceof MembershipRole ? $role : throw new LogicException('Roli ve firmě ověřuje middleware company.'),
        ));
    }
}
