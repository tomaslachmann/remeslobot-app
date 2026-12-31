<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Subjects\SubjectRef;
use Closure;

/**
 * Oznámení řemeslníkovi o provedení („proveď a oznam“), které ještě nevzniklo (#227): výsledek, který ho chce až po
 * předání (`ToolOutcome::$notice->afterHandOver`), ho od rozhodnutí brány dostane přiložené a jádro
 * tahu ho založí až po předání výsledku režimem ({@see TurnMode::handOver()}), jen když předání neskončilo chybou.
 * Řemeslník se tak o zprávě zákazníkovi, kterou odchozí zprávy odmítly, nedozví jako o odeslané. Nese ho i nástroj, který
 * zákazníkovi posílá šablonu místo odpovědi a řemeslníkovi o ní dává vědět (`send_quote_acceptance_link`, #1962).
 * Text, který závisí na tom, jak předání dopadlo (zpráva odchází, nebo čeká na okno zpráv; `write_customer`, #2023),
 * nese nástroj jako funkci: jádro tahu ji zavolá až po předání.
 */
final readonly class PendingNotice
{
    /** Jak se zpráva řemeslníkovi o provedení jmenuje v chybě ({@see TurnNotice::tell()}). */
    public const string WHAT = 'Zprávu řemeslníkovi o provedení';

    /** @param  string|Closure(): string  $text  text, nebo jak ho po předání složit */
    public function __construct(
        public string|Closure $text,
        public ?SubjectRef $subject,
        public About $about,
        /** Zpráva zákazníka, o které oznámení je: karta pak řekne kdo a co ({@see TurnNotice::tell()}, #856). */
        public ?string $customerInputId = null,
    ) {}

    /** Text oznámení; funkci zavolá až teď, po předání. */
    public function text(): string
    {
        return $this->text instanceof Closure ? ($this->text)() : $this->text;
    }
}
