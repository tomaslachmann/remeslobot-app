<?php

namespace App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\Recheck;

use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\BusinessRegister\InvalidIco;
use App\Domain\BusinessRegister\RegisterRejected;
use App\Domain\BusinessRegister\RegisterSearch;
use App\Domain\Company\Company;
use App\Domain\Company\Details\DetailsSource;
use App\Domain\Company\Membership;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\SetCompanyDetailsFromRegisterCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Tenancy\CompanyContext;

/**
 * Nová živnost se později znovu dohledá v registru (#209, zakladatel 3. 11. 2026: „Ano, samostatný ticket“). Firmě,
 * jejíž údaje řekl řemeslník sám i s IČO a která subjekt z registru nikdy nepřevzala, nabídne převzetí kartou
 * „Převzít údaje firmy z registru?“ ({@see SetCompanyDetailsFromRegisterCommand}), jakmile registr její IČO vede.
 * Sama nic nezapíše: údaje se změní až souhlasem vlastníka, se stejnou kartou, podpisem a zápisem jako u karty od Báry.
 *
 * Kartu dostane nejstarší vlastník firmy do svého rozhovoru. Nabídka je jedna na jedno potvrzení ručních údajů (klíč
 * z IČO a okamžiku potvrzení): zamítnutou kartu další běh znovu nezaloží.
 */
final readonly class RegisterRecheck
{
    public function __construct(private RegisterSearch $register, private Proposals $proposals) {}

    /**
     * Zeptá se registru na IČO firmy a nabídne převzetí. `true`, když karta vznikla nebo už existuje.
     *
     * @throws RegisterRejected registr neodpovídá ({@see RegisterRejected::UNAVAILABLE}); volající dávku ukončí
     */
    public function offer(string $companyId): bool
    {
        $pending = CompanyContext::run($companyId, fn (): ?array => self::pending(Company::current()));
        if ($pending === null) {
            return false;
        }
        [$ico, $version, $owner, $key] = $pending;

        // Na registr se čeká mimo transakci firmy.
        try {
            $business = $this->register->registered($ico);
        } catch (RegisterRejected $rejected) {
            return $rejected->reasonCode === RegisterRejected::UNAVAILABLE ? throw $rejected : false;
        } catch (InvalidIco) {
            return false;
        }

        $payload = ['command' => ['type' => SetCompanyDetailsFromRegisterCommand::NAME, 'input' => SetCompanyDetailsFromRegisterCommand::input($version, $business)]];
        try {
            return $this->proposals->raise(Actor::assistantFor($companyId, $owner), new RaiseProposal(ApprovalType::NAME, ConversationSubject::NAME, $owner, $payload, $key))->ok();
        } catch (IdempotencyKeyConflict) {
            // Nabídka k tomuto potvrzení už vznikla nad jinými údaji (registr nebo verze firmy se mezitím změnily).
            return true;
        }
    }

    /**
     * Co je k nabídce potřeba, čtené v kontextu firmy: IČO, verze firmy, vlastník a klíč nabídky. `null`, když firma na
     * registr nečeká (údaje má z registru, nemá IČO, subjekt z registru už jednou převzala) nebo nemá vlastníka.
     *
     * @return array{string, int, string, string}|null
     */
    private static function pending(Company $company): ?array
    {
        $owner = Membership::eldestOwner($company->id);
        $waits = $company->details_source === DetailsSource::Manual && $company->ico !== null && $company->legal_form === null
            && $company->legal_form_name === null && $company->details_confirmed_at !== null;

        return $waits && $owner !== null
            ? [$company->ico, $company->version, $owner, "register-recheck:{$company->ico}:{$company->details_confirmed_at->getTimestamp()}"]
            : null;
    }
}
