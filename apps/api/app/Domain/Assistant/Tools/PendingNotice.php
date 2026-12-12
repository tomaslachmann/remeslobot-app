<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Oznámení řemeslníkovi o provedení („proveď a oznam“), které ještě nevzniklo (#227): výsledek, který ho chce až po
 * předání ({@see ToolOutcome::$noticeAfterHandOver}), ho od rozhodnutí brány dostane přiložené a jádro
 * tahu ho založí až po předání výsledku režimem ({@see TurnMode::handOver()}), jen když předání neskončilo chybou.
 * Řemeslník se tak o zprávě zákazníkovi, kterou odchozí zprávy odmítly, nedozví jako o odeslané. Nese ho i nástroj, který
 * zákazníkovi posílá šablonu místo odpovědi a řemeslníkovi o ní dává vědět (`send_quote_acceptance_link`, #1962).
 */
final readonly class PendingNotice
{
    /** Jak se zpráva řemeslníkovi o provedení jmenuje v chybě ({@see TurnNotice::tell()}). */
    public const string WHAT = 'Zprávu řemeslníkovi o provedení';

    public function __construct(
        public string $text,
        public ?SubjectRef $subject,
        /** Zpráva zákazníka, o které oznámení je: karta pak řekne kdo a co ({@see TurnNotice::tell()}, #856). */
        public ?string $customerInputId = null,
    ) {}
}
