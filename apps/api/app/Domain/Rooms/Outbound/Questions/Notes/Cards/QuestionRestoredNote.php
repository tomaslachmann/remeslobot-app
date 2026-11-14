<?php

namespace App\Domain\Rooms\Outbound\Questions\Notes\Cards;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;

/** Místo zavřené otázky z vrácených zpráv se vrátila ta původní z doby před přiřazením (#794). */
final readonly class QuestionRestoredNote implements ClosingNote
{
    public function group(): string
    {
        return 'restored';
    }

    public function sentence(AssistantPersona $persona, int $count): string
    {
        $restored = $persona->gender->pick('vrátila', 'vrátil');
        $asked = $persona->gender->pick('ptala', 'ptal');

        return $count > 1
            ? "Přiřazení se vrátilo, takže jsem {$restored} původní otázky, na které jsem se ptala dřív."
            : "Přiřazení se vrátilo, takže jsem {$restored} původní otázku, na kterou jsem se ptala dřív.";
    }
}
