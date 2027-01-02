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
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Nová živnost se později znovu dohledá v registru (#209, zakladatel 3. 11. 2026: „Ano, samostatný ticket“). Firmě,
 * jejíž údaje řekl řemeslník sám i s IČO a která subjekt z registru nikdy nepřevzala, nabídne převzetí kartou
 * „Převzít údaje firmy z registru?“ ({@see SetCompanyDetailsFromRegisterCommand}), jakmile registr její IČO vede.
 * Sama nic nezapíše: údaje se změní až souhlasem vlastníka, se stejnou kartou, podpisem a zápisem jako u karty od Báry.
 *
 * Kartu dostane nejstarší vlastník firmy do svého rozhovoru. Dokud nějaká karta převzetí čeká (i od Báry), další
 * nevznikne, a zamítnutou běh nenabídne, dokud řemeslník ruční údaje nepotvrdí znovu (zakladatel 23. 12. 2026:
 * „Ano, 90 dní denně, po zamítnutí neopakovat (Doporučeno)“). Karta nese verzi firmy; když ji předběhla jiná změna
 * firmy (třeba nový účet) a souhlas skončil konfliktem, další běh ji nabídne znovu nad novou verzí.
 */
final readonly class RegisterRecheck
{
    public function __construct(private RegisterSearch $register, private Proposals $proposals) {}

    /**
     * Zeptá se registru na IČO firmy a nabídne převzetí. `true`, když registr odpověděl (i že IČO nevede); `false`, když se ho
     * neptala, protože firma nečeká nebo nabídku už má.
     *
     * @throws RegisterRejected registr neodpovídá ({@see RegisterRejected::UNAVAILABLE}); jestli dávka pokračuje, rozhodne volající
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
            return $rejected->reasonCode === RegisterRejected::UNAVAILABLE ? throw $rejected : true;
        } catch (InvalidIco) {
            return false;
        }

        $payload = ['command' => ['type' => SetCompanyDetailsFromRegisterCommand::NAME, 'input' => SetCompanyDetailsFromRegisterCommand::input($version, $business)]];
        try {
            $this->proposals->raise(Actor::assistantFor($companyId, $owner), new RaiseProposal(ApprovalType::NAME, ConversationSubject::NAME, $owner, $payload, $key, about: About::card()));
        } catch (IdempotencyKeyConflict) {
            // Nabídka k tomuto stavu firmy už vznikla nad jinými údaji (registr se mezitím změnil).
        }

        return true;
    }

    /**
     * Co je k nabídce potřeba, čtené v kontextu firmy: IČO, verze firmy, vlastník a klíč nabídky. `null`, když firma na
     * registr nečeká (údaje má z registru, nemá IČO, subjekt z registru už jednou převzala), nemá vlastníka, nebo už
     * nabídku má ({@see self::offered()}).
     *
     * @return array{string, int, string, string}|null
     */
    private static function pending(Company $company): ?array
    {
        $owner = Membership::eldestOwner($company->id);
        $waits = $company->details_source === DetailsSource::Manual && $company->ico !== null && $company->legal_form === null
            && $company->legal_form_name === null && $company->details_confirmed_at !== null;

        return $waits && $owner !== null && ! self::offered($company->ico, $company->details_confirmed_at)
            ? [$company->ico, $company->version, $owner, "register-recheck:{$company->ico}:{$company->details_confirmed_at->getTimestamp()}:{$company->version}"]
            : null;
    }

    /**
     * Čeká ve firmě z kontextu karta převzetí z registru, nebo řemeslník od posledního potvrzení ručních údajů o kartě
     * s tímhle IČO rozhodl (odpověděl, nebo potvrdil nabídnuté zrušení)? Neprovedený souhlas (konflikt verze) a karta,
     * kterou stáhl parťák (má `withdrawal`), se nepočítají.
     */
    private static function offered(string $ico, CarbonImmutable $confirmedAt): bool
    {
        return Proposal::query()->where('type', ApprovalType::NAME)->where('payload->command->type', SetCompanyDetailsFromRegisterCommand::NAME)
            ->where(fn (Builder $card) => $card->whereIn('status', ProposalStatus::open())
                ->orWhere(fn (Builder $decided) => $decided->where('payload->command->input->ico', $ico)
                    ->whereRaw('coalesce(answered_at, withdrawn_at) >= ?', [$confirmedAt])->whereNull('withdrawal')
                    ->where(fn (Builder $outcome) => $outcome->whereNull('outcome')->orWhere('outcome', '!=', SettlementOutcome::Failed))))
            ->exists();
    }
}
