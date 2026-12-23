<?php

namespace App\Domain\Rooms\Outbound\TemplateImages;

use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Obrázek, který smí nést zpráva šablony (#1595; platební QR faktury): modul v modulu šablony registrovaný pod
 * {@see RoomsServiceProvider::TEMPLATE_IMAGES}, stejně jako příloha (`TemplateAttachments`) a předmět šablony
 * (`TemplateSubjects`). Jméno je jméno šablony (`room_messages.template`); šablona bez modulu obrázek nenese. Obrázek
 * je jen ze záznamu, o kterém zpráva je, model ho nedodává. Kanál, který obrázek v těle umí (e-mail), ho vloží; ostatní
 * o registr nestojí a zpráva jimi odejde beze změny.
 */
interface TemplateImage extends Named
{
    /**
     * PNG ke zprávě `$message` této šablony; `null`, když záznam obrázek nemá. Čte ve firmě zprávy
     * z `CompanyContext::run()` volajícího.
     */
    public function png(RoomMessage $message): ?string;

    /** Co obrázek je, pro čtečku a klienta, který obrázky neukazuje; zároveň základ jména souboru. */
    public function label(): string;
}
