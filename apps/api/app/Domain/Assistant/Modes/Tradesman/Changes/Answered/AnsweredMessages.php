<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes\Answered;

use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Conversation\ConversationEntry;
use App\Support\Tenancy\UserContext;

/**
 * Zprávy řemeslníka, na které odpovídají změny od Minule (#590): vstupy tahů, které změny napsaly
 * (`turn_id` záznamu), i když je řemeslník psal před Minule (svou otázku na obrazovce viděl).
 * Zakladatel: „na kdy jsem byl u novákové by nedávalo smysl odpovídat mezitím“. Nejsou to věci:
 * do změn ani do počtů nepatří. Jdou do modelu v obalu vstupu se zdrojem (`{source, received_at,
 * body}`), stejně jako do tahu, protože jsou to data od uživatele, ne pokyny; jen bez `id` (#181).
 *
 * Čte ve firmě a v rozhovoru uživatele z kontextu volajícího.
 *
 * @phpstan-import-type InputEnvelope from TurnInput
 * @phpstan-import-type CueEnvelope from TurnInput
 */
final readonly class AnsweredMessages
{
    /** Kolik posledních zpráv nese seznam (moje rozhodnutí, #590: na krátkou větu stačí). */
    public const int LISTED = 10;

    public function __construct(private ConversationTurnSubject $subject) {}

    /**
     * @param  list<ConversationEntry>  $changes  změny od Minule, od nejstarší
     * @return list<InputEnvelope|CueEnvelope> od nejstarší (zprávy rozhovoru mají obal zprávy; typ je ze společných obalů vstupů)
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
            foreach ($this->subject->inputs($userId, [], $turn->after_input_id, $turn->last_input_id, resume: true)->items as $input) {
                $inputs[$input->id] = $input;
            }
        }

        $envelopes = new TurnInputs(array_slice(array_values($inputs), -self::LISTED), null)->envelopes();
        // Věta o změnách nic necituje: `id`, které obal vstupu nese kvůli tvrzení `tradesman_said` (#181), sem nepatří.
        foreach (array_keys($envelopes) as $index) {
            unset($envelopes[$index]['id']);
        }

        // Bez `id` je to pořád obal vstupu; PHPStan tvar obalu s fakty záznamu (`...<string, mixed>`) po `unset` ztratí.
        /** @var list<InputEnvelope|CueEnvelope> $envelopes */
        return $envelopes;
    }
}
