<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Decisions\ExecuteAndNotify\ExecuteAndNotifyDecision;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Oznámení řemeslníkovi o provedení („proveď a oznam“), které ještě nevzniklo (#227): výsledek, který ho chce až po
 * předání ({@see ToolOutcome::$noticeAfterHandOver}), ho od {@see ExecuteAndNotifyDecision} dostane přiložené a jádro
 * tahu ho založí až po předání výsledku režimem ({@see TurnMode::handOver()}), jen když předání neskončilo chybou.
 * Řemeslník se tak o zprávě zákazníkovi, kterou odchozí zprávy odmítly, nedozví jako o odeslané.
 */
final readonly class PendingNotice
{
    /** Jak se zpráva řemeslníkovi o provedení jmenuje v chybě ({@see TurnNotice::tell()}). */
    public const string WHAT = 'Zprávu řemeslníkovi o provedení';

    public function __construct(
        public string $text,
        public ?SubjectRef $subject,
    ) {}
}
