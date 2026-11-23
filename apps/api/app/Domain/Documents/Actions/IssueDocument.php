<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\Issuance;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Jobs\JobCustomer;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Support\Json\CanonicalJson;
use Carbon\CarbonImmutable;

/**
 * Vystaví koncept dokladu z hotového bloku diktátu (CONTEXT: Vystavení; ADR 0003 a 0039): doklad dostane číslo
 * z řady svého typu, položky a součty z náhledu, snapshot stran a pečeť ({@see Issuance}). Nejde to vrátit
 * a mění částku pro zákazníka, proto podpis zařízení; parťákovi za uživatele ho nahradí povolení oblasti
 * (zakladatel 5. 11. 2026, #275: faktura je `RequiresSignature` a `GrantReplacesSignature`). Zákazník doklady
 * nevystavuje.
 *
 * Řemeslník schvaluje, co viděl: vstup nese částku k úhradě z náhledu (`$payable`), otisk celého rozpisu
 * (`$previewDigest`: položky, sazby, základ a DPH po sazbách) a u řádků počítaných ceníkem položku a cenu, se
 * kterou náhled počítal (`$listPrices`, `TotalsPreview::$listPrices`). Když se ceník
 * mezitím změnil, akce skončí otázkou `price_list_changed` a doklad nevznikne (#99). Odpověď „ano, počítat novou
 * cenou“ je nové vystavení se vstupem z nového náhledu (nové ceny ceníku, nová částka a nový otisk) a s novým
 * podpisem; starý souhlas se na novou částku nepřenáší. Nepotvrzenou položku ceníku je nejdřív potřeba potvrdit
 * v ceníku, z nepotvrzené se nepočítá. Řádek s řečenou cenou se při změně ceníku neptá (#1162).
 *
 * Způsob platby, lhůta splatnosti a bankovní účet ({@see PaymentTerms}) jsou vstup akce: náhled schválený
 * řemeslníkem je počítal a jeho otisk je nese, takže jiný způsob platby, jiná lhůta nebo jiný účet než v náhledu
 * skončí `preview_changed`. Bez `$bankAccountId` dostane doklad výchozí účet firmy, který viděl náhled; když se
 * výchozí účet mezitím změnil, otisk nesedí. Bezhotovostní doklad bez účtu se odmítne (`bank_account_required`)
 * dřív, než se vezme číslo.
 * TODO(#1160): lhůtu navrhne Bára podle starých faktur zákazníka nebo podle diktátu a náhled na kartě ukáže
 * zvolený způsob platby; dnes přijdou jen vstupem s výchozí bezhotovostní platbou a lhůtou 14 dní.
 *
 * Typ, který opravuje jiný doklad (dobropis), tahle akce nevystaví: podpis u něj povolení oblasti nenahradí
 * (#275) a jeho obsah nevzniká z diktátu.
 * TODO(#54): vystavení dobropisu vlastní akcí nad {@see Issuance}.
 * TODO(#487): do kontroly účetní se vystavení nespouští na skutečných dokladech (zakladatel 5. 11. 2026:
 * „Schválit, účetní do pilotu (Recommended)“).
 */
final readonly class IssueDocument implements ConcernsCustomer, CustomerNever, ExpectsVersion, GrantReplacesSignature
{
    /**
     * @param  list<array{row_id: string, item_id: string, unit_price: int}>  $listPrices  řádky náhledu počítané cenou ceníku
     * @param  int  $payable  částka k úhradě z náhledu v haléřích
     * @param  string  $previewDigest  otisk náhledu, který řemeslník viděl ({@see DocumentContent::digest()})
     * @param  int  $dueDays  lhůta splatnosti ve dnech od dne vystavení
     * @param  string|null  $bankAccountId  účet firmy, na který se platí; `null` = výchozí účet firmy
     */
    public function __construct(
        public string $documentId,
        public int $expectedVersion,
        public string $dictationId,
        public array $listPrices,
        public int $payable,
        public string $previewDigest,
        public PaymentMethod $paymentMethod = PaymentMethod::Cashless,
        public int $dueDays = PaymentTerms::DEFAULT_DUE_DAYS,
        public ?string $bankAccountId = null,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of(AggregateLookup::find(Document::class, $this->documentId)->job_id);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $document = LockedAggregate::find(Document::class, $this->documentId);
        AggregateVersion::expect($document, $this->expectedVersion);
        if ($document->state !== Document::DRAFT) {
            throw new Rejection('document_already_issued', 'Doklad už je vystavený.');
        }
        if (app(DocumentTypes::class)->get($document->doc_type)->corrects() !== null) {
            throw new Rejection('corrective_document_not_supported', 'Doklad, který opravuje jiný doklad, takhle vystavit nejde.');
        }

        $payment = PaymentTerms::resolve($this->paymentMethod, $this->dueDays, $this->bankAccountId);
        // Jeden okamžik vystavení pro den plnění i rok řady; sloupec `issued_at` drží celé sekundy.
        $issuedAt = CarbonImmutable::instance(now())->startOfSecond();
        $content = DocumentContent::fromDictation($this->dictationId, JobCustomer::of($document->job_id), $issuedAt, $this->previewed(), $this->payable, $this->previewDigest, $payment);

        return Issuance::issue($context, $document, $content, $issuedAt);
    }

    /**
     * Podpis váže firmu, koncept a jeho verzi, diktát, ceny ceníku, částku k úhradě a otisk rozpisu, který
     * řemeslník viděl (i se způsobem platby, lhůtou splatnosti a účtem): vystavením se verze posune, takže týž podpis nic
     * dalšího nevystaví, a jiný rozpis ani jiné podmínky nepodepisuje.
     */
    public function signedMessage(Actor $actor): string
    {
        $prices = $this->listPrices;
        usort($prices, fn (array $a, array $b) => strcmp($a['row_id'], $b['row_id']));

        return CanonicalJson::encode([
            'action' => 'issue_document',
            'company_id' => strtolower($actor->companyId ?? ''),
            'document_id' => strtolower($this->documentId),
            'expected_version' => $this->expectedVersion,
            'dictation_id' => strtolower($this->dictationId),
            'list_prices' => array_map(fn (array $price) => ['row_id' => $price['row_id'], 'item_id' => strtolower($price['item_id']), 'unit_price' => $price['unit_price']], $prices),
            'payable' => $this->payable,
            'preview_digest' => $this->previewDigest,
        ]);
    }

    /**
     * @return array<string, PreviewedPrice>
     *
     * @throws Rejection `invalid_list_prices`, když řádek nese dvě ceny
     */
    private function previewed(): array
    {
        $previewed = [];

        foreach ($this->listPrices as $price) {
            if (isset($previewed[$price['row_id']])) {
                throw new Rejection('invalid_list_prices', 'Ceny z náhledu nejsou platné: každý řádek má jednu položku ceníku.');
            }
            $previewed[$price['row_id']] = new PreviewedPrice($price['item_id'], $price['unit_price']);
        }

        return $previewed;
    }
}
