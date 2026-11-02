<?php

namespace App\Domain\Rooms;

/**
 * Původ odchozí zprávy zákazníkovi (ADR 0041, datový model §5 `room_messages.initiated_by`):
 * zahájil ji parťák sám (Hlídač, urgence), řemeslník pokynem, nebo jde o odpověď zákazníkovi,
 * který psal nebo volal první. Tiché hodiny a strop zpráv drží jen `assistant` (#36). U návrhu
 * ke schválení se určí při jeho vzniku a schválení ho nezmění.
 */
enum InitiatedBy: string
{
    case Assistant = 'assistant';
    case Tradesman = 'tradesman';
    case Reply = 'reply';
}
