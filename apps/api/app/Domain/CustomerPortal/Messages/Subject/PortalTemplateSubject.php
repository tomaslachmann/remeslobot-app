<?php

namespace App\Domain\CustomerPortal\Messages\Subject;

use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubject;
use App\Domain\Rooms\RoomMessage;

/**
 * Věcný předmět e-mailu se zprávou s odkazem do portálu (#2007; zakladatel 14. 12. 2026: „predmet ma byt predmet
 * emailu“): co zpráva nese ({@see self::what()}: druh dokladu a jeho číslo, nabídka, protokol) a název zakázky, ke které
 * odkaz patří, `„Faktura 2026000015 – Koupelna Nováková“`. Doklad bez zakázky (faktura na kontakt, ADR 0002) má odkaz
 * na člověka, takže jen `„Faktura 2026000015“`. Zakázku bere z odkazu, který zpráva nese (`link_ref`), ne z textu ani
 * od modelu. Společný základ modulů {@see TemplateSubject} šablon s odkazem `portal`; čte ve firmě z kontextu volajícího.
 */
abstract readonly class PortalTemplateSubject implements TemplateSubject
{
    /** Mezi tím, co zpráva nese, a názvem zakázky. */
    public const string SEPARATOR = ' – ';

    public function of(RoomMessage $message): string
    {
        $title = self::jobTitle($message);

        return $title === null ? $this->what($message) : $this->what($message).self::SEPARATOR.$title;
    }

    /** Co zpráva `$message` nese, bez zakázky (`„Faktura 2026000015“`, `„Nabídka“`). */
    abstract protected function what(RoomMessage $message): string;

    /** Název zakázky odkazu do portálu, který zpráva nese; `null` u odkazu na člověka nebo zprávy bez odkazu. */
    private static function jobTitle(RoomMessage $message): ?string
    {
        if ($message->link_kind !== PortalMessageLink::NAME || $message->link_ref === null) {
            return null;
        }
        $jobId = PortalLink::query()->whereKey($message->link_ref)->value('job_id');
        $title = is_string($jobId) ? Job::query()->whereKey($jobId)->value('title') : null;

        return is_string($title) && trim($title) !== '' ? trim($title) : null;
    }
}
