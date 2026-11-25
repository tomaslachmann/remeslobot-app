<?php

namespace App\Domain\Crystallization\Sentences\Invoice;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rules\Price\PriceRelationUnclearRule;
use App\Domain\Crystallization\Rules\Quantity\NonPositiveQuantityRule;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\PricedSentence;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\Shared\RuledSentence;
use App\Domain\Crystallization\Sentences\Shared\SharedSlots;
use App\Domain\Crystallization\Values\Number\NumberValue;

/**
 * Faktura (CONTEXT: Faktura): komu a řádky s položkou (z ceníku i volnou), množstvím, jednotkou
 * a řečenou cenou. Zakázka slot není, určí ji návrh.
 *
 * TODO(#1160): návrh faktury (zakázka jako u termínu: jediná otevřená, jinak otázka) až s vystavením
 * dokladu; do té doby hotový blok faktury návrh nemá. Návrh ponese u řádků z ceníku položku a cenu náhledu
 * (`TotalsPreview::$listPrices`) a akce, která ho přijme, zapíše řádky do konceptu faktury (`ReviseInvoiceDraft`,
 * #1487). Pravidla převodu řádku náhledu na položku konceptu (`DraftLine`), která platila u vystavení z diktátu:
 * - cena za celý řádek je jedna položka v jednotce `lump_sum` s množstvím 1, přesně jak ji spočítal náhled;
 * - volná položka s cenou za jednotku bez řečené jednotky se odmítne (rozhodnutí orchestrátora 22. 11. 2026);
 * - položka z ceníku nese svou položku ceníku i s řečenou cenou (`origin: said`, #1224);
 * - odhadnutá sazba se neodmítá: položka se uloží s příznakem `vat_estimated` a Bára se doptá (#1485);
 *   vystavení takový koncept odmítne (`document_incomplete`);
 * - před zápisem do konceptu se ceny z ceníku porovnají s ceníkem (`PriceListCheck::assertCurrent()`, #99);
 * - blok musí jmenovat zákazníka zakázky konceptu, jinak se nezapíše (dřív `dictation_job_mismatch`).
 *
 * Řádky faktury jsou řádky dokladu, blok má náhled částek ({@see PricedSentence}).
 */
final readonly class InvoiceSentence extends RuledSentence implements PricedSentence
{
    public const string NAME = 'invoice';

    public function name(): string
    {
        return self::NAME;
    }

    public function slots(): SentenceSlots
    {
        return new SentenceSlots(SharedSlots::WHO, [...SharedSlots::PRICED_ROW, 'quantity' => [NumberValue::NAME]], [...SharedSlots::WHO_LABEL, ...SharedSlots::PRICED_ROW_LABELS, 'quantity' => 'množství']);
    }

    /** @return list<BlockProposal> */
    public function proposals(Block $block): array
    {
        return [];
    }

    protected function rules(): array
    {
        return ['quantity' => [new NonPositiveQuantityRule], 'price' => [new PriceRelationUnclearRule]];
    }
}
