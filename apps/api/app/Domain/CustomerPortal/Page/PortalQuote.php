<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Documents\Printing\Typeset;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Units\Quantity\Quantity;
use App\Domain\Units\Unit;
use App\Support\Json\JsonObjects;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Str;

/**
 * Nabídka na stránce portálu (#274 část C): poslední odeslaná verze, kterou zákazník vidí, s položkami
 * a částkou ze snímku verze (žádný vlastní výpočet peněz; částku s větou o dani dá {@see QuoteRevision::spokenPayable()}), platnost a stav.
 * K nabídce jde vždy poslat dotaz; „Přijímám“ (`acceptKey`) jen k nabídce, která na přijetí čeká a má platnou
 * částku, a to jedním krokem bez kódu (rozhodnutí zakladatele 4. 12. 2026, ADR 0005). Když o dani verze nejde
 * říct pravdivou větu ({@see QuoteRevision::spokenPayable()}), stránka neukáže ani částky položek: u smíšené
 * daně by část byla bez DPH a část s ní a nic by je neodlišilo (TODO(#487)).
 *
 * „Odmítám“ (`declineKey`, #1542) jde ke každé nabídce, která na zákazníka čeká, i bez pravdivé věty o dani: odmítnutí
 * žádnou částku nepotvrzuje. Odmítnutá nabídka má vlastní stav `declined` (odmítl ji zákazník, nebo řemeslník zakázku
 * uzavřel jako ztracenou, #1534); stažená a prošlá jsou `closed`. Mimo čekání se nenabízí ani přijetí, ani odmítnutí.
 *
 * Když řemeslník nabídku upravuje a novější verze ještě neodešla (`updating`, {@see SentQuotes::withNewerVersion()}),
 * stránka to řekne a přijetí nenabídne (zakladatel 25. 12. 2026); odmítnout ji jde dál.
 *
 * Texty jsou v `lang/cs/portal.php` pod `portal.quote.`; stav je klíč jejich textu.
 *
 * @phpstan-type Line array{name: string, quantity: string, amount: string|null}
 */
final readonly class PortalQuote
{
    /**
     * @param  list<Line>  $lines
     * @param  string|null  $total  částka k úhradě s větou o dani; `null`, když o ní nejde říct pravdu
     * @param  string|null  $state  `accepted`, `lapsed`, `declined`, `closed` nebo `updating`; `null` = čeká na zákazníka
     * @param  string|null  $acceptKey  klíč formuláře přijetí; `null` = přijetí se nenabízí
     * @param  string|null  $declineKey  klíč formuláře odmítnutí; `null` = odmítnutí se nenabízí
     * @param  bool  $pdfReady  PDF zobrazené verze je hotové; jinak (render čeká nebo selhal) stránka nic nenabízí a o PDF
     *                          mlčí (rozhodnutí zakladatele 13. 12. 2026, #2009)
     */
    public function __construct(
        public string $quoteId,
        public string $revisionId,
        public array $lines,
        public ?string $total,
        public ?string $validUntil,
        public ?string $state,
        public string $questionKey,
        public ?string $acceptKey,
        public ?string $declineKey = null,
        public bool $pdfReady = false,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $lines  položky verze ({@see QuoteRevision::linesOf()})
     * @param  bool  $newerWaiting  nad ukázanou verzí čeká novější, ještě neodeslaná
     */
    public static function of(Quote $quote, QuoteRevision $revision, array $lines, LocalDate $today, bool $pdfReady = false, bool $newerWaiting = false): self
    {
        $until = $revision->validUntil();
        $state = match (QuoteRevision::customerState($quote->state, $until, $today)) {
            Quote::ACCEPTED => Quote::ACCEPTED,
            Quote::LAPSED => Quote::LAPSED,
            Quote::DECLINED => Quote::DECLINED,
            Quote::SENT => null,
            default => 'closed',
        };
        $declinable = $state === null;
        $state = $declinable && $newerWaiting ? 'updating' : $state;
        $total = $revision->spokenPayable();
        $acceptable = $state === null && $total !== null;
        $computed = JsonObjects::listed($revision->totals['lines'] ?? null);
        // Pořadí položek je `position` ze snímku, ne pořadí, ve kterém je volající přečetl.
        usort($lines, fn (array $a, array $b): int => self::position($a) <=> self::position($b));

        return new self(
            $quote->id,
            $revision->id,
            array_map(fn (array $line) => self::line($line, $total === null ? null : self::computed($computed, $line), $revision->currency), $lines),
            $total,
            $until === null ? null : SpokenTime::date($until),
            $state,
            (string) Str::uuid7(),
            $acceptable ? (string) Str::uuid7() : null,
            $declinable ? (string) Str::uuid7() : null,
            $pdfReady,
        );
    }

    /**
     * Částky položky ze snímku součtů: součty jsou v pořadí položek, položka `position` je na indexu `position - 1`
     * (`QuoteRevision::write()`), ať je pořadí čtení položek jakékoli.
     *
     * @param  list<array<string, mixed>>  $computed
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private static function computed(array $computed, array $line): array
    {
        return $computed[self::position($line) - 1] ?? [];
    }

    /** @param  array<string, mixed>  $line */
    private static function position(array $line): int
    {
        return is_numeric($line['position'] ?? null) ? (int) $line['position'] : 0;
    }

    /**
     * Položka verze a její částky ze snímku součtů; bez `$computed` (o dani verze nejde říct pravdu) bez částky.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>|null  $computed
     * @return Line
     */
    private static function line(array $line, ?array $computed, string $currency): array
    {
        $unit = is_string($line['unit'] ?? null) ? Unit::tryFrom($line['unit']) : null;
        $quantity = is_numeric($line['quantity'] ?? null) ? new Quantity((float) $line['quantity']) : null;

        return [
            'name' => is_string($line['name'] ?? null) ? $line['name'] : '',
            'quantity' => $quantity?->withUnit($unit) ?? ($unit?->label() ?? ''),
            // Řádek slevy má zápornou částku: s typografickým minus jako v PDF a na kartě.
            'amount' => is_int($computed['total'] ?? null) ? str_replace('-', Typeset::MINUS, SpokenAmount::of($computed['total'], $currency)) : null,
        ];
    }
}
