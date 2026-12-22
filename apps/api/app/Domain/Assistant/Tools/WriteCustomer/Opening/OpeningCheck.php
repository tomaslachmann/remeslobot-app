<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\Opening;

use App\Domain\Assistant\Context\Opening\OpeningBrief;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RepeatedCalls\Fingerprint;
use App\Domain\Assistant\Tools\CustomerVoice\CustomerVoice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;

/**
 * Představení u vlastní zprávy Báry ({@see WriteCustomerTool}), jedno místo pro všechny režimy (review #2070 S3): model
 * píše zprávu celou i s pozdravem, takže musí vědět, jestli ji začne představení, které přidá kód ({@see OpeningBrief}),
 * a to pro kanál, kterým zpráva opravdu odejde (`channel` z volání, #1592, jinak výchozí). Větu, kterou už má v kontextu
 * tahu (Hlídač pro výchozí kanál, {@see CustomerWriting::openingInContext()}), znovu nedostane; jinou dostane místo
 * odeslání jednou za tah a zákazníka (otisk výsledku v deníku tahu, {@see Fingerprint::result()}) a zprávu přepíše.
 * Bez toho by zpráva jiným kanálem, než o kterém věta v kontextu mluví, mohla zákazníka pozdravit dvakrát.
 */
final readonly class OpeningCheck
{
    /** `%s` místnost, věta o představení a kdo v ní mluví ({@see CustomerVoice::ABOUT_HIM}), ať stačí jeden další pokus. TODO(#746): text pro model bez evalu. */
    public const string TEXT = 'Nic neodešlo: zprávu zákazníkovi z místnosti %s začne představení. %s '.CustomerVoice::ABOUT_HIM.' Pošli zprávu znovu takhle.';

    public function __construct(private TurnJournal $journal) {}

    /**
     * Text pro model místo odeslání zprávy do místnosti `$room` kanálem `$channel` (`null` = výchozí), nebo `null`, když
     * zprávu představení nezačne, model o něm větu už má, nebo ji tah tomuhle zákazníkovi už vrátil. Čte ve firmě tahu.
     */
    public function of(ToolRun $run, string $room, ?string $channel, CustomerWriting $writing): ?string
    {
        $brief = OpeningBrief::ofRoom($run->turn->companyId, $room, $channel);
        if ($brief === null || ($writing->openingInContext() && $brief === OpeningBrief::ofRoom($run->turn->companyId, $room))) {
            return null;
        }
        $text = sprintf(self::TEXT, $room, $brief);
        $returned = Fingerprint::result(ToolOutcome::error($text));
        foreach ($this->journal->steps($run->turn)->toolResults() as $step) {
            if ($step->tool_name === WriteCustomerTool::NAME && $step->result_hash === $returned) {
                return null;
            }
        }

        return $text;
    }
}
