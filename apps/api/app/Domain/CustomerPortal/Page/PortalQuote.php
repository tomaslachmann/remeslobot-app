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
 * a jen když portál odkazu nabízí jednorázový kód (`$offersAcceptance`, ADR 0005). „Přijímám“ nejdřív kód
 * vyžádá (`requestKey`); když k verzi čeká platný kód, stránka místo toho ukáže pole kódu a přijetí
 * s klíčem, na který je kód vázaný (`acceptKey`), a znovu vyžádání kódu. Když o dani verze nejde
 * říct pravdivou větu ({@see QuoteRevision::spokenPayable()}), stránka neukáže ani částky položek: u smíšené
 * daně by část byla bez DPH a část s ní a nic by je neodlišilo (TODO(#487)).
 *
 * Stav `closed` (odmítnutá nebo prošlá nabídka) dnes nic nenastavuje; stránka ho přesto drží bez přijetí,
 * ať nabídka mimo `sent` nikdy nedostane „Přijímám“.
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
     * @param  string|null  $requestKey  klíč formuláře, který vyžádá kód; `null` = přijetí se nenabízí
     * @param  string|null  $acceptKey  klíč formuláře přijetí s kódem, na který je čekající kód vázaný; `null` = kód nečeká
     */
    public function __construct(
        public string $quoteId,
        public string $revisionId,
        public array $lines,
        public ?string $total,
        public ?string $validUntil,
        public ?string $state,
        public string $questionKey,
        public ?string $requestKey,
        public ?string $acceptKey = null,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $lines  položky verze ({@see QuoteRevision::linesOf()})
     * @param  string|null  $pendingKey  klíč formuláře čekajícího kódu k verzi, nebo `null`
     */
    public static function of(Quote $quote, QuoteRevision $revision, array $lines, LocalDate $today, bool $offersAcceptance, ?string $pendingKey = null): self
    {
        $until = $revision->validUntil();
        $state = match (QuoteRevision::customerState($quote->state, $until, $today)) {
            Quote::ACCEPTED => Quote::ACCEPTED,
            Quote::LAPSED => Quote::LAPSED,
            Quote::SENT => null,
            default => 'closed',
        };
        $total = $revision->spokenPayable();
        $acceptable = $offersAcceptance && $state === null && $total !== null;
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
            $acceptable ? $pendingKey : null,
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
        $quantity = is_numeric($line['quantity'] ?? null) ? (new Quantity((float) $line['quantity']))->spoken() : '';

        return [
            'name' => is_string($line['name'] ?? null) ? $line['name'] : '',
            'quantity' => trim($quantity.' '.($unit?->label() ?? '')),
            'amount' => is_int($computed['total'] ?? null) ? SpokenAmount::of($computed['total'], $currency) : null,
        ];
    }
}
