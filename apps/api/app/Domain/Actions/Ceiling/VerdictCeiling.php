<?php

namespace App\Domain\Actions\Ceiling;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\Verdict;

/**
 * Strop verdiktu (#344): nejpřísnější rozhodnutí třídy rizika, které se pod ním ještě provede,
 * a zákazník, v jehož rozsahu brána rozhodla. Nese ho aktér ({@see Actor::under()}) a vynucuje
 * `Actions::run`: akci přísnější než strop odmítne `above_ceiling`, akci jiného zákazníka než
 * rozsahu `outside_ceiling_scope` (zákazník B textem „týká se pana Nováka“ nedostane povolení
 * zákazníka A). Akce bez stropu (parťák mimo bránu) se chová jako dřív.
 *
 * Strop nastaví brána nástrojů z rozhodnutí o volání ({@see gate()}), schválený odložený příkaz
 * ({@see approved()}) a šablona režimu ({@see template()}) výslovně.
 */
final readonly class VerdictCeiling
{
    public const string ABOVE_CEILING = 'above_ceiling';

    public const string OUTSIDE_SCOPE = 'outside_ceiling_scope';

    private function __construct(
        /** Nejpřísnější rozhodnutí třídy rizika, které se pod stropem provede. */
        public Verdict $limit,
        /** Zákazník rozsahu (`null` = volání bez zákazníka); u stropu bez rozsahu nic neznamená. */
        public ?string $personId,
        /** Ověřuje strop zákazníka akce? */
        public bool $scoped,
    ) {}

    /**
     * Strop z rozhodnutí brány o volání nástroje v rozsahu zákazníka `$personId`, kterého se volání
     * týká (z tahu nebo z načteného agregátu, nikdy z argumentu modelu). Proveď a proveď a oznam
     * pustí akce do svého verdiktu; navrhni a odmítni jen volné akce (třeba založení návrhu), nic,
     * co by mělo čekat na řemeslníka.
     */
    public static function gate(Verdict $verdict, ?string $personId): self
    {
        return new self($verdict->executes() ? $verdict : Verdict::Execute, $personId === null ? null : strtolower($personId), true);
    }

    /**
     * Schválený odložený příkaz: řemeslník souhlasil s konkrétním příkazem, provede se i to, co by
     * jinak byl návrh. Odmítnutí třídy rizika platí dál (`Actions::run` ho vrací dřív).
     */
    public static function approved(): self
    {
        return new self(Verdict::Propose, null, false);
    }

    /**
     * Šablona režimu (šablona předání): text z kódu, ne z modelu, smí ven bez řemeslníka (návrh
     * §1.3). Hranice odchozích zpráv platí dál.
     */
    public static function template(): self
    {
        return new self(Verdict::Propose, null, false);
    }

    /**
     * Pustila brána akci, protože řemeslník parťákovi oblast povolil (proveď a oznam)? `Actions::run`
     * před pevnými hranicemi ověřil, že akce do stropu i rozsahu patří, takže povolení platí pro
     * její typ i jejího zákazníka. Podle toho pevné hranice a modul strany pustí parťáka v rozhovoru
     * se zákazníkem za stranu řemeslníka (zakladatel 3. 11. 2026: „Potvrdit i držet čas na práci“).
     */
    public function grantsArea(): bool
    {
        return $this->limit === Verdict::ExecuteAndNotify;
    }

    /**
     * Odmítnutí akce, kterou strop nepustí, nebo `null`.
     *
     * @param  RiskDecision  $decision  rozhodnutí třídy rizika pro skutečný typ akce a jejího zákazníka
     * @param  string|null  $customerId  zákazník, kterého se akce týká (z načteného agregátu), `null` = žádný
     */
    public function refusal(RiskDecision $decision, ?string $customerId): ?Rejection
    {
        if ($this->scoped && $customerId !== null && strtolower($customerId) !== $this->personId) {
            return new Rejection(self::OUTSIDE_SCOPE, 'Akce se týká jiného zákazníka, než pro kterého brána rozhodla: neprovede se.', ['risk_class' => $decision->riskClass]);
        }

        return $decision->verdict->severity() > $this->limit->severity()
            ? new Rejection(self::ABOVE_CEILING, 'Akce je přísnější, než brána pustila: neprovede se.', [
                'risk_class' => $decision->riskClass,
                'verdict' => $decision->verdict->value,
                'ceiling' => $this->limit->value,
            ])
            : null;
    }
}
