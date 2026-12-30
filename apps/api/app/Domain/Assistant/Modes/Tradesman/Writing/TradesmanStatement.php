<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\Subjects\Conversation\AnsweredQuestion;
use App\Domain\Assistant\Subjects\Conversation\CardAnswers;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;

/**
 * Výrok řemeslníka z jednoho záznamu jeho rozhovoru, o který se smí opřít zpráva zákazníkovi (#181): text, u odpovědi na
 * otázku Báry i znění té otázky, na kartě i v její poslední zprávě ({@see AnsweredQuestion}), aby „Ano“ něco znamenalo, a kdy
 * to napsal (`at` s kalendářem dnů od toho dne, {@see TradesmanWords::week()}), aby kontrola převod „zítra“ na den posoudila
 * bez počítání (#2064). Otázka Báry je jen kontext jeho odpovědi, jeho tvrzení to není.
 *
 * Výrok nese jen záznam, který napsal řemeslník (druh záznamu s autorem řemeslník, ne odpověď Báry ani blok), nebo
 * výsledek karty od systému, kterou na kartě vyřídil on sám, s jeho odpovědí ({@see CardAnswers::answers()}, `said_on_card`).
 * Které záznamy rozhovoru se čtou, vybírá server ({@see TradesmanSaid}); model na ně neodkazuje.
 *
 * TODO(#61): výrok ze segmentu přepisu (`segment_id`), až hlas v rozhovoru přinese segmenty, na které tah řemeslníka
 * vidí; dnes je zná jen tah diktátu, který zprávu zákazníkovi nepíše.
 */
final readonly class TradesmanStatement
{
    public function __construct(private EntryKinds $entries, private AnsweredQuestion $asked) {}

    /**
     * Jediná definice, co z jeho záznamu `$entry` je opora: jeho slova, otázka Báry, na kterou odpovídal, a kdy to napsal;
     * `null`, když záznam jeho slova nenese. `$answer` je odpověď na kartu u záznamu z {@see CardAnswers::answers()}.
     * Odpověď na kartu, která se neprovedla, jeho slova nejsou, v tahu, který ji vzal, ani později ({@see TurnInput::FROM_FAILED_DECISION},
     * stejně jako `HisWordsInTurn::inputs()`). Volající dává jen záznamy rozhovoru vlastníka tahu.
     *
     * @param  array{in_reply_to: array<string, mixed>|null, from: string|null, said_on_card: string|null}|null  $answer
     * @return array{said: string, question?: string, at: array<string, mixed>}|null
     */
    public function of(ConversationEntry $entry, ?array $answer): ?array
    {
        $kinds = [...$this->entries->writtenBy(EntryAuthor::Tradesman), ...$this->entries->systemInputs()];
        if (! in_array($entry->kind, $kinds, true) || ($answer['from'] ?? null) === TurnInput::FROM_FAILED_DECISION) {
            return null;
        }
        // Výsledek karty od systému je jeho výrok jen jako jeho odpověď na kartě (`said_on_card`, ADR 0049 zásada 9, #1828).
        $said = $this->entries->stored($entry->kind)->view($entry)->text ?? $answer['said_on_card'] ?? null;
        if ($said === null || trim($said) === '') {
            return null;
        }
        $question = $this->asked->of($entry, $answer);

        // Kontrola potřebuje jen slova a čas, ne ID záznamu.
        return ['said' => $said, ...($question === null ? [] : ['question' => $question]), 'at' => TradesmanWords::week($entry->created_at, TurnClock::timezone())];
    }
}
