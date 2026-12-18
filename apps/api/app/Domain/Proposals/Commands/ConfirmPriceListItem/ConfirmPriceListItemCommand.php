<?php

namespace App\Domain\Proposals\Commands\ConfirmPriceListItem;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\Totals\SpokenPercent;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Návrh „Uložit do ceníku?“ (#524, zakladatel 5. 11. 2026: „Zapsat a nechat potvrdit (Recommended)“): nepotvrzená
 * položka ceníku se potvrdí až souhlasem s podpisem. Vstup je položka, verze, na kterou se návrh ptal (položka změněná
 * mezitím skončí konfliktem verze), a sazba DPH, se kterou se potvrdí. Sazba je vidět na kartě (zakladatel 17. 11.
 * 2026: „Výchozí sazba firmy (Recommended)“); jinou sazbu řemeslník řekne v rozhovoru a nová karta tuhle nahradí
 * (rozhodnutí orchestrátora u #1480, odpověď karty se nemění). Návrh, který by nešel provést, nevznikne. Položka
 * patří firmě, ne subjektu návrhu. Text karty skládá ze vstupu ({@see ComposesText}).
 */
final readonly class ConfirmPriceListItemCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'confirm_price_list_item';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'uložení položky do ceníku';
    }

    /**
     * Položka, její cena za jednotku a sazba ze vstupu ke dnešku firmy. Cena se řekne podle základu ceny firmy
     * (rozhodnutí orchestrátora v review #1491): „Uložit do ceníku „Pokládka vinylu“ za 350 Kč/m² bez DPH, DPH 21 %?“,
     * s cenami s DPH „… za 350 Kč/m² včetně DPH 21 %?“, u neplátce „… za 350 Kč/m², bez DPH?“.
     */
    public function text(array $input): ?string
    {
        $id = $input['item_id'] ?? null;
        $item = is_string($id) && Str::isUuid($id) ? PriceListItem::query()->find($id) : null;
        $vat = $item === null ? null : self::spokenVat($input['vat_code'] ?? null);

        return $vat === null ? null : sprintf('Uložit do ceníku „%s“ za %s%s?', $item->name, $item->spokenUnitPrice(), $vat);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['item_id', 'expected_version', 'vat_code'], [], 'invalid_payload');
        $itemId = (string) PayloadFields::id($input, 'item_id', 'invalid_payload');
        $version = PayloadFields::count($input, 'expected_version', 'invalid_payload');
        $vatCode = $input['vat_code'];
        if ($vatCode !== null && ! is_string($vatCode)) {
            throw new Rejection('invalid_payload', 'Sazba DPH je kód sazby, nebo nic.');
        }

        $item = PriceListItem::query()->find($itemId) ?? throw new Rejection('invalid_payload', 'Položka ceníku neexistuje.');
        if ($item->version !== $version) {
            throw new Rejection('stale_version', 'Položka se mezitím změnila.');
        }
        $item->assertConfirmable($vatCode);
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, ConfirmPriceListItem::fromApproved($command), $command->idempotencyKey, $command->signature);
    }

    /**
     * Co se k ceně řekne o dani: „ bez DPH, DPH 21 %“ nebo „ včetně DPH 21 %“ podle základu ceny firmy, „, bez DPH“
     * bez sazby; `null`, když sazba ke dnešku neplatí nebo firma nemá známý základ ceny. Totéž říká karta úpravy
     * potvrzené položky (`edit_confirmed_price_list_item`, #525).
     *
     * Základ čte se zámkem řádku firmy: při vzniku karty (kontrola textu proti vstupu, `ComposedText`) se tak karta
     * složená souběžně se změnou základu porovná až s novým základem a se starou větou nevznikne, nebo vznikne dřív
     * a změna základu ji stáhne (`SetPriceBasisCommand`, review #2113 L2).
     */
    public static function spokenVat(mixed $vatCode): ?string
    {
        if ($vatCode === null) {
            return ', bez DPH';
        }
        $company = Company::query()->lockForUpdate()->findOrFail(CompanyContext::active());
        $basisName = $company->getAttribute('price_basis');
        $basis = is_string($basisName) ? PriceBases::registered()->find($basisName) : null;
        if (! is_string($vatCode) || $basis === null) {
            return null;
        }
        try {
            $rate = SpokenPercent::of(VatRateSchedule::fromTable()->rateBp($vatCode, $company->today()));
        } catch (Rejection) {
            return null;
        }

        return $basis->excludesVat() ? " bez DPH, DPH {$rate}" : " včetně DPH {$rate}";
    }
}
