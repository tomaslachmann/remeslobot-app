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
use App\Domain\Quotes\Discount\DiscountedTotals;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use Illuminate\Support\Facades\Log;

/**
 * Sleva (#64, návrh §2.2): Bára ji neslíbí ani neodmítne, rozhodne řemeslník. Tabulku voleb schválil zakladatel
 * 22. 11. 2026 („Schvaluji (Doporučeno)“): když se sleva týká odeslané nabídky, řemeslník vidí částku k zaplacení
 * po slevě, kterou zákazník chce, po polovině z ní a bez slevy (zákazník chce 10 %: po 10 %, po 5 % a bez slevy);
 * když procento neřekl, 10 % a 5 %; bez nabídky volby nejsou a odpoví vlastními slovy.
 *
 * Volby jsou z verze, jejíž částka pro zákazníka platí ({@see QuoteClaim::standingRevision()}), a počítá je
 * {@see DiscountedTotals} ze snímku verze. Když nulová sleva nedá uložené `totals.payable`, nebo o dani nejde říct
 * pravdivou větu ({@see TaxNote}), volby nejsou: řemeslník by viděl jiné peníze, než zákazník dostal. Verze jde
 * do otázky (`quote_revision_id`), takže nová verze je pro čekající kartu jiná věc ({@see TurnHandoff::waiting()}).
 *
 * Volba je jen to, co řemeslník řekne Báře; nabídku ani doklad nemění. Slevu zákazníkovi Bára předá jeho slovy
 * a odpověď jde vždy přes kartu (`relayed_discount`, zakladatel 9. 11. 2026: „Sleva dál vždy přes kartu“).
 *
 * TODO(#47): model zatím nemá odkud `quote_id` vzít ({@see QuoteClaim}), takže volby v provozu nevzniknou, dokud
 * kontext tahu nabídky nedodá. Čekající karta se slevou ze starší verze se po odeslání nové verze sama nestáhne.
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

    /** Vedle jiné odpovědi jde text Báry dál (zakladatel 8. 11. 2026: „Cena na kartu, sleva otazkou (Recommended)“). */
    public function withholdsReply(): bool
    {
        return false;
    }

    public function questionSuffices(?int $requestedBp): bool
    {
        return false;
    }

    public function questionFields(?int $requestedBp, ?string $quoteId): array
    {
        $quote = $quoteId === null ? null : Quote::query()->find($quoteId);
        $revision = $quote === null ? null : QuoteClaim::standingRevision($quote);
        if ($revision === null) {
            return [];
        }
        $options = self::options($revision, $requestedBp ?? self::UNSAID_BP);

        return ['quote_revision_id' => $revision->id, ...($options === [] ? [] : [HandoffContent::DISCOUNT_OPTIONS => $options])];
    }

    /**
     * Volby s částkou: chtěná sleva, její polovina (když není nula) a bez slevy.
     *
     * @return list<array{discount_bp: int, payable: int, currency: string, tax_note: string}>
     */
    private static function options(QuoteRevision $revision, int $requestedBp): array
    {
        $discounts = array_values(array_unique(array_filter([$requestedBp, intdiv($requestedBp, 2)], fn (int $bp): bool => $bp > 0)));

        try {
            $whole = DiscountedTotals::of($revision, 0);
            $note = TaxNote::of($whole->toArray());
            if ($note === null || $whole->payable !== ($revision->totals['payable'] ?? null)) {
                Log::warning('Volby slevy nesedí se součty verze nabídky, řemeslník odpoví vlastními slovy.', ['revision_id' => $revision->id]);

                return [];
            }

            return array_map(fn (int $bp): array => [
                'discount_bp' => $bp,
                'payable' => $bp === 0 ? $whole->payable : DiscountedTotals::of($revision, $bp)->payable,
                'currency' => $revision->currency,
                'tax_note' => ltrim($note),
            ], [...$discounts, 0]);
        } catch (Rejection $rejection) {
            Log::warning('Volby slevy z nabídky nejde spočítat.', ['revision_id' => $revision->id, 'code' => $rejection->reasonCode]);

            return [];
        }
    }
}
