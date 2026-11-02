<?php

namespace App\Http\Controllers;

use App\Domain\Company\Company;
use App\Domain\Company\OwnMemberships;
use App\Domain\Users\CompanyMembership;
use App\Http\Resources\CompanyMembershipResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class CompanyController extends Controller
{
    /**
     * Firma, ve které má přihlášený uživatel aktivní členství, a jeho role v ní.
     */
    public function show(): CompanyMembershipResource
    {
        $company = Company::current();
        $role = OwnMemberships::roleIn($company->id) ?? throw new NotFoundHttpException;

        return new CompanyMembershipResource(new CompanyMembership($company->id, $company->name, $role));
    }
}
