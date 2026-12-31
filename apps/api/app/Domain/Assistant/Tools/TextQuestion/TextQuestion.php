<?php

namespace App\Domain\Assistant\Tools\TextQuestion;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TopicCards;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Proposals\Types\Question\Contents\Text\TextContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;

/**
 * Otázka větou parťáka, jak ji mají `ask_tradesman` i `ask_for_decision` (#715): meze vstupu, možnosti
 * odpovědi a položení přes {@see TurnQuestion}. Popis otázky, větu po položení a případné odkazy na
 * čekající otázky si každý nástroj určuje sám, protože mluví v jiném rozhovoru.
 *
 * Meze vstupu (review #379 S2): otázka je jedna věta na displeji telefonu (≤ 500 znaků), možnosti jsou
 * tlačítka odpovědi (≤ 6, aby se vešly na obrazovku bez posouvání, každá ≤ 80 znaků, nejvýš dva
 * řádky tlačítka). Schéma není strict, takže meze ověří brána (krok `tool_input`) a do rozpočtu
 * strict schémat se nepočítají.
 *
 * Téma rozhodnutí (`topic_kind`, {@see DecisionTopic}) určí model a otázka ho nese; k jednomu tématu čeká
 * nejvýš jedna karta ({@see OneCardPerTopic}, #1181). Bez tématu otázka žádné nemá; nástupce z `replaces` bez
 * tématu převezme téma předchůdce, stejně jako nástupce předání ({@see TopicCards}).
 */
final readonly class TextQuestion
{
    public const int MAX_QUESTION_LENGTH = 500;

    public const int MAX_OPTIONS = 6;

    public const int MAX_OPTION_LENGTH = 80;

    /** Možnosti jsou tlačítka odpovědi řemeslníka (#398, #399). */
    private const string OPTIONS_DESCRIPTION = 'Odpovědi, ze kterých řemeslník vybírá. Každá je jeho odpověď v 1. osobě, '
        .'jak by ji řekl on sám (třeba „Ano, ve čtvrtek můžu“, „Ne“), a odpovídá na celou otázku. '
        .'Možnosti nikdy neskládej z odpovědí na různé dotazy (třeba „Ano a kartou“, „Ano a hotově“, „Ne a kartou“): '
        .'otázka na víc rozhodnutí je bez možností. '
        .'Žádná možnost není z tvého pohledu a nežádá po tobě úkon, který nemáš mezi nástroji. '
        .'Řemeslník smí vždy odpovědět i vlastními slovy, proto možnost „jiná odpověď“ nepřidávej.';

    /** Téma rozhodnutí (#1181); stejný výčet jako `topic_kind` u předání. */
    private const string TOPIC_DESCRIPTION = 'Povinné. O čem řemeslník otázkou rozhoduje: discount (sleva), complaint (reklamace), '
        .'work_date (nový termín práce; už domluvený je v záznamu zakázky), payment (jestli je faktura zaplacená), other (cokoli jiného). K jednomu tématu kromě other čeká u řemeslníka nejvýš jedna karta, '
        .'i karta termínu, kterou založilo podržení: když už čeká, nová otázka nevznikne a dostaneš ID čekající karty.';

    /** Bez tématu by se pojistka „jedno rozhodnutí, jedna karta“ obešla (zkouška 18. 11., scénář 11). */
    public const string NO_TOPIC = 'Pošli topic_kind: o čem řemeslník otázkou rozhoduje (discount, complaint, work_date, payment, nebo other, když nic z toho nesedí). Nic se nezaložilo.';

    public function __construct(private TurnQuestion $question, private OneCardPerTopic $topics) {}

    /** Vlastnosti schématu `question`, `options` a `topic_kind`, s popisem otázky daným nástrojem. */
    public static function properties(string $questionDescription): string
    {
        return '"question":{"type":"string","maxLength":'.self::MAX_QUESTION_LENGTH.',"description":"'.$questionDescription.'"},'
            .'"options":{"type":"array","maxItems":'.self::MAX_OPTIONS.',"items":{"type":"string","maxLength":'.self::MAX_OPTION_LENGTH.'},"description":"'.self::OPTIONS_DESCRIPTION.'"},'
            .'"'.DecisionTopic::FIELD.'":{"type":"string","enum":'.json_encode(DecisionTopic::TOPICS, JSON_THROW_ON_ERROR).',"description":"'.self::TOPIC_DESCRIPTION.'"}';
    }

    /**
     * Položí otázku z `question`, `options` a `topic_kind`, s ověřenou slevou a nabídkou, o kterou zákazníkovi jde
     * (`$request`), případně místo čekající otázky `$replaces`; model dostane `$asked`, nebo ID karty, která k tématu už čeká.
     *
     * @param  array<string, mixed>  $request
     */
    public function ask(ToolCall $call, ToolRun $run, string $asked, ?string $replaces = null, array $request = []): ToolOutcome
    {
        $question = $call->input['question'] ?? null;
        if (! is_string($question)) {
            return ToolOutcome::error('Pro novou otázku pošli question.');
        }

        $options = $call->input['options'] ?? [];
        $topic = $call->input[DecisionTopic::FIELD] ?? null;
        if (! is_string($topic) || ! in_array($topic, DecisionTopic::TOPICS, true)) {
            return ToolOutcome::error(self::NO_TOPIC);
        }
        $content = ['kind' => TextContent::NAME, 'text' => $question, ...($options === [] ? [] : ['options' => $options]), DecisionTopic::FIELD => $topic, ...$request];

        return $this->topics->refusal($call, $run, $content, $replaces) ?? $this->question->ask($call, $run, $content, $asked, replaces: $replaces);
    }
}
