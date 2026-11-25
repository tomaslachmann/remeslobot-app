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
use App\Domain\Company\Company;
use App\Domain\Crystallization\Values\Price\PriceOrigin;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\Issuance;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Jobs\JobCustomer;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Domain\PriceList\Check\PriceListCheck;
use App\Support\Json\CanonicalJson;
use Carbon\CarbonImmutable;

/**
 * Vystaví koncept faktury z jeho položek (CONTEXT: Vystavení; ADR 0003 a 0039; #1488): doklad dostane číslo z řady
 * svého typu, položky a součty z položek konceptu ({@see DocumentContent::fromDraft()}), snapshot stran a pečeť
 * ({@see Issuance}). Položky před vystavením žijí jen v konceptu a mění je `ReviseInvoiceDraft` (#1487). Nejde to
 * vrátit a mění částku pro zákazníka, proto podpis zařízení; parťákovi za uživatele ho nahradí povolení oblasti
 * (zakladatel 5. 11. 2026, #275: faktura je `RequiresSignature` a `GrantReplacesSignature`). Zákazník doklady
 * nevystavuje.
 *
 * Řemeslník schvaluje, co viděl: vstup nese verzi konceptu, částku k úhradě z náhledu (`$payable`) a otisk celého
 * rozpisu (`$previewDigest`: položky, sazby, základ a DPH po sazbách, způsob platby, lhůta a účet). Vystavení
 * spočítá obsah znovu k dni plnění z okamžiku vystavení a se zvolenými platebními podmínkami; jiná částka skončí
 * `total_changed`, jiný rozpis při stejné částce `preview_changed`. Úprava konceptu posune verzi, takže starý
 * souhlas na nový obsah nepřejde (konflikt verze). Položka s odhadnutou sazbou a koncept bez položek se nevystaví
 * (`document_incomplete`).
 *
 * Položka počítaná cenou ceníku (původ `price_list`) se porovná s ceníkem jako dřív u diktátu (#99): když se ceník
 * mezitím změnil, akce skončí otázkou `price_list_changed` a doklad nevznikne. Odpověď „ano, počítat novou cenou“ je
 * úprava konceptu novou cenou a nové vystavení s novým podpisem. Položka s řečenou cenou se neptá (#1162).
 *
 * Bez `$bankAccountId` dostane doklad výchozí účet firmy, který viděl náhled; když se výchozí účet mezitím změnil,
 * otisk nesedí. Bezhotovostní doklad bez účtu se odmítne (`bank_account_required`) dřív, než se vezme číslo.
 * TODO(#1160): lhůtu navrhne Bára podle starých faktur zákazníka nebo podle diktátu a náhled na kartě ukáže
 * zvolený způsob platby; dnes přijdou jen vstupem s výchozí bezhotovostní platbou a lhůtou 14 dní.
 *
 * Typ, který opravuje jiný doklad (dobropis), tahle akce nevystaví: podpis u něj povolení oblasti nenahradí
 * (#275) a jeho obsah jsou opravy faktury. Vystaví ho {@see IssueCreditNote} nad týmž {@see Issuance}.
 * TODO(#487): do kontroly účetní se vystavení nespouští na skutečných dokladech (zakladatel 5. 11. 2026:
 * „Schválit, účetní do pilotu (Recommended)“).
 */
final readonly class IssueDocument implements ConcernsCustomer, CustomerNever, ExpectsVersion, GrantReplacesSignature
{
    /**
     * @param  int  $payable  částka k úhradě z náhledu v haléřích
     * @param  string  $previewDigest  otisk náhledu, který řemeslník viděl ({@see DocumentContent::digest()})
     * @param  int  $dueDays  lhůta splatnosti ve dnech od dne vystavení
     * @param  string|null  $bankAccountId  účet firmy, na který se platí; `null` = výchozí účet firmy
     */
    public function __construct(
        public string $documentId,
        public int $expectedVersion,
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
        $content = DocumentContent::fromDraft($document, Company::current()->timezone->localDate($issuedAt), $payment);
        PriceListCheck::assertCurrent(self::listPrices($content));
        if ($content->totals->payable !== $this->payable) {
            throw new Rejection('total_changed', 'Částka k úhradě se od náhledu změnila. Podívej se na něj znovu.', ['payable' => $content->totals->payable]);
        }
        if (! hash_equals($content->digest(), $this->previewDigest)) {
            throw new Rejection('preview_changed', 'Náhled dokladu se mezitím změnil. Podívej se na něj znovu.');
        }

        return Issuance::issue($context, $document, $content, $issuedAt);
    }

    /**
     * Podpis váže firmu, koncept a jeho verzi, částku k úhradě a otisk rozpisu, který řemeslník viděl (i se způsobem
     * platby, lhůtou splatnosti a účtem): úprava konceptu i vystavení verzi posunou, takže týž podpis nic dalšího
     * nevystaví, a jiný rozpis ani jiné podmínky nepodepisuje.
     */
    public function signedMessage(Actor $actor): string
    {
        return CanonicalJson::encode([
            'action' => 'issue_document',
            'company_id' => strtolower($actor->companyId ?? ''),
            'document_id' => strtolower($this->documentId),
            'expected_version' => $this->expectedVersion,
            'payable' => $this->payable,
            'preview_digest' => $this->previewDigest,
        ]);
    }

    /**
     * Položky počítané cenou ceníku s položkou a cenou, se kterou je řemeslník viděl (#99); řečená cena se neptá.
     *
     * @return list<PreviewedPrice>
     */
    private static function listPrices(DocumentContent $content): array
    {
        $prices = [];
        foreach ($content->lines as $line) {
            if ($line['origin'] === PriceOrigin::PriceList->value && $line['price_list_item_id'] !== null) {
                $prices[] = new PreviewedPrice($line['price_list_item_id'], $line['unit_price']);
            }
        }

        return $prices;
    }
}
