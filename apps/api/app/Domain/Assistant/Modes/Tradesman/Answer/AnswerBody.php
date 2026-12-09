<?php

namespace App\Domain\Assistant\Modes\Tradesman\Answer;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Tradesman\Thinking\TurnThinking;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\QuestionInAnswer;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;

/**
 * Závěrečná odpověď parťáka v rozhovoru: text, přemýšlení (#705) a otázka s rychlými odpověďmi (#1816).
 *
 * Text je to, co model napsal na konci tahu, a za ním otázka, kterou v tahu položil ({@see QuestionInAnswer}); když ji
 * model napsal i sám doslova, nepřidá se znovu. Tak složený jde kontrolou odchozího textu, takže otázka nese stejné
 * záruky jako zbytek odpovědi. Možnosti otázky jsou rychlé odpovědi; nedostane je odpověď, kterou kontrola nahradila
 * jinou větou (patřily k původní otázce), tah, který sečetl peníze (možnosti kontrolou nejdou a mohla by v nich být
 * částka, stejně jako v přemýšlení, {@see TotalsCheck}), ani tah, který jednal kartou: ťuknuté „Ano“ vedle čekající
 * karty by Bára mohla vzít jako odpověď na ni (review #1869 S3).
 */
final class AnswerBody
{
    /** Otázka tahu ({@see QuestionInAnswer::of()}) načtená jednou pro {@see text()} i {@see of()}, s ID tahu, ke kterému patří. */
    /** @var array{question: string, options: list<string>}|null */
    private ?array $asked = null;

    private ?string $askedTurn = null;

    public function __construct(
        private readonly TotalsCheck $totals,
        private readonly TurnThinking $thinking,
        private readonly QuestionInAnswer $questions,
        private readonly TurnJournal $journal,
    ) {}

    /** Text odpovědi tak, jak jde ke kontrole: závěrečný text modelu a za ním otázka z tahu. */
    public function text(TurnEnd $end): string
    {
        $text = trim($end->reply->text());
        $question = $this->question($end->turn)['question'] ?? '';

        return $question === '' || str_contains($text, $question) ? $text : trim($text."\n\n".$question);
    }

    /**
     * Obsah záznamu odpovědi.
     *
     * @param  string  $composed  text z {@see text()}
     * @param  string  $sent  text, který kontrola pustila (nebo věta, kterou ho nahradila)
     * @return array<string, mixed>
     */
    public function of(TurnEnd $end, string $composed, string $sent): array
    {
        $turn = $end->turn;
        $summed = $this->totals->summed($turn);
        $thinking = $summed ? null : $this->thinking->of($turn);
        $options = $this->question($turn)['options'] ?? [];
        $replies = $options === [] || $summed || $sent !== $composed || $this->journal->steps($turn)->proposalActedOn() !== null ? null : $options;

        return ['text' => $sent]
            + ($thinking === null ? [] : [EntryThinking::FIELD => $thinking->body()])
            + ($replies === null ? [] : [QuickReplies::FIELD => $replies]);
    }

    /** @return array{question: string, options: list<string>}|null */
    private function question(AssistantTurn $turn): ?array
    {
        if ($this->askedTurn !== $turn->id) {
            $this->asked = $this->questions->of($turn);
            $this->askedTurn = $turn->id;
        }

        return $this->asked;
    }
}
