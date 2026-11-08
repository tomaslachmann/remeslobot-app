<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence;

/**
 * Výsledek ověření jedné věty o změnách ({@see ChangeSentenceCheck::verify()}). Verdikty tvrzení
 * doplní až `evals:conclude`.
 */
final readonly class SentenceVerdict
{
    /**
     * @param  string|null  $sentence  `null` = věta nevznikla
     * @param  array<string, mixed>  $data  data, ze kterých vznikla
     * @param  list<string>  $problems  co selhalo mimo soudce
     */
    public function __construct(
        public ?string $sentence,
        public array $data,
        public array $problems,
    ) {}

    public static function failed(string $problem): self
    {
        return new self(null, [], [$problem]);
    }
}
