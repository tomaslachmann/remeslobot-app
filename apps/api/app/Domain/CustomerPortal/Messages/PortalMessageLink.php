<?php

namespace App\Domain\CustomerPortal\Messages;

use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Rooms\Outbound\Links\MessageLink;

/**
 * Odkaz do portálu v odchozí zprávě (#277, sdílený s nabídkou #1530; dodatek ADR 0047): zpráva nese ID odkazu
 * vydaného {@see PortalLinks::issueLinked()}, text jen {@see self::PLACEHOLDER}. Adresu s tokenem složí až odeslání
 * kanálem a výloha zákazníka ({@see PortalLinks::url()}); řemeslník, model, deník, záznam příkazu ani mobil ji nevidí.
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

    public function url(string $companyId, string $ref): string
    {
        return PortalLinks::url($ref);
    }
}
