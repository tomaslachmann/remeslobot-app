<?php

namespace App\Domain\Proposals\Types\Question\Contents\CustomerNote;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Commands\RememberCustomerNote\RememberCustomerNoteCommand;
use App\Domain\Proposals\Types\AnswerWakesThinking;
use App\Domain\Proposals\Types\CarriesCustomerWords;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * Poznámka od zákazníka (`relay_customer_note`, rozhodnutí manažera G3 k #345, návrh §4.1):
 * `{"kind": "customer_note", "text": …}`. Text jsou slova zákazníka; původ „od zákazníka“ nese
 * druh obsahu. Řemeslník rozhodne „Zapamatovat“ (`remember`), nebo „Zahodit“ (`discard`); větu
 * a popisky tlačítek složí aplikace. Zákazník tak parťákovi nic do paměti nenasadí.
 *
 * Vyřídí ji i věta řemeslníka v rozhovoru (`answer_card`; zakladatel 22. 12. k #1522: „Ano, i větou“).
 *
 * Předání nenahrazuje (výchozí `false`, #345 Q2): poznámka nenese, co zákazník chce a proč to
 * parťák nedokončil.
 *
 * `about_money` (#989): Bára řekla, že je poznámka o penězích; po „Zapamatovat“ z ní vznikne
 * paměť o penězích, kterou slyší jen vlastník firmy. Nástroj `relay_customer_note` pole posílá
 * vždy. V kontraktu je nepovinné kvůli poznámkám položeným před #989; ty jsou fail-closed jako
 * `remember` (manažer 11. 11. 2026): běžná paměť vznikne jen s výslovným `false`.
 *
 * Odpověď na poznámku o penězích budí myšlení nad zákazníkem ({@see self::answerWakesThinking()}, #1522): poznámka
 * držela připomínku platby a Bára se po odpovědi rozhodne, jestli připomenout znovu. Odpověď najde ve složce.
 *
 * Slova zákazníka Hlídač vidí ve složce u čekající karty ({@see self::customerWords()}, #1995).
 */
final readonly class CustomerNoteContent extends QuestionContentModule implements AnsweredBySentence, AnswerWakesThinking, CarriesCustomerWords
{
    public const string NAME = 'customer_note';

    /** Na co se karta ptá a co znamenají možnosti, jak to model dostane u odpovědi větou. TODO(#746): text bez evalu. */
    public const string QUESTION = 'Od zákazníka přišla poznámka. Zapamatovat (remember): jeho slova si uložíš do paměti. Zahodit (discard): nikam se neuloží. Když řemeslník řekne něco jiného (třeba jestli zákazník zaplatil), jsou to jeho vlastní slova a i ta kartu vyřídí.';

    private const string REMEMBER = 'remember';

    private const string DISCARD = 'discard';

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object(['kind' => PayloadSchema::names($this->name()), 'text' => PayloadSchema::TEXT], ['about_money' => ['type' => 'boolean']]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::text($payload, 'text', $code);
        if (array_key_exists('about_money', $payload)) {
            PayloadFields::flag($payload, 'about_money', $code);
        }
    }

    public function options(array $payload): array
    {
        return [self::REMEMBER, self::DISCARD];
    }

    public function relayedQuestion(array $payload): string
    {
        return self::QUESTION;
    }

    /** Text poznámky; vymazaná stopou paměti (prázdný text, {@see CustomerNoteTrace}) nic. */
    public function customerWords(array $payload): ?string
    {
        $text = $payload['text'] ?? null;

        return is_string($text) && $text !== '' ? $text : null;
    }

    /** Jen poznámka o penězích ({@see MoneyNotes::flagged()}); ostatní poznámky myšlení nebudí. */
    public function answerWakesThinking(array $payload): bool
    {
        return MoneyNotes::flagged($payload);
    }

    /**
     * Po „Zapamatovat“ si Bára slova zákazníka zapamatuje ({@see RememberCustomerNoteCommand}),
     * s příznakem peněz, když ho poznámka nese; bez něj rozhodne příkaz. „Zahodit“ ani odpověď
     * vlastními slovy kód neprovede.
     */
    public function command(array $payload, array $answer): ?CommandCall
    {
        return ($answer['option'] ?? null) === self::REMEMBER
            ? new CommandCall(RememberCustomerNoteCommand::NAME, array_intersect_key($payload, array_flip(['text', 'about_money'])))
            : null;
    }
}
