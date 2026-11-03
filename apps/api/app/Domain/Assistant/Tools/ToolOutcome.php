<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Result;

/**
 * Výsledek volání nástroje: instruktivní text pro model, i při odmítnutí (návrh §1.3), a odkazy
 * na to, co volání v datech zanechalo. Krok tahu nese jen odkazy, text se do něj neukládá.
 */
final readonly class ToolOutcome
{
    public function __construct(
        public string $text,
        public bool $isError = false,
        public ?string $actionInvocationId = null,
        public ?string $proposalId = null,
    ) {}

    public static function error(string $text): self
    {
        return new self($text, isError: true);
    }

    /**
     * Výsledek doménové akce: chyba, když akce neprošla. Text skládá nástroj z dat výsledku,
     * ne z příznaku `replayed`, aby byl po obnově stejný.
     */
    public static function fromAction(Result $result, string $text): self
    {
        return new self($text, ! $result->ok(), $result->invocationId);
    }
}
