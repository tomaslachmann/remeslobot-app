<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Discount;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopic;
use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\People\Names\NameCase;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use ValueError;

/**
 * Sleva (#64, návrh §2.2): Bára ji neslíbí ani neodmítne, rozhodne řemeslník. Když se týká odeslané nabídky,
 * dostane volby s částkou k zaplacení po slevě, kterou zákazník chce, po polovině z ní a bez slevy (zákazník chce
 * 10 %: po 10 %, po 5 % a bez slevy). Když částku neřekl, jsou to 10 % a 5 % (moje volba k #64 podle příkladu
 * v návrhu). Bez nabídky volby nejsou a řemeslník odpoví vlastními slovy.
 *
 * Částky počítá jen {@see DocumentTotals} nad poslední odeslanou verzí, kterou zákazník vidí: sleva zmenší částku
 * každé položky v její sazbě DPH, rekapitulaci, DPH i zaokrouhlení hotovosti udělá výpočet dokladu. Volba „bez slevy“
 * jde stejnou cestou s nulovou slevou, takže sedí s tím, co zákazník v nabídce viděl.
 *
 * Volba je jen to, co řemeslník řekne Báře; nabídku ani doklad nemění. Slevu zákazníkovi Bára předá jeho slovy
 * a odpověď jde vždy přes kartu (`relayed_discount`, zakladatel 9. 11. 2026: „Sleva dál vždy přes kartu“).
 */
final readonly class DiscountTopic implements HandoffTopic
{
    /** Sleva, když ji zákazník neřekl: 10 % (návrh §2.2, #64). */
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

    public function questionFields(?int $requestedBp, ?string $quoteId): array
    {
        $revision = $quoteId === null ? null : SentQuotes::latest($quoteId);
        if ($revision === null) {
            return [];
        }
        $requested = $requestedBp ?? self::UNSAID_BP;
        $discounts = array_values(array_unique(array_filter([$requested, intdiv($requested, 2)], fn (int $bp): bool => $bp > 0)));

        try {
            $rates = VatRateSchedule::fromTable();
            $options = array_map(fn (int $bp): array => [
                'discount_bp' => $bp,
                'payable' => self::payable($revision, $bp, $rates),
                'currency' => $revision->currency,
            ], [...$discounts, 0]);
        } catch (Rejection|InvalidArgumentException|ValueError $failure) {
            // Verze, ze které nejde spočítat částku, volby nedá: řemeslník odpoví vlastními slovy.
            Log::warning('Volby slevy z nabídky nejde spočítat.', ['revision_id' => $revision->id, 'error' => $failure::class]);

            return [];
        }

        return [HandoffContent::DISCOUNT_OPTIONS => $options];
    }

    /**
     * Částka k zaplacení po slevě `$discountBp` (setiny procenta): částka každé položky zmenšená o slevu jako jedna
     * položka v téže sazbě, součty z výpočtu dokladu.
     *
     * @throws Rejection|InvalidArgumentException|ValueError
     */
    private static function payable(QuoteRevision $revision, int $discountBp, VatRateSchedule $rates): int
    {
        $lines = array_map(function (array $row) use ($discountBp): LineItem {
            $vatCode = $row['vat_code'] ?? null;
            $line = new LineItem(self::text($row['quantity'] ?? null), self::number($row['unit_price'] ?? null), self::text($row['vat_mode'] ?? null), is_string($vatCode) ? $vatCode : null);

            return new LineItem('1', ExactAmount::mulDiv($line->amount(), PriceBasis::WHOLE_BP - $discountBp, PriceBasis::WHOLE_BP), $line->vatMode, $line->vatCode);
        }, $revision->lines());

        return DocumentTotals::compute($lines, $revision->price_basis, LocalDate::fromString($revision->taxable_date), PaymentMethod::from($revision->payment_method), $rates)->payable;
    }

    /** @throws InvalidArgumentException */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : throw new InvalidArgumentException('Položka nabídky nemá textový sloupec.');
    }

    /** @throws InvalidArgumentException */
    private static function number(mixed $value): int
    {
        return is_int($value) ? $value : throw new InvalidArgumentException('Položka nabídky nemá celočíselnou cenu.');
    }
}
