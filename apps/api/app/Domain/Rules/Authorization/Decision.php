<?php

namespace App\Domain\Rules\Authorization;

/**
 * Rozhodnutí o úkonu ({@see Authorization::decide()}, ADR 0051): nese najednou provedení, informování a dohody, které
 * rozhodly. Provedení platí pro každý úkon: brána čte povolení, fronta zákaz a „napřed ukaž“, oznámení informování.
 */
final readonly class Decision
{
    /** @param  list<Reason>  $reasons */
    public function __construct(
        public Execution $execution,
        public Inform $inform,
        /** Dohody, které se s úkonem potkaly, v pořadí druhů; i ty, které přebila konkrétnější. Prázdné, když žádná neplatí. */
        public array $reasons,
    ) {}

    /** Úkon s oblastí bez dohody: Bára se zeptá a řemeslník se o úkonu dozví. */
    public static function withoutAgreement(): self
    {
        return new self(Execution::RequireApproval, Inform::Alert, []);
    }

    /**
     * Provedení úkonu, o kterém žádný druh dohod nemluví. Úkon s oblastí se ptá, jestli ho Bára smí provést sama: bez
     * dohody se zeptá. Úkon bez oblasti (odpověď zákazníkovi, zpráva, která už čeká ve frontě) se na samostatnost neptá,
     * o té rozhodl jeho vznik: když ho žádná dohoda nedrží, smí proběhnout.
     */
    public static function unvoiced(Act $act): self
    {
        return $act->area === null ? new self(Execution::Allow, Inform::Alert, []) : self::withoutAgreement();
    }

    public function allowed(): bool
    {
        return $this->execution === Execution::Allow;
    }

    /** První dohoda, která o provedení rozhodla `$says` (zákaz, „zeptej se“), nebo `null`. */
    public function reason(Execution $says): ?Reason
    {
        return array_find($this->reasons, fn (Reason $reason): bool => $reason->says === $says && ! $reason->overruled);
    }

    /** Dohoda, která úkon zakázala (první v pořadí), když je rozhodnutí zákaz; jinak `null`. */
    public function denial(): ?Reason
    {
        return $this->execution === Execution::Deny ? $this->reason(Execution::Deny) : null;
    }

    /**
     * Zakazují úkon jen dohody, které platí u některé z možných zakázek zákazníka ({@see Reason::$scopeUncertain})? Pak
     * nic neodejde a Bára se zeptá, které zakázky se úkon týká; karta takový zákaz v žádost o schválení nezmění
     * (ADR 0051, invariant 2). Ostatní zákazy z dohod dal řemeslník a jednu zprávu smí pustit sám
     * ({@see Act::$releasedByMember}).
     */
    public function asksScope(): bool
    {
        return $this->execution === Execution::Deny
            && array_all($this->reasons, fn (Reason $reason): bool => $reason->says !== Execution::Deny || $reason->overruled || $reason->scopeUncertain);
    }
}
