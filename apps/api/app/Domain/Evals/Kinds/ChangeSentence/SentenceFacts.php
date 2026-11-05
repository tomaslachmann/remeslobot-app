<?php

namespace App\Domain\Evals\Kinds\ChangeSentence;

/**
 * Co jde o větě ověřit kódem nad známými daty: délka a kolik jmen z případu obsahuje. Jen pro eval,
 * v produkci větě rozumí model (ADR 0041). Jméno se hledá podle kmene z případu (`Novák` najde
 * i „Novákové“). Počet čekajících věcí soudí soudce: lidsky řečený počet kód nespočítá.
 */
final readonly class SentenceFacts
{
    private const int MAX_PEOPLE = 2;

    /**
     * @param  list<string>  $names  kmeny jmen, která věta obsahuje
     */
    public function __construct(
        public int $length,
        public array $names,
    ) {}

    /** @param  list<string>  $stems */
    public static function of(string $sentence, array $stems): self
    {
        $found = array_values(array_filter($stems, fn (string $stem) => preg_match('/(?<!\p{L})'.preg_quote($stem, '/').'\p{L}*/u', $sentence) === 1));

        return new self(mb_strlen($sentence), $found);
    }

    /**
     * @return list<string>
     */
    public function failures(): array
    {
        return count($this->names) > self::MAX_PEOPLE ? [sprintf('kód: věta jmenuje %d lidí (%s), smí nejvýš %d', count($this->names), implode(', ', $this->names), self::MAX_PEOPLE)] : [];
    }
}
