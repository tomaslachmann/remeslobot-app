<?php

namespace App\Domain\Proposals\Types\Question\Contents\Text;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * Otázka větou parťáka: `{"kind": "text", "text": …, "options"?: […], "topic_kind"?: …, "requested_discount_bp"?: …,
 * "requested_discount_amount"?: …, "quote_id"?: …, "quote_revision_id"?: …}`. Řemeslník vybere jednu z nabídnutých možností, nebo odpoví vlastními slovy.
 * Téma rozhodnutí (`topic_kind`, {@see DecisionTopic}) určil model voláním nástroje (#1181); otázka bez tématu žádné nemá.
 * Sleva, kterou zákazník chce, a nabídka s verzí jsou tytéž údaje jako u předání ({@see HandoffContent::REQUEST}, #1819);
 * neřečené chybí. Řemeslník smí odpovědět i větou v rozhovoru a Bára ji zapíše jako ťuknutí ({@see AnsweredBySentence}, #1809).
 */
final readonly class TextContent extends QuestionContentModule implements AnsweredBySentence, PayloadForModel
{
    public const string NAME = 'text';

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object(
            ['kind' => PayloadSchema::names($this->name()), 'text' => PayloadSchema::TEXT],
            ['options' => PayloadSchema::listOf(PayloadSchema::TEXT), DecisionTopic::FIELD => PayloadSchema::names(...DecisionTopic::TOPICS), ...HandoffContent::REQUEST],
        );
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::text($payload, 'text', $code);

        if (array_key_exists('options', $payload)) {
            PayloadFields::texts($payload, 'options', $code);
        }
        if (array_key_exists(DecisionTopic::FIELD, $payload)) {
            PayloadFields::oneOf($payload, DecisionTopic::FIELD, DecisionTopic::TOPICS, $code);
        }
        HandoffContent::validateRequest($payload, $code);
    }

    public function payloadForModel(array $payload): array
    {
        return HandoffContent::spokenDiscount($payload);
    }

    public function options(array $payload): array
    {
        /** @var list<string> */
        return $payload['options'] ?? [];
    }

    /**
     * Odpověď kód neprovede: v rozhovoru ji parťák dostane jako řemeslníkovu zprávu ({@see self::spokenQuestion()}),
     * odpověď na otázku z `ask_tradesman` předá zákazníkovi ({@see self::relaysAnswer()}).
     */
    public function command(array $payload, array $answer): null
    {
        return null;
    }

    /**
     * Otázka z `ask_tradesman` nese, co zákazník chce a na co čeká, takže zálohu předání nahrazuje
     * (#345 S3 „otázka z nástroje nahrazuje předání“, Q2). V rozhovoru s řemeslníkem ji stejně
     * nahrazuje otázka z `ask_for_decision`.
     */
    public function replacesHandoff(): bool
    {
        return true;
    }

    public function supersedable(array $payload): bool
    {
        return true;
    }

    /**
     * Rychlé tlačítko i vlastní slova jsou odpověď, kterou chce zákazník slyšet (zakladatel 9. 11. 2026:
     * „Bára to předá sama (Recommended)“, u tlačítek #810, u vlastních slov #827). Co z vlastních slov
     * platí pro zákazníka a co je pokyn pro ni, pozná Bára; kód text nerozebírá (ADR 0041).
     */
    public function relaysAnswer(array $answer): bool
    {
        return Answer::wordsOf($answer) !== null;
    }

    /** Zeptala se ho a čeká: odpověď tlačítkem je totéž co odeslaný text (zakladatel 8. 11. 2026, #703). */
    public function spokenQuestion(array $payload): ?string
    {
        $text = $payload['text'] ?? null;

        return is_string($text) ? $text : null;
    }
}
