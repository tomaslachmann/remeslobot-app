<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\FromQuote\AcceptedQuoteLines;
use App\Domain\Documents\Drafts\FromQuote\DiscountsLeft;
use App\Domain\Documents\Drafts\Keys\KeptLineKeys;
use App\Domain\Documents\Drafts\Sources\DraftLineSources;
use App\Domain\Documents\Drafts\Sources\KeptSources;
use App\Domain\Documents\Events\DocumentDraftRevised;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Quote;

/**
 * Přepíše položky konceptu faktury úplným seznamem a posune verzi konceptu (#1487; zakladatel 25. 11. 2026: „polozky
 * faktury musi jit i upravit verzovanim“). Položky před vystavením žijí jen v konceptu; diktát, účtenka, úprava větou
 * (#1160) i úprava na kartě (#1490) volají tuhle akci, vystavuje se z nich (#1488). Historie je verze a událost;
 * neměnná kopie vznikne až vystavením, zákazníkovi před ním nic neodešlo.
 *
 * Koncept nic neposílá a nebere číslo z řady, proto je úprava za uživatele volná jako úprava nabídky; zákazník doklady
 * neupravuje. Zastaralá verze je konflikt dřív než ostatní pravidla. Vystavený doklad se nemění (oprava jen dobropisem)
 * a doklad, který opravuje jiný (dobropis), má položky z oprav faktury, ne z úplného seznamu.
 *
 * Částky počítá jen `DocumentTotals` ke dnešku firmy, bezhotovostně jako náhled diktátu: den plnění a způsob platby
 * se volí až při vystavení, které částky spočítá znovu ({@see DraftLines}). Výsledek nese tytéž součty (základ, DPH po
 * sazbách, celkem; {@see ComputedTotals::toArray()}), aby karta (#1490) i odpověď na větu (#1160) nepočítaly podruhé, a tytéž
 * kódy změn jako událost ({@see DraftLines::changes()}), aby úprava větou řekla, co se změnilo (review #1946 S1).
 *
 * Přidání položek z účtenky (#1464) je táž akce: volající načte položky konceptu, připojí položky se zdrojem (náklad
 * a položka účtenky) a pošle úplný seznam s verzí, kterou viděl. Zdroj položek, které v konceptu už jsou, drží akce sama
 * ({@see KeptSources}); zdroje ověří {@see DraftLineSources} pod zámkem.
 *
 * Slevy (#2563) koncept drží, jak je řemeslník řekl, a řádky slev se dopočítají při každém zápisu ({@see DraftLines}):
 * po úpravě položek koruny zůstanou a procenta se přepočtou, jako u nabídky. S `$quoteId` koncept slevy nahradí slevami
 * přijaté verze té nabídky a pamatuje si ji; bez něj mu zůstanou jeho. Ze slevy v korunách se zapíše řádek jen na to, co
 * z ní nenesou jiné vystavené faktury z téže nabídky ({@see DiscountsLeft}). Klíč řádku položky, která v konceptu už je, drží
 * akce sama ({@see KeptLineKeys}); sleva na položku, která v konceptu už není, zmizí s ní a výsledek to řekne
 * (`dropped_discounts`). Sleva větší než cena, ze které se odečítá, je odmítnutí a nezapíše se nic.
 *
 * Úprava, která čekala na výmaz zákazníka, se odmítne (`person_erased`, #1570), stejně jako založení nového konceptu
 * ({@see CreateDocumentDraft}): koncept výmaz smazal a položky by zůstaly ve vstupu příkazu.
 */
final readonly class ReviseInvoiceDraft implements CustomerNever, ExpectsVersion, FreeForUser, PersonalInput
{
    /**
     * @param  list<DraftLine>  $lines  úplný seznam položek v pořadí na dokladu, bez řádků slev
     * @param  string|null  $quoteId  přijatá nabídka zakázky dokladu, ze které jsou položky a převezmou se slevy; `null` = slevy konceptu
     */
    public function __construct(public string $documentId, public int $expectedVersion, public array $lines, public ?string $quoteId = null) {}

    public static function personalInput(): array
    {
        return ['lines'];
    }

    /**
     * @return array{document_id: string, version: int, changes: list<array{line: int, change: 'added'|'removed'|'changed', fields: list<string>}>, totals: array<string, mixed>, dropped_discounts: list<array<string, int|string>>}
     *
     * @throws Rejection `person_erased`, `document_issued`, `corrective_document_not_supported`, odmítnutí nabídky ({@see AcceptedQuoteLines::of()}), položek a slev ({@see DraftLines::priced()})
     *                   a zdrojů položek ({@see DraftLineSources})
     */
    public function handle(ActionContext $context): array
    {
        // Zákazník a zakázka se zamykají před konceptem, jako u výmazu.
        DocumentCustomer::shareForText(AggregateLookup::find(Document::class, $this->documentId));
        $document = LockedAggregate::find(Document::class, $this->documentId);
        AggregateVersion::expect($document, $this->expectedVersion);
        if ($document->state !== Document::DRAFT) {
            throw new Rejection('document_issued', 'Vystavený doklad nejde upravit. Opravit ho jde jen dobropisem.');
        }
        if (app(DocumentTypes::class)->get($document->doc_type)->corrects() !== null) {
            throw new Rejection('corrective_document_not_supported', 'Položky dokladu, který opravuje jiný doklad, takhle upravit nejde.');
        }
        $before = DraftLines::of($document);
        $sent = KeptLineKeys::onto($before, KeptSources::onto($before, $this->lines));
        if ($this->quoteId !== null) {
            // Nabídka jiné zakázky je pro tenhle doklad neexistující.
            $quote = Quote::query()->where('job_id', $document->job_id)->findOrFail($this->quoteId);
            [, $discounts] = AcceptedQuoteLines::of($quote);
            $document->quote_id = $quote->id;
            $document->discounts = array_map(fn (AppliedDiscount $discount): array => $discount->data(), $discounts);
            $document->save();
        }
        $left = DiscountsLeft::ofDraft($document);
        $prices = CompanyPrices::current([]);
        $lines = DraftLines::priced($sent, $prices, $prices->taxableDate, PaymentMethod::Cashless, $left->left);
        DraftLineSources::assert($document, $sent);
        $changes = $lines->changes($before);
        $lines->write($document);
        AggregateVersion::advance($document, $this->expectedVersion);
        $payload = ['version' => $document->version, 'line_count' => count($this->lines), 'changes' => $changes];

        // Sleva, jejíž položka z konceptu zmizela, s ní zmizela taky. Výsledek ji nese jako data bez názvu položky (výsledek akce se
        // při výmazu zákazníka nerediguje); slovy ji řekne volající, který položky před úpravou má.
        $kept = $left->on($sent);
        $dropped = array_values(array_filter(array_diff_key($left->on($before), $kept), fn (AppliedDiscount $discount): bool => $discount->target->itemKey() !== null));

        return [
            ...$document->recorded($context, DocumentDraftRevised::class, $payload),
            'changes' => $changes,
            'totals' => $lines->totals->toArray(),
            'dropped_discounts' => array_map(fn (AppliedDiscount $discount): array => $discount->data(), $dropped),
        ];
    }
}
