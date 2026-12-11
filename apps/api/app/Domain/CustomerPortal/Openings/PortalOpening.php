<?php

namespace App\Domain\CustomerPortal\Openings;

use App\Domain\Actions\ActionContext;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Events\EventType;
use App\Support\Registry\Named;

/**
 * Druh předmětu, jehož první otevření v portálu se zapíše do jeho logu jako „otevřel“ (#278, #1538): doklad,
 * nabídka… Modul v registru {@see PortalOpenings}; jádro ({@see RecordPortalOpening}) se podle druhu nevětví.
 * Událost nese jen vazby předmětu, bez obsahu stránky a bez IP (#1538); kdo otevřel, říká příčina události
 * (zákazník přes odkaz).
 */
interface PortalOpening extends Named
{
    /**
     * Událost „otevřel“ nad předmětem tohoto druhu; podle ní jádro pozná, že předmět už otevřený je.
     *
     * @return class-string<EventType>
     */
    public function event(): string;

    /**
     * Předměty tohoto druhu, které stránka odkazu `$link` (zakázky i na člověka) zákazníkovi ukazuje. Volá se
     * v kontextu firmy.
     *
     * @return list<string> ID předmětů (agregátů události {@see event()})
     */
    public function shown(PortalLink $link): array;

    /** Zapíše událost {@see event()} nad předmětem `$subjectId`, který stránka ukazuje. */
    public function record(ActionContext $context, string $subjectId): void;
}
