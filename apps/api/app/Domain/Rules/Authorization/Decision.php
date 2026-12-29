<?php

namespace App\Domain\Rules\Authorization;

/**
 * Rozhodnutí o úkonu ({@see Authorization::decide()}, ADR 0051): nese najednou provedení, informování a dohody, které
 * se s úkonem potkaly. Provedení platí pro každý úkon: brána čte povolení, fronta zákaz a „napřed ukaž“, oznámení informování.
 */
final readonly class Decision
{
    /** @param  list<Reason>  $reasons */
    public function __construct(
        public Execution $execution,
        public Inform $inform,
        /** Dohody, které o úkonu mluví, v pořadí druhů; i ty, které nerozhodly ({@see Reason::$overruled}). Prázdné, když žádná neplatí. */
        public array $reasons,
    ) {}

    /** Úkon s oblastí bez dohody: Bára se zeptá a řemeslník se o úkonu dozví. */
    public static function withoutAgreement(): self
    {
        return new self(Execution::RequireApproval, Inform::Alert, []);
    }

    public function allowed(): bool
    {
        return $this->execution === Execution::Allow;
    }

    /** První dohoda, která o provedení říká `$says` (zákaz, „zeptej se“) a nepřebila ji jiná, i když se s jinou střetla; `null`, když žádná. */
    public function reason(Execution $says): ?Reason
    {
        return array_find($this->reasons, fn (Reason $reason): bool => $reason->says === $says && ! $reason->overruled);
    }

    /** První dohoda, kvůli které úkon sám proběhnout nesmí: zakazuje ho, říká „zeptej se“, nebo se střetla s jinou; `null`, když žádná. */
    public function holding(): ?Reason
    {
        return array_find($this->reasons, fn (Reason $reason): bool => $reason->decides()?->stricterThan(Execution::Allow) === true);
    }

    /** Dohoda, která úkon zakázala (první v pořadí), když je rozhodnutí zákaz; jinak `null`. */
    public function denial(): ?Reason
    {
        return $this->execution === Execution::Deny ? $this->reason(Execution::Deny) : null;
    }

    /**
     * Dvě dohody, kvůli jejichž střetu se Bára ptá ({@see Reason::$conflicts}): první střetlá v pořadí druhů a první, která
     * u téhož cíle říká opak. `null`, když se nic nestřetlo, nebo rozhodl zákaz odjinud.
     *
     * @return array{Reason, Reason}|null
     */
    public function crossing(): ?array
    {
        return $this->crossings()[0] ?? null;
    }

    /**
     * Všechny dvojice, kvůli jejichž střetu se Bára ptá, každá jednou a ve stejném pořadí jako {@see self::crossing()}.
     *
     * @return list<array{Reason, Reason}>
     */
    public function crossings(): array
    {
        $crossed = $this->execution === Execution::RequireApproval ? array_values(array_filter($this->reasons, fn (Reason $reason): bool => $reason->conflicts)) : [];
        $pairs = [];
        foreach ($crossed as $at => $one) {
            foreach (array_slice($crossed, $at + 1) as $other) {
                if ($other->target === $one->target && Precision::opposed($one, $other)) {
                    $pairs[] = [$one, $other];
                }
            }
        }

        return $pairs;
    }
}
