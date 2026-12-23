<?php

namespace App\Domain\Assistant\Subjects;

use Closure;
use LogicException;

/**
 * Vstupy, které tah vzal od subjektu, v pořadí subjektu: všechny nezodpovězené najednou
 * (návrh §1.3). Odpověď jde tam, odkud přišel poslední.
 *
 * @phpstan-import-type InputEnvelope from TurnInput
 * @phpstan-import-type CueEnvelope from TurnInput
 */
final readonly class TurnInputs
{
    /**
     * @param  list<TurnInput>  $items
     * @param  string|null  $personId  čí je subjekt (místnost člověka); `null` u místnosti bez člověka
     * @param  bool  $historyToEnd  historie sahá až do konce subjektu: vstup není zpráva subjektu (#731)
     * @param  (Closure(): array<string, mixed>)|null  $forModel  co k poslednímu vstupu dostane jen model tahu ({@see envelopeJson()})
     */
    public function __construct(
        public array $items,
        public ?string $personId,
        public bool $historyToEnd = false,
        private ?Closure $forModel = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /** Zpráva, před kterou končí historie tahu; `null` = historie sahá až do konce. */
    public function historyBefore(): ?string
    {
        return $this->historyToEnd ? null : $this->first()->id;
    }

    public function first(): TurnInput
    {
        return $this->items[0] ?? throw new LogicException('Tah nemá žádný vstup.');
    }

    public function last(): TurnInput
    {
        return $this->items[array_key_last($this->items) ?? -1] ?? throw new LogicException('Tah nemá žádný vstup.');
    }

    /**
     * Obaly vstupů pro model s časy v pásmu firmy ({@see TurnClock::timezone()}, #663): jediné místo,
     * odkud se obal vstupu bere. Berou ho i věta o změnách a kontrola odpovědi, proto bez `$forModel`. Čte ve firmě
     * z `CompanyContext` volajícího.
     *
     * @return list<InputEnvelope|CueEnvelope>
     */
    public function envelopes(): array
    {
        if ($this->items === []) {
            return [];
        }
        $timezone = TurnClock::timezone();

        return array_map(fn (TurnInput $input) => $input->envelope($timezone), $this->items);
    }

    /**
     * Obal vstupů pro model tahu (vrstva 6) jako JSON; poslední vstup nese před svými poli i to, co subjekt dává jen
     * modelu tahu (`$forModel`): pole obalu to nepřepíše, obal ho přepíše.
     */
    public function envelopeJson(): string
    {
        $envelopes = $this->envelopes();
        $last = array_pop($envelopes);
        if ($last !== null) {
            $envelopes[] = [...($this->forModel === null ? [] : ($this->forModel)()), ...$last];
        }

        return json_encode($envelopes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
