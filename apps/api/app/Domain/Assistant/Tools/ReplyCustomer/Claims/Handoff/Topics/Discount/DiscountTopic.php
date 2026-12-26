<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Discount;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\Documents\Totals\TaxNote;
use App\Domain\People\Names\NameCase;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\DiscountedTotals;
use App\Domain\Quotes\Discount\Discounts;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use Illuminate\Support\Facades\Log;

/**
 * Sleva (#64, návrh §2.2): Bára ji neslíbí ani neodmítne, rozhodne řemeslník. Tabulku voleb schválil zakladatel
 * 22. 11. 2026 („Schvaluji (Doporučeno)“): když se sleva týká odeslané nabídky, řemeslník vidí částku k zaplacení
 * po slevě, kterou zákazník chce, po polovině z ní a bez slevy (zákazník chce 10 %: po 10 %, po 5 % a bez slevy; chce
 * 500 Kč: po 500 Kč, po 250 Kč a bez slevy, #2444); když neřekl kolik, 10 % a 5 %; bez nabídky volby nejsou a odpoví vlastními slovy.
 *
 * Volby jsou z verze, jejíž částka pro zákazníka platí ({@see QuoteClaim::standingRevision()}), a počítá je
 * {@see DiscountedTotals} ze snímku verze. Když nulová sleva nedá uložené `totals.payable`, nebo o dani nejde říct
 * pravdivou větu ({@see TaxNote}), volby nejsou: řemeslník by viděl jiné peníze, než zákazník dostal. Verze jde
 * do otázky (`quote_revision_id`), takže nová verze je pro čekající kartu jiná věc ({@see TurnHandoff::waiting()}).
 *
 * Volba se slevou připraví novou verzi nabídky se slevou a kartu „Poslat?“ s podpisem (`discount_quote`, #1537); volba
 * bez slevy ani vlastní slova nabídku nemění. Slevu zákazníkovi Bára předá jeho slovy a odpověď jde vždy přes kartu
 * (`relayed_discount`, zakladatel 9. 11. 2026: „Sleva dál vždy přes kartu“). Čekající kartu s volbami ze starší verze
 * po odeslání nové verze stáhne {@see WithdrawStaleDiscountCards}.
 */
final readonly class DiscountTopic implements HandoffTopic
{
    /** Sleva, když ji zákazník neřekl: 10 % (návrh §2.2, tabulka zakladatele 22. 11. 2026). */
    private const int UNSAID_BP = 1000;

    public function name(): string
    {
        return DecisionTopic::DISCOUNT;
    }

    public function phrase(): array
    {
        return ['na slevu se zeptám %s', NameCase::Genitive];
    }

    /** Vedle jiné odpovědi, která odejde hned, jde text Báry dál; na kartu nejde (jedna karta na zprávu, #1990). */
    public function withholdsReply(): bool
    {
        return false;
    }

    public function questionSuffices(?Discount $requested): bool
    {
        return false;
    }

    public function questionFields(?Discount $requested, ?string $quoteId): array
    {
        $quote = $quoteId === null ? null : Quote::query()->find($quoteId);
        $revision = $quote === null ? null : QuoteClaim::standingRevision($quote);
        if ($revision === null) {
            return [];
        }
        $options = self::options($revision, $requested ?? new PercentDiscount(self::UNSAID_BP));

        return ['quote_revision_id' => $revision->id, ...($options === [] ? [] : [HandoffContent::DISCOUNT_OPTIONS => $options])];
    }

    /**
     * Volby s částkou: chtěná sleva, její polovina (když není nula) a bez slevy. Sleva v korunách, kterou z cen za jednotku
     * na haléř odečíst nejde, je ve volbě blízká, která jde ({@see DiscountedTotals::reachable()}): řemeslník ťuká na
     * slevu a částku, které se doopravdy zapíšou.
     *
     * @return list<array{discount_bp?: int, discount_amount?: int, payable: int, currency: string, tax_note: string}>
     */
    private static function options(QuoteRevision $revision, Discount $requested): array
    {
        try {
            $whole = DiscountedTotals::of($revision, new PercentDiscount(0));
            $note = TaxNote::of($whole->toArray());
            if ($note === null || $whole->payable !== ($revision->totals['payable'] ?? null)) {
                Log::warning('Volby slevy nesedí se součty verze nabídky, řemeslník odpoví vlastními slovy.', ['revision_id' => $revision->id]);

                return [];
            }
            $discounts = array_map(fn (Discount $discount): ?Discount => DiscountedTotals::reachable($revision, $discount), array_filter([$requested, $requested->half()]));
            $options = [];
            foreach (array_unique(array_filter($discounts), SORT_REGULAR) as $discount) {
                $options[] = [...Discounts::data($discount), 'payable' => DiscountedTotals::of($revision, $discount)->payable];
            }

            return array_map(fn (array $option): array => [...$option, 'currency' => $revision->currency, 'tax_note' => ltrim($note)], [...$options, [...Discounts::data(new PercentDiscount(0)), 'payable' => $whole->payable]]);
        } catch (Rejection $rejection) {
            Log::warning('Volby slevy z nabídky nejde spočítat.', ['revision_id' => $revision->id, 'code' => $rejection->reasonCode]);

            return [];
        }
    }
}
