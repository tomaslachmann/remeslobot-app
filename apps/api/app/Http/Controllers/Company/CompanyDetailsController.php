<?php

namespace App\Http\Controllers\Company;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\BusinessRegister\RegisterSearch;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Details\CompanyDetails;
use App\Domain\Company\MembershipRole;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ActForCompany;
use App\Http\Requests\Company\CompanyDetailsRequest;
use App\Http\Requests\Company\RegisterDetailsRequest;
use App\Http\Resources\Company\CompanyDetailsResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\CompanyContext;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;

final class CompanyDetailsController extends Controller
{
    /**
     * Údaje firmy na dokladech a verze pro jejich změnu.
     */
    public function show(): CompanyDetailsResource
    {
        return new CompanyDetailsResource(Company::current());
    }

    /**
     * Potvrdí údaje firmy podle subjektu, který řemeslník vybral z registru.
     *
     * Údaje server znovu načte z registru podle IČO, z klienta je nepřebírá; na registr čeká
     * mimo transakci. Smí jen vlastník (`owner_required`, ověří se před dotazem do registru).
     * Subjekt, který registr nevede, je odmítnutí `not_in_register`, zaniklý `business_ceased`
     * a registr, který neodpovídá, `register_unavailable`: pak zbývají údaje řečené ručně.
     * Zastaralá verze je 409.
     */
    #[Response(422, 'Neplatný vstup (`errors`), nebo odmítnutí s kódem (`code`).', type: 'array{message: string, errors: array<string, list<string>>}|array{code: string, message: string}')]
    #[Response(429, 'Příliš mnoho dotazů do registru (`rate_limited`).', type: 'array{message: string, code: string, retry_after: int|null}')]
    public function fromRegister(RegisterDetailsRequest $request, RegisterSearch $search, Actions $actions, string $company): CompanyDetailsResource|JsonResponse
    {
        $role = $request->attributes->get(ActForCompany::ROLE);
        CompanyRoles::requireOwnerRole($role instanceof MembershipRole ? $role : null);
        $details = CompanyDetails::fromRegister($search->registered($request->string('ico')->value()));

        return $this->confirm($request, $actions, $company, $details, $request->integer('version'));
    }

    /**
     * Potvrdí údaje firmy, které řemeslník řekl sám (nenašel se, nová živnost, registr neodpovídá).
     *
     * IČO je nepovinné a registr se na ně neptá, ověří se jen tvar a kontrolní číslice.
     * Zastaralá verze je 409.
     */
    #[Response(422, 'Neplatný vstup (`errors`), nebo odmítnutí s kódem (`code`).', type: 'array{message: string, errors: array<string, list<string>>}|array{code: string, message: string}')]
    public function update(CompanyDetailsRequest $request, Actions $actions, string $company): CompanyDetailsResource|JsonResponse
    {
        return $this->confirm($request, $actions, $company, $request->details(), $request->integer('version'));
    }

    /** Akce otevře vlastní transakci; firmu pro odpověď načte `run()` (vnoření téže firmy jde). */
    private function confirm(Request $request, Actions $actions, string $company, CompanyDetails $details, int $version): CompanyDetailsResource|JsonResponse
    {
        $userId = $request->user()?->getAuthIdentifier();
        $actor = Actor::tradesman($company, is_string($userId) ? $userId : throw new LogicException('Uživatele ověřuje middleware user.'));
        $result = $actions->run($actor, new ConfirmCompanyDetails($details, $version));

        return $result->ok()
            ? new CompanyDetailsResource(CompanyContext::run(strtolower($company), fn () => Company::current()))
            : ActionFailure::from($result);
    }
}
