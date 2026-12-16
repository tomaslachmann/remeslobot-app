<?php

namespace App\Domain\Assistant\Modes\Tradesman\Answer;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\ContactQuestions\ContactQuestionBrief;
use App\Domain\Assistant\Modes\Tradesman\ConversationDelivery;
use App\Domain\Assistant\Modes\Tradesman\Thinking\TurnThinking;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Assistant\Modes\Tradesman\TradesmanMode;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Assistant\UnfinishedReply;
use App\Domain\Conversation\Kinds\Block\BlockKind;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Proposals\TurnKey;

/**
 * Konec tahu v režimu řemeslník ({@see TradesmanMode::finish()}, {@see TradesmanMode::afterFallback()}): co z odpovědi
 * parťáka dostane řemeslník do rozhovoru a kam patří přemýšlení. Vytaženo z modulu režimu (#1997 díl 2a), chování beze změny.
 */
final readonly class TradesmanFinish
{
    public function __construct(
        private ConversationDelivery $delivery,
        private TurnThinking $thinking,
        private TotalsCheck $totals,
        private ContactQuestionBrief $contactQuestions,
    ) {}

    /**
     * Celá odpověď parťáka s přemýšlením a otázkou z tahu ({@see AnswerBody}, #1816) jako záznam rozhovoru; bez textu (stačily bloky) jde přemýšlení k poslednímu bloku.
     * Odpověď, která neskončila řádně, nebo ticho bez bloku ({@see SilentAnswer}) jde Báře zpět, po stropu záloha ({@see UnfinishedReply}, #1712).
     *
     * Odpověď jde švem odchozího textu jako kanál {@see TradesmanAnswerChannel} (#1717): částka musí mít oporu
     * ve výsledku nástroje z tohoto tahu nebo ve slovech řemeslníka. Při nálezu vrátí odpověď Báře s výtkou; když ani
     * další pokus neprojde, dostane řemeslník větu bez částky. Tah, který sečetl peníze ({@see TotalsCheck}, #923),
     * ji předá bez přemýšlení (mohlo by nést odhad částky; manažer k #923, varianta a). Po zaznamenané odpovědi
     * označí otázky „soukromý i zákazník“, které tah dostal ({@see ContactQuestionBrief::raise()}, #1571).
     */
    public function finish(TurnEnd $end): TurnFinish
    {
        $turn = $end->turn;
        $answer = app(AnswerBody::class);
        $text = $answer->text($end);
        $unfinished = UnfinishedReply::of($end->reply) ?? (app(SilentAnswer::class)->is($end, $text) ? UnfinishedReply::silent() : null);

        if ($unfinished !== null) {
            return $unfinished;
        }
        if ($text === '') {
            $this->keepThinkingOnLastBlock($turn);

            return TurnFinish::done();
        }
        $sent = app(AnswerCheck::class)->sent($end, $answer, $text);

        if ($sent instanceof TurnFinish) {
            return $sent;
        }
        $this->delivery->append($turn, TurnKey::final($turn->id), TextAssistantKind::NAME, $answer->of($end, $text, $sent));
        $this->contactQuestions->raise($turn);

        return TurnFinish::done();
    }

    /**
     * Přemýšlení k poslednímu bloku tahu. Závěrečný text má své, tah bez bloku ho nemá kam uložit. Tah, který
     * sečetl peníze, ho nepřikládá nikam, stejně jako k odpovědi ({@see finish()}): mohla by v něm být částka.
     */
    public function keepThinkingOnLastBlock(AssistantTurn $turn): void
    {
        $thinking = $this->totals->summed($turn) ? null : $this->thinking->of($turn);

        if ($thinking !== null) {
            $this->delivery->attachThinking($turn, BlockKind::NAME, $thinking);
        }
    }
}
