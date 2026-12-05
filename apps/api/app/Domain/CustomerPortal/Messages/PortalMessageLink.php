<?php

namespace App\Domain\CustomerPortal\Messages;

use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Rooms\Outbound\Links\MessageLink;
use App\Domain\Rooms\RoomMessage;

/**
 * Odkaz do portálu v odchozí zprávě (#277, sdílený s nabídkou #1530; dodatek ADR 0047): zpráva nese ID odkazu
 * vydaného {@see PortalLinks::issueLinked()}, text jen {@see self::PLACEHOLDER}. Adresu s tokenem složí až odeslání
 * kanálem a výloha zákazníka ({@see PortalLinks::messageUrl()}), jen pro zákazníka místnosti zprávy a jen klíčem, jehož
 * otisk server drží; řemeslník, model, deník, záznam příkazu ani mobil ji nevidí.
 */
final readonly class PortalMessageLink implements MessageLink
{
    public const string NAME = 'portal';

    /** Zástupné místo v textu šablony a uložené zprávy. */
    public const string PLACEHOLDER = '[odkaz do portálu]';

    public function name(): string
    {
        return self::NAME;
    }

    public function placeholder(): string
    {
        return self::PLACEHOLDER;
    }

    public function __construct(private PortalLinks $links) {}

    public function url(RoomMessage $message): ?string
    {
        return $message->link_ref === null ? null : $this->links->messageUrl($message->company_id, $message->link_ref, $message->room_id);
    }
}
