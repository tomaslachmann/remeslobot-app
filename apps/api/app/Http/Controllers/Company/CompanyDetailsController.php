<?php

namespace App\Http\Controllers\Company;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\InvalidIco;
use App\Domain\BusinessRegister\RegisterRejected;
use App\Domain\BusinessRegister\RegisterSearch;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Details\CompanyDetails;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ActForCompany;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Company\CompanyDetailsRequest;
use App\Http\Requests\Company\RegisterDetailsRequest;
use App\Http\Resources\Company\CompanyDetailsResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;

final class CompanyDetailsController extends Controller
{
    /**
     * Údaje firmy na dokladech, verze pro jejich změnu a bankovní účty firmy.
     *
     * Účty jsou jen ke čtení: číslo, IBAN a který je výchozí (výchozí první). Přidat účet nebo změnit výchozí jde
     * jen přes Báru a kartu s podpisem. Číst smí každý uživatel firmy; cizí firma je 404.
     */
    public function show(): CompanyDetailsResource
    {
        return new CompanyDetailsResource(Company::current(), BankAccount::listed());
    }

    /**
     * Potvrdí údaje firmy podle subjektu, který řemeslník vybral z registru.
     *
     * Údaje server znovu načte z registru podle IČO, z klienta je nepřebírá; na registr čeká
     * mimo transakci. Smí jen vlastník (`owner_required`, ověří se před dotazem do registru).
     * Subjekt, který registr nevede, je odmítnutí `not_in_register`, zaniklý `business_ceased`
     * a registr, který neodpovídá, `register_unavailable`: pak zbývají údaje řečené ručně.
     * Subjekt, který by firmě změnil IČO (i nic → IČO) nebo plátcovství DPH, je `signature_required`:
     * taková změna jde jen přes kartu s podpisem.
     * Zastaralá verze je 409. Opakování hotového požadavku se stejným `Idempotency-Key` (stejné
     * IČO a verze) se registru neptá a údaje znovu nezapíše; úspěšné vrátí aktuální údaje firmy,
     * které mezitím mohl změnit jiný telefon, a konflikt vrátí znovu 409.
     *
     * @throws Rejection|InvalidIco|RegisterRejected
     */
    public function fromRegister(RegisterDetailsRequest $request, RegisterSearch $search, Actions $actions, string $company): CompanyDetailsResource|JsonResponse
    {
        CompanyRoles::requireOwnerRole(ActForCompany::role($request));
        $ico = Ico::parse($request->string('ico')->value());
        $version = $request->integer('version');
        $key = RequireIdempotencyKey::key($request);
        $completed = $actions->completedWith(self::actor($request, $company), ConfirmCompanyDetails::class, $key, ConfirmCompanyDetails::fromRegisterInput($ico, $version));
        if ($completed !== null) {
            if ($completed->outcome === Outcome::Conflict) {
                return ActionFailure::replayed(ConfirmCompanyDetails::class, $completed);
            }
            if (! $completed->ok()) {
                throw ActionFailure::rejection($completed);
            }

            return self::current($company);
        }
        $details = CompanyDetails::fromRegister($search->registered($ico->value));

        return $this->confirm($request, $actions, $company, $details, $version, $key);
    }

    /**
     * Potvrdí údaje firmy, které řemeslník řekl sám (nenašel se, nová živnost, registr neodpovídá).
     *
     * IČO je nepovinné a registr se na ně neptá, ověří se jen tvar a kontrolní číslice.
     * Změna IČO (i nic → IČO, i jeho vynechání) nebo plátcovství DPH je `signature_required`: jde jen
     * přes kartu s podpisem, ostatní údaje trasa mění.
     * Zastaralá verze je 409. Opakování se stejným `Idempotency-Key` údaje znovu nezapíše
     * a vrátí aktuální údaje firmy, které mezitím mohl změnit jiný telefon.
     *
     * @throws InvalidIco
     */
    public function update(CompanyDetailsRequest $request, Actions $actions, string $company): CompanyDetailsResource|JsonResponse
    {
        return $this->confirm($request, $actions, $company, $request->details(), $request->integer('version'), RequireIdempotencyKey::key($request));
    }

    /** Akce otevře vlastní transakci; firmu pro odpověď načte `run()` (vnoření téže firmy jde). */
    private function confirm(Request $request, Actions $actions, string $company, CompanyDetails $details, int $version, string $key): CompanyDetailsResource|JsonResponse
    {
        $action = new ConfirmCompanyDetails($details, $version);
        $result = $actions->run(self::actor($request, $company), $action, $key);

        return $result->ok() ? self::current($company) : ActionFailure::from($action, $result);
    }

    private static function actor(Request $request, string $company): Actor
    {
        $userId = $request->user()?->getAuthIdentifier();

        return Actor::tradesman($company, is_string($userId) ? $userId : throw new LogicException('Uživatele ověřuje middleware user.'));
    }

    /** Aktuální údaje firmy pro odpověď, čtené v jejím kontextu. */
    private static function current(string $company): CompanyDetailsResource
    {
        [$details, $accounts] = CompanyContext::run(strtolower($company), fn () => [Company::current(), BankAccount::listed()]);

        return new CompanyDetailsResource($details, $accounts);
    }
}
