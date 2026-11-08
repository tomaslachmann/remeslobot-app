<?php

namespace App\Domain\Rooms\Outbound\Questions\Notes\Cards;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\Questions\Notes\ClosingNote;

/** Karta z vrácených zpráv zmizela a Bára řekne proč, jak by to řekla člověku. */
final readonly class CardsClosedNote implements ClosingNote
{
    public function group(): string
    {
        return 'cards';
    }

    public function sentence(AssistantPersona $persona, int $count): string
    {
        $closed = $persona->gender->pick('zavřela', 'zavřel');

        return ($count > 1 ? "Přiřazení se vrátilo, takže tyhle věci už řešit nemusíme a {$closed} jsem je. " : "Přiřazení se vrátilo, takže tohle už řešit nemusíme a {$closed} jsem to. ")
            .$persona->tradesmanAddress->pick('Kdyby bylo potřeba, zeptám se tě znovu.', 'Kdyby bylo potřeba, zeptám se vás znovu.');
    }
}
