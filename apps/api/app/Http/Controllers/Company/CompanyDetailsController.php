<?php

namespace App\Http\Controllers\Company;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\BusinessRegister\RegisterSearch;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Company\Details\CompanyDetails;
use App\Http\Controllers\Controller;
use App\Http\Requests\Company\CompanyDetailsRequest;
use App\Http\Requests\Company\RegisterDetailsRequest;
use App\Http\Resources\Company\CompanyDetailsResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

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
     * Údaje server znovu načte z registru podle IČO, z klienta je nepřebírá. Subjekt, který
     * registr nevede, je odmítnutí `not_in_register`; registr, který neodpovídá,
     * `register_unavailable` (pak zbývají údaje řečené ručně). Zastaralá verze je 409.
     */
    #[Response(422, 'Neplatný vstup (`errors`), nebo odmítnutí s kódem (`code`).', type: 'array{message: string, errors: array<string, list<string>>}|array{code: string, message: string}')]
    #[Response(429, 'Příliš mnoho dotazů do registru (`rate_limited`).', type: 'array{code: string, message: string}')]
    public function fromRegister(RegisterDetailsRequest $request, RegisterSearch $search, Actions $actions, string $company): CompanyDetailsResource|JsonResponse
    {
        $details = CompanyDetails::fromRegister($search->registered($request->string('ico')->value()));

        return $this->confirm($actions, $company, $details, $request->integer('version'));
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
        return $this->confirm($actions, $company, $request->details(), $request->integer('version'));
    }

    private function confirm(Actions $actions, string $company, CompanyDetails $details, int $version): CompanyDetailsResource|JsonResponse
    {
        $result = $actions->run(Actor::tradesman($company, UserContext::active()), new ConfirmCompanyDetails($details, $version));

        return $result->ok() ? new CompanyDetailsResource(Company::current()) : ActionFailure::from($result);
    }
}
