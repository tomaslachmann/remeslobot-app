<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Units\Quantity\Quantity;
use App\Domain\Units\Unit;
use App\Support\Json\JsonObjects;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Str;

/**
 * Nabídka na stránce portálu (#274 část C): poslední odeslaná verze, kterou zákazník vidí, s položkami
 * a částkou ze snímku verze (žádný vlastní výpočet peněz; částku s větou o dani dá {@see QuoteRevision::spokenPayable()}), platnost a stav.
 * K nabídce jde vždy poslat dotaz; „Přijímám“ jen k nabídce, která na přijetí čeká, má platnou částku
 * a jen když portál umí jednorázový kód (`$offersAcceptance`, ADR 0005).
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
     * @param  string|null  $state  `accepted`, `lapsed` nebo `closed`; `null` = čeká na zákazníka
     * @param  string|null  $acceptKey  klíč formuláře „Přijímám“; `null` = přijetí se nenabízí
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
    ) {}

    /** @param  list<array<string, mixed>>  $lines  položky verze ({@see QuoteRevision::linesOf()}) */
    public static function of(Quote $quote, QuoteRevision $revision, array $lines, LocalDate $today, bool $offersAcceptance): self
    {
        $state = match (true) {
            $quote->state === Quote::ACCEPTED => 'accepted',
            $quote->state !== Quote::SENT => 'closed',
            $revision->lapsedOn($today) => 'lapsed',
            default => null,
        };
        $total = $revision->spokenPayable();
        $until = $revision->validUntil();
        $computed = JsonObjects::listed($revision->totals['lines'] ?? null);

        return new self(
            $quote->id,
            $revision->id,
            array_map(fn (array $line, int $index) => self::line($line, $computed[$index] ?? [], $revision->currency), $lines, array_keys($lines)),
            $total,
            $until === null ? null : SpokenTime::date($until),
            $state,
            (string) Str::uuid7(),
            $offersAcceptance && $state === null && $total !== null ? (string) Str::uuid7() : null,
        );
    }

    /**
     * Položka verze a její částky ze snímku součtů (stejný index, `QuoteRevision::write()`).
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $computed
     * @return Line
     */
    private static function line(array $line, array $computed, string $currency): array
    {
        $unit = is_string($line['unit'] ?? null) ? Unit::tryFrom($line['unit']) : null;
        $quantity = is_numeric($line['quantity'] ?? null) ? (new Quantity((float) $line['quantity']))->spoken() : '';

        return [
            'name' => is_string($line['name'] ?? null) ? $line['name'] : '',
            'quantity' => trim($quantity.' '.($unit?->label() ?? '')),
            'amount' => is_int($computed['total'] ?? null) ? SpokenAmount::of($computed['total'], $currency) : null,
        ];
    }
}
