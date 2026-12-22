<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Events\PriceBasisChanged;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Support\Json\CanonicalJson;

/**
 * Základ ceny firmy (#526, CONTEXT: Základ ceny): jestli ceny v ceníku plátce znamenají ceny bez DPH, nebo s DPH. Jeden
 * na firmu (zakladatel 5. 11. 2026: „Jeden na firmu (Recommended)“), jméno modulu z registru {@see PriceBases}.
 *
 * Čísla v ceníku zůstanou, změní se jen jejich význam (zakladatel 25. 11. 2026: „U první položky (Doporučeno)“, změna
 * kartou s Face ID). Vystavené doklady a verze nabídek nesou vlastní `price_basis`, takže se nemění; koncept faktury
 * drží svá čísla a počítá se základem firmy při vystavení (podepsaný náhled ho má v otisku, starý souhlas proto
 * neprojde). Neplátce se základ netýká (zákazníkovi i dokladu cenu bez daně říká režim DPH), proto ho akce odmítne.
 *
 * Z rozhovoru vede sem karta příkazu `set_price_basis` ({@see self::fromApproved()}).
 *
 * Vždy kartou s podpisem, i po povolení peněz, proto bez `GrantReplacesSignature` (zakladatel 25. 11. 2026: „Vždy
 * kartou s Face ID (Doporučeno)“, #1617).
 */
final readonly class SetPriceBasis implements ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature, WithoutArea
{
    public const string NOT_PAYER = 'price_basis_not_vat_payer';

    public const string UNCHANGED = 'price_basis_unchanged';

    private function __construct(
        public string $priceBasis,
        public int $expectedVersion,
        public ?string $approvedMessage = null,
    ) {}

    /** Přímá změna: zařízení podepisuje obsah akce. */
    public static function direct(string $priceBasis, int $expectedVersion): self
    {
        return new self($priceBasis, $expectedVersion);
    }

    /**
     * Změna ze schváleného návrhu: vstup i podepsaná zpráva jsou z téhož návrhu, takže souhlas nejde přenést na jiný
     * základ ani jinou firmu. Vstup ověřil modul příkazu při vzniku návrhu.
     */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var array{price_basis: string, expected_version: int} $input */
        $input = $command->input;

        return new self($input['price_basis'], $input['expected_version'], $command->signedMessage());
    }

    /**
     * Odmítne základ, který firma `$company` mít nemůže nebo už má. Totéž ověří karta při vzniku.
     *
     * @throws Rejection `invalid_price_basis`, {@see self::NOT_PAYER}, {@see self::UNCHANGED}
     */
    public static function assertApplies(Company $company, string $priceBasis): void
    {
        if (PriceBases::registered()->find($priceBasis) === null) {
            throw new Rejection('invalid_price_basis', 'Neznámý základ ceny.');
        }
        if (! $company->vat_payer) {
            throw new Rejection(self::NOT_PAYER, 'Firma není plátce DPH, ceny v ceníku jsou bez daně a základ ceny se jí netýká.');
        }
        if ($company->price_basis === $priceBasis) {
            throw new Rejection(self::UNCHANGED, 'Ceny v ceníku už takhle platí.');
        }
    }

    /** @throws Rejection `owner_required` a odmítnutí {@see self::assertApplies()}; zastaralá verze je konflikt */
    public function handle(ActionContext $context): array
    {
        // Stejně jako ostatní nastavení firmy.
        CompanyRoles::requireOwner($context);
        $company = LockedAggregate::find(Company::class, $context->companyId());
        AggregateVersion::expect($company, $this->expectedVersion);
        self::assertApplies($company, $this->priceBasis);

        AggregateVersion::advance($company, $this->expectedVersion);
        $company->update(['price_basis' => $this->priceBasis]);
        $context->record(PriceBasisChanged::class, $company->id, ['price_basis' => $this->priceBasis, 'version' => $company->version]);

        return ['price_basis' => $this->priceBasis, 'version' => $company->version];
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage ?? CanonicalJson::encode([
            'action' => 'set_price_basis',
            'company_id' => strtolower($actor->companyId ?? ''),
            'price_basis' => $this->priceBasis,
            'expected_version' => $this->expectedVersion,
        ]);
    }
}
