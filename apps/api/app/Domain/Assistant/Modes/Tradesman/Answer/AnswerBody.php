<?php

namespace App\Domain\Assistant\Modes\Tradesman\Answer;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Tradesman\Thinking\TurnThinking;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\QuestionInAnswer;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Conversation\Kinds\QuestionCards;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;

/**
 * Skládá závěrečnou odpověď parťáka v rozhovoru: text, přemýšlení (#705) a otázku s rychlými odpověďmi (#1816).
 * Posuzuje ji {@see AnswerCheck}.
 *
 * Zobrazený text ({@see text()}) je to, co model napsal na konci tahu, a za ním otázka, kterou v tahu položil
 * ({@see QuestionInAnswer}); když ji model napsal i sám doslova, nepřidá se znovu. Kontrola dostane týž text
 * a pod ním i možnosti otázky ({@see checked()}, review #1892 S1), takže otázka i tlačítka nesou stejné záruky
 * jako zbytek odpovědi. Proto tlačítka dostane i tah, který sečetl peníze: důvod, proč se v něm zahazovala
 * (možnosti kontrolou nešly, #923 varianta a), odpadl; přemýšlení kontrolou nejde a v takovém tahu se dál zahazuje
 * ({@see TotalsCheck}). Tlačítka nedostane odpověď, kterou kontrola nahradila jinou větou (patřila k původní
 * otázce), ani tah, který jednal kartou: ťuknuté „Ano“ vedle čekající karty by Bára mohla vzít jako odpověď
 * na ni (review #1869 S3).
 *
 * Záznam nese jen to, co doopravdy odešlo a co smí (#1717): přemýšlení podle {@see TurnThinking::kept()} (ne po součtu
 * peněz ani po vrácené odpovědi), a když kontrola odpověď nahradila větou, žádné. Nezkontrolované úvahy by jinak
 * řemeslník viděl po rozbalení a Bára je v dalším tahu dostala v historii jako svoje řečené.
 */
final class AnswerBody
{
    /** Otázka tahu ({@see QuestionInAnswer::of()}) načtená jednou pro celé skládání, s ID tahu, ke kterému patří. */
    /** @var array{question: string, options: list<string>, proposal_ids: list<string>}|null */
    private ?array $asked = null;

    private ?string $askedTurn = null;

    public function __construct(
        private readonly TurnThinking $thinking,
        private readonly QuestionInAnswer $questions,
        private readonly TurnJournal $journal,
    ) {}

    /** Text odpovědi, jak ho řemeslník uvidí: závěrečný text modelu a za ním otázka z tahu. */
    public function text(TurnEnd $end): string
    {
        $text = trim($end->reply->text());
        $question = $this->question($end->turn)['question'] ?? '';

        return $question === '' || str_contains($text, $question) ? $text : trim($text."\n\n".$question);
    }

    /** Text odpovědi, jak jde ke kontrole: {@see text()} a pod ním možnosti otázky, každá na řádku. */
    public function checked(TurnEnd $end): string
    {
        $options = $this->question($end->turn)['options'] ?? [];

        return trim($this->text($end)."\n".implode("\n", array_map(fn (string $option) => "– {$option}", $options)));
    }

    /** Položila Bára v tahu otázku do odpovědi? */
    public function asks(TurnEnd $end): bool
    {
        return $this->question($end->turn) !== null;
    }

    /**
     * Obsah záznamu odpovědi.
     *
     * @param  string  $composed  text z {@see text()}
     * @param  string  $sent  text, který odejde ({@see AnswerCheck::sent()}): `$composed`, nebo věta, kterou ho kontrola nahradila
     * @return array<string, mixed>
     */
    public function of(TurnEnd $end, string $composed, string $sent): array
    {
        $turn = $end->turn;
        $replaced = $sent !== $composed;
        $thinking = $replaced ? null : $this->thinking->kept($turn);
        $question = $this->question($turn);
        $options = $question['options'] ?? [];
        $replies = $options === [] || $replaced || $this->journal->steps($turn)->proposalActedOn() !== null ? null : $options;

        return ['text' => $sent]
            + ($thinking === null ? [] : [EntryThinking::FIELD => $thinking->body()])
            + ($replies === null ? [] : [QuickReplies::FIELD => $replies])
            // Otázka je fakt záznamu, jen když s odpovědí doopravdy odešla: podle ní se pozná, na co se ho Bára ptala (`CardInReach`).
            + ($question === null || $replaced ? [] : [QuestionCards::FIELD => $question['proposal_ids']]);
    }

    /** @return array{question: string, options: list<string>, proposal_ids: list<string>}|null */
    private function question(AssistantTurn $turn): ?array
    {
        if ($this->askedTurn !== $turn->id) {
            $this->asked = $this->questions->of($turn);
            $this->askedTurn = $turn->id;
        }

        return $this->asked;
    }
}
