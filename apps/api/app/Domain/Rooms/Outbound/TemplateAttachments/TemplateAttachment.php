<?php

namespace App\Domain\Rooms\Outbound\TemplateAttachments;

use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Příloha e-mailu se zprávou šablony (#2036; PDF nabídky): modul v modulu šablony registrovaný pod
 * {@see RoomsServiceProvider::TEMPLATE_ATTACHMENTS}, stejně jako předmět šablony (`TemplateSubjects`). Jméno je jméno
 * šablony (`room_messages.template`), u zprávy bez šablony druh tvrzení, které nese (`claims`, dokument #2288); zpráva
 * bez modulu odejde e-mailem bez přílohy. Modul jen najde už uložené PDF
 * záznamu, o kterém zpráva je (nic negeneruje) a dá mu věcné jméno; velikost, jméno v hlavičce a selhání hlídá
 * `Rooms\Channels\Email\EmailAttachments`.
 */
interface TemplateAttachment extends Named
{
    /**
     * Uložené PDF ke zprávě `$message` se základem jména souboru bez přípony, jak ho uvidí příjemce
     * (příponu a strop délky přidá jádro); `null`, když PDF není (zatím) k přečtení. Čte ve firmě zprávy
     * z `CompanyContext::run()` volajícího.
     */
    public function of(RoomMessage $message): ?RenderedPdfFile;
}
