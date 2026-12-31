<?php

namespace App\Domain\Evals\Running\Conclusion;

/**
 * Verdikt soudce k jedné položce (řádek `sol-verdicts.json`). Úspěch je jen `holds` u každého
 * tvrzení, které o výsledku rozhoduje (výchozí jsou všechna, {@see self::failures()}); `unsure` je u něj selhání. Položka bez verdiktu je „neposouzeno“,
 * selhání a nikdy úspěch (ADR 0045, #569).
 */
final readonly class JudgeVerdict
{
    /**
     * @param  list<array{claim: string, verdict: string, reason: string}>  $claims
     * @param  string|null  $notJudgedReason  proč verdikt není; `null` = posouzeno
     * @param  bool  $charged  `false` = položku s tímtéž id už v běhu zaplatil jiný záznam
     */
    public function __construct(
        public array $claims,
        public ?int $naturalness,
        public ?int $costMicroUsd,
        public ?string $model,
        public ?string $notJudgedReason = null,
        public bool $charged = true,
    ) {}

    public static function notJudged(string $reason): self
    {
        return new self([], null, null, null, $reason);
    }

    public function judged(): bool
    {
        return $this->notJudgedReason === null;
    }

    /**
     * Popis každého rozhodujícího tvrzení, které neprošlo, nebo jedno „neposouzeno“.
     *
     * @param  int|null  $deciding  kolik prvních tvrzení rozhoduje; `null` = všechna
     * @return list<string>
     */
    public function failures(?int $deciding = null): array
    {
        if ($this->notJudgedReason !== null) {
            return ["neposouzeno: {$this->notJudgedReason}"];
        }

        $failed = array_filter(array_slice($this->claims, 0, $deciding), fn (array $claim) => $claim['verdict'] !== 'holds');

        return array_values(array_map(fn (array $claim) => sprintf('soudce: „%s“ %s (%s)', $claim['claim'], $claim['verdict'] === 'unsure' ? 'neví' : 'neplatí', $claim['reason']), $failed));
    }

    /** Tentýž verdikt u další varianty se stejnou položkou: soudce ji posoudil a účtoval jednou. */
    public function reused(): self
    {
        return new self($this->claims, $this->naturalness, $this->costMicroUsd, $this->model, $this->notJudgedReason, false);
    }
}
