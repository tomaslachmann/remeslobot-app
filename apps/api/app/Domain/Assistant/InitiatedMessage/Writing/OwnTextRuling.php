<?php

namespace App\Domain\Assistant\InitiatedMessage\Writing;

use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Reason;

/**
 * Co dohody řekly o jednom vlastním textu (`OwnTextAgreement::ruling()`, ADR 0051), spočítané jednou na volání:
 * čte z něj pojistka zákaz, nástroj to, jestli zpráva potřebuje souhlas, i karta své „proč“.
 *
 * Zakázku, kterou nedal kód (navrhl ji model v tahu řemeslníka), Bára jen navrhuje.
 * Když jsou s ní dohody mírnější než bez ní ({@see self::$unconfirmed}), samo nic neodejde: zpráva jde na kartu se
 * zakázkou a řemeslník ji potvrdí (zakladatel 27. 12. 2026: „Potvrdit na kartě (Recommended)“). Špatně zvolená zakázka
 * by jinak obešla zákaz jiné zakázky stejně jako „zeptej se“ zákazníka.
 */
final readonly class OwnTextRuling
{
    public function __construct(
        /** Rozhodnutí o zprávě s její zakázkou; zprávu bez zakázky drží dohody všech otevřených zakázek zákazníka. */
        public Decision $decision,
        /** Ptá se Bára kvůli tomuhle rozhodnutí (dohoda „zeptej se“, nebo žádná a port brány zprávu nepustil)? */
        public bool $asks,
        /** Rozhodnutí o téže zprávě, kdyby se nevědělo, které zakázky se týká; `null`, když zakázku nemá nebo ji dal kód. */
        public ?Decision $unconfirmed,
        /** Předává tah slova člena z jeho odpovědi? Pak ho „zeptej se“ nedrží, zákaz ano. */
        private bool $relaysMember,
        /** @var list<string> Lidé zprávy vedle člověka místnosti (`StopPeople::ofText()`), jak je nesl posouzený úkon. */
        public array $others = [],
    ) {}

    /** Potvrzuje řemeslník zakázku, kterou Bára navrhla: jsou s ní dohody mírnější než bez ní? */
    public function confirmsJob(): bool
    {
        return $this->unconfirmed !== null && $this->holding($this->unconfirmed)->stricterThan($this->holding($this->decision));
    }

    /** Potřebuje zpráva souhlas řemeslníka? Zákaz kartu nemá, čte ho pojistka modulu psaní. */
    public function needsApproval(): bool
    {
        return $this->asks || $this->confirmsJob();
    }

    /**
     * Řekne karta, kterou zakázku Bára myslí? Ano, když ji řemeslník potvrzuje, a i tehdy, když se Bára ptá a o zprávě
     * mluví dohoda některé otevřené zakázky zákazníka: bez zakázky by nebylo vidět, ke které věci se souhlas váže.
     */
    public function namesJob(): bool
    {
        return $this->unconfirmed !== null && $this->needsApproval()
            && ($this->confirmsJob() || array_any($this->unconfirmed->reasons, fn (Reason $reason): bool => $reason->scopeUncertain && ! $reason->overruled));
    }

    /**
     * Dohody, kvůli kterým se Bára ptá: „zeptej se“ o téhle zprávě a ty, které by ji bez potvrzené zakázky držely.
     * Přebitou dohodu nejmenuje, ta nerozhodla.
     *
     * @return list<Reason>
     */
    public function asking(): array
    {
        $deciding = fn (Decision $decision): array => array_filter($decision->reasons, fn (Reason $reason): bool => $reason->says === $decision->execution && ! $reason->overruled);

        return [...($this->asks ? $deciding($this->decision) : []), ...($this->unconfirmed !== null && $this->confirmsJob() ? $deciding($this->unconfirmed) : [])];
    }

    /** Čím rozhodnutí zprávu drží: předání slov člena „zeptej se“ nedrží. */
    private function holding(Decision $decision): Execution
    {
        return $this->relaysMember && $decision->execution === Execution::RequireApproval ? Execution::Allow : $decision->execution;
    }
}
