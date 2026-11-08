<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Proposals\Types\Question\Contents\Text\TextContent;

/**
 * Otázka větou parťáka, jak ji mají `ask_tradesman` i `ask_for_decision` (#715): meze vstupu, možnosti
 * odpovědi a položení přes {@see TurnQuestion}. Popis otázky a případné odkazy na čekající otázky si
 * každý nástroj určuje sám, protože mluví v jiném rozhovoru.
 *
 * Meze vstupu (review #379 S2): otázka je jedna věta na displeji telefonu (≤ 500 znaků), možnosti jsou
 * tlačítka odpovědi (≤ 6, aby se vešly na obrazovku bez posouvání, každá ≤ 80 znaků, nejvýš dva
 * řádky tlačítka). Schéma není strict, takže meze ověří brána (krok `tool_input`) a do rozpočtu
 * strict schémat se nepočítají.
 */
final readonly class TextQuestion
{
    public const int MAX_QUESTION_LENGTH = 500;

    public const int MAX_OPTIONS = 6;

    public const int MAX_OPTION_LENGTH = 80;

    /** Možnosti jsou tlačítka odpovědi řemeslníka (#398, #399). */
    private const string OPTIONS_DESCRIPTION = 'Odpovědi, ze kterých řemeslník vybere ťuknutím. Každá je jeho odpověď v 1. osobě, '
        .'jak by ji řekl on sám (třeba „Ano, ve čtvrtek můžu“, „Ne“), a odpovídá na celou otázku. '
        .'Možnosti nikdy neskládej z odpovědí na různé dotazy (třeba „Ano a kartou“, „Ano a hotově“, „Ne a kartou“): '
        .'otázka na víc rozhodnutí je bez možností. '
        .'Žádná možnost není z tvého pohledu a nežádá po tobě úkon, který nemáš mezi nástroji. '
        .'Řemeslník smí vždy odpovědět i vlastními slovy, proto možnost „jiná odpověď“ nepřidávej.';

    /** Stejná věta v popisu i ve výsledcích: odkaz na čekající otázku nesmí spolknout další dotaz (#397). */
    public const string ANOTHER = 'Jestli od řemeslníka potřebuješ ještě jiné rozhodnutí, polož další otázku hned.';

    /** Instruktivní výsledek pro model (návrh §1.3): odpověď nemá, nic na ní závislé neslibuje. */
    public const string ASKED = 'Otázka čeká na řemeslníka. Odpověď zatím nemáš; nic, co na ní závisí, neslibuj. '.self::ANOTHER;

    public function __construct(private TurnQuestion $question) {}

    /** Vlastnosti schématu `question` a `options`, s popisem otázky daným nástrojem. */
    public static function properties(string $questionDescription): string
    {
        return '"question":{"type":"string","maxLength":'.self::MAX_QUESTION_LENGTH.',"description":"'.$questionDescription.'"},'
            .'"options":{"type":"array","maxItems":'.self::MAX_OPTIONS.',"items":{"type":"string","maxLength":'.self::MAX_OPTION_LENGTH.'},"description":"'.self::OPTIONS_DESCRIPTION.'"}';
    }

    /** Položí otázku z `question` a `options`, případně místo čekající otázky `$replaces`. */
    public function ask(ToolCall $call, ToolRun $run, ?string $replaces = null): ToolOutcome
    {
        $question = $call->input['question'] ?? null;
        if (! is_string($question)) {
            return ToolOutcome::error('Pro novou otázku pošli question.');
        }

        $options = $call->input['options'] ?? [];
        $content = ['kind' => TextContent::NAME, 'text' => $question, ...($options === [] ? [] : ['options' => $options])];

        return $this->question->ask($call, $run, $content, self::ASKED, replaces: $replaces);
    }
}
