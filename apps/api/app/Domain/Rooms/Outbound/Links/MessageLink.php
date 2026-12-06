<?php

namespace App\Domain\Rooms\Outbound\Links;

use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Druh odkazu v odchozí zprávě (#277, ADR 0047 dodatek): odkaz, jehož adresa nese oprávnění (odkaz do portálu), se do
 * zprávy neukládá. Uložený text nese jen zástupné místo ({@see placeholder()}) a zpráva druh a odkaz na záznam
 * (`room_messages.link_kind`, `link_ref`); skutečnou adresu složí modul až pro odeslání kanálem a pro výlohu zákazníka
 * ({@see MessageLinks::expand()}). Modul registru pod {@see RoomsServiceProvider::LINKS}, ve složce domény odkazu.
 */
interface MessageLink extends Named
{
    /**
     * Zástupné místo v uloženém textu zprávy, jak ho vidí řemeslník, model i deník („[odkaz do portálu]“).
     *
     * @return non-empty-string
     */
    public function placeholder(): string;

    /**
     * Adresa odkazu, který nese zpráva `$message` (`link_ref`), pro jejího příjemce; `null`, když by příjemce dostal
     * mrtvý nebo cizí odkaz (odvolaný, jiné firmy nebo jiného člověka, klíč z doby vydání už neplatí). Čte ve firmě
     * zprávy.
     */
    public function url(RoomMessage $message): ?string;
}
