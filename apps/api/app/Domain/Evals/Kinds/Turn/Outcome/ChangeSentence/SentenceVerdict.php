<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence;

/**
 * Výsledek ověření jedné věty o změnách ({@see ChangeSentenceCheck::verify()}).
 */
final readonly class SentenceVerdict
{
    /**
     * @param  string|null  $sentence  `null` = věta nevznikla
     * @param  array<string, mixed>  $data  data, ze kterých vznikla
     * @param  list<string>  $problems  co selhalo mimo soudce
     * @param  list<array{claim: string, verdict: string, reason: string}>  $claims  verdikty tvrzení
     * @param  int|null  $naturalness  jak moc věta zní jako člověk, 1 až 5, podle soudce
     */
    public function __construct(
        public ?string $sentence,
        public array $data,
        public array $problems,
        public array $claims,
        public ?int $naturalness = null,
    ) {}

    public static function failed(string $problem): self
    {
        return new self(null, [], [$problem], []);
    }

    /**
     * @return list<string>
     */
    public function failures(): array
    {
        $failed = array_values(array_filter($this->claims, fn (array $claim) => $claim['verdict'] !== 'holds'));

        return [...$this->problems, ...array_map(fn (array $claim) => sprintf('soudce: „%s“ %s (%s)', $claim['claim'], $claim['verdict'] === 'unsure' ? 'neví' : 'neplatí', $claim['reason']), $failed)];
    }
}
