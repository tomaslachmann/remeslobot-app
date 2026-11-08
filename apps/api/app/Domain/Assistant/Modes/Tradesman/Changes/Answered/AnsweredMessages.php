<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes\Answered;

use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Conversation\ConversationEntry;
use App\Support\Tenancy\UserContext;

/**
 * Zprávy řemeslníka, na které odpovídají změny od Minule (#590): vstupy tahů, které změny napsaly
 * (`turn_id` záznamu), i když je řemeslník psal před Minule (svou otázku na obrazovce viděl).
 * Zakladatel: „na kdy jsem byl u novákové by nedávalo smysl odpovídat mezitím“. Nejsou to věci:
 * do změn ani do počtů nepatří. Jdou do modelu v obalu vstupu se zdrojem (`{source, received_at,
 * body}`), stejně jako do tahu, protože jsou to data od uživatele, ne pokyny.
 *
 * Čte ve firmě a v rozhovoru uživatele z kontextu volajícího.
 */
final readonly class AnsweredMessages
{
    /** Kolik posledních zpráv nese seznam (moje rozhodnutí, #590: na krátkou větu stačí). */
    public const int LISTED = 10;

    public function __construct(private ConversationTurnSubject $subject) {}

    /**
     * @param  list<ConversationEntry>  $changes  změny od Minule, od nejstarší
     * @return list<array{source: string, received_at: string, body: string, in_reply_to?: array{question: string, asked_at: string|null}}> od nejstarší
     */
    public function of(array $changes): array
    {
        $turnIds = array_values(array_unique(array_filter(array_map(fn (ConversationEntry $entry) => $entry->turn_id, $changes))));
        if ($turnIds === []) {
            return [];
        }
        $userId = UserContext::active();
        $turns = TurnRecord::query()->whereKey($turnIds)
            ->where(['subject_type' => ConversationTurnSubject::NAME, 'subject_id' => $userId])
            ->orderBy('created_at')->orderBy('id')->get();
        $inputs = [];
        foreach ($turns as $turn) {
            foreach ($this->subject->inputs($userId, [], $turn->after_input_id, $turn->last_input_id)->items as $input) {
                $inputs[$input->id] = $input;
            }
        }

        return array_map(fn (TurnInput $input) => $input->envelope(), array_slice(array_values($inputs), -self::LISTED));
    }
}
