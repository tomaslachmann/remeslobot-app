<?php

namespace App\Domain\Rooms;

/**
 * Původ odchozí zprávy zákazníkovi (ADR 0041, datový model §5 `room_messages.initiated_by`):
 * zahájil ji parťák sám (Hlídač, urgence), řemeslník pokynem, jde o odpověď zákazníkovi,
 * který psal nebo volal první, nebo o šablonu, kterou tah posílá místo odpovědi (šablona předání,
 * „ověřím to a ozvu se“) a po které zákazník na odpověď pořád čeká (#529). Tiché hodiny a strop
 * zpráv drží jen `assistant` (#36). U návrhu ke schválení se určí
 * při jeho vzniku a schválení ho nezmění. Každá hodnota má modul v registru původů.
 */
enum InitiatedBy: string
{
    case Assistant = 'assistant';
    case Tradesman = 'tradesman';
    case Reply = 'reply';
    case Handoff = 'handoff';
    case ReplyPending = 'reply_pending';
}
