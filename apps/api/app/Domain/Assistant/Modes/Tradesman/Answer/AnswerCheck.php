<?php

namespace App\Domain\Assistant\Modes\Tradesman\Answer;

use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Domain\Assistant\Outgoing\TurnEndVerdict;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\QuestionInAnswer;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;

/**
 * Posouzení závěrečné odpovědi parťáka kanálem {@see TradesmanAnswerChannel} (#1717). Kontrola dostane text
 * i s možnostmi otázky ({@see AnswerBody::checked()}); řemeslníkovi odejde zobrazený text ({@see AnswerBody::text()}),
 * nebo věta, kterou kontrola odpověď nahradila. Nesla-li odpověď otázku z tahu, výtka řekne, že otázka šla
 * kontrolou s ní a opravit ji jde novým voláním ({@see QuestionInAnswer::IN_REBUKE}, #1889).
 *
 * Šev odchozího textu ({@see OutgoingText}) se bere z kontejneru až při volání: port modelu čte konfiguraci při
 * každém získání.
 */
final readonly class AnswerCheck
{
    public function __construct(private OutgoingChannels $channels) {}

    /**
     * Text, který odejde: `$shown` ({@see AnswerBody::text()}), když kontrola odpověď pustila, jinak její náhradní věta;
     * nebo odpověď vrácená Báře s výtkou.
     */
    public function sent(TurnEnd $end, AnswerBody $body, string $shown): string|TurnFinish
    {
        $checked = $body->checked($end);
        $draft = new Draft($checked, $checked, basis: [TradesmanAnswerChannel::INPUTS => $end->inputs]);
        $sent = TurnEndVerdict::of(app(OutgoingText::class)->judge($this->channels->get(TradesmanAnswerChannel::NAME), $end, fn () => $draft));

        if ($sent instanceof TurnFinish) {
            return $sent->retry !== null && $body->asks($end) ? TurnFinish::retry($sent->retry.' '.QuestionInAnswer::IN_REBUKE) : $sent;
        }

        return $sent === $checked ? $shown : $sent;
    }
}
