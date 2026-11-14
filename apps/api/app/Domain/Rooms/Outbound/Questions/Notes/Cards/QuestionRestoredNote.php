<?php

namespace App\Domain\Rooms\Outbound\Questions\Notes\Cards;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;

/**
 * Místo zavřené otázky z vrácených zpráv se vrátila ta původní z doby před přiřazením (#794). Věta vlastní
 * důvod nese sama a nezačíná jako {@see CardsClosedNote}: když nastane zavření i obnova zároveň, jsou to dvě
 * věty, každá o jedné věci, a obě se čtou samostatně.
 */
final readonly class QuestionRestoredNote implements ClosingNote
{
    public function group(): string
    {
        return 'restored';
    }

    public function sentence(AssistantPersona $persona, int $count): string
    {
        $returned = $persona->gender->pick('Vrátila', 'Vrátil');
        $asked = $persona->gender->pick('ptala', 'ptal');

        return $count > 1
            ? "{$returned} jsem původní otázky, na které jsem se {$asked} dřív, protože se vrátilo přiřazení."
            : "{$returned} jsem původní otázku, na kterou jsem se {$asked} dřív, protože se vrátilo přiřazení.";
    }
}
