<?php

namespace App\Domain\Assistant\Sources;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\TurnTool;
use App\Support\Registry\Named;

/**
 * Odkud tah bere, na co odpovídá, podle svého podnětu (`assistant_turns.trigger`): modul v podsložce
 * `Sources/<Zdroj>` registrovaný pod {@see AssistantServiceProvider::SOURCES}, jméno je hodnota podnětu.
 * Smyčka tahu ani nástroje se podle podnětu nevětví. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
interface TurnSource extends Named
{
    /**
     * Vstupy tahu. Prázdné = vstupy zmizely (výmaz) a tah skončí zálohou.
     *
     * @param  list<string>  $channels  kanály, které režim tahu zpracovává
     */
    public function inputs(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs;

    /**
     * Vstupy, které přibyly po posledním vstupu tahu (výlučně) za jeho běhu (#844). Ptá se jen tah
     * v režimu s {@see TurnMode::takesInputsMidTurn()}. Prázdné = nic nepřibylo, nebo zdroj další
     * vstupy za běhu nemá.
     *
     * @param  list<string>  $channels  kanály, které režim tahu zpracovává
     */
    public function arrived(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs;

    /**
     * Podklady, které kód dodává kontrole odpovědi vedle tvrzení; o ně se smí opřít tvrzení s `rests_on`.
     *
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function checkFacts(AssistantTurn $turn): array;

    /** Dostane zákazník šablonu předání, když tah skončí zálohou? Rozhoduje i o tom, co se slíbí v předání. */
    public function templateOnFallback(): bool;

    /** Proč tah tenhle nástroj volat nesmí (věta pro model); `null` = smí. */
    public function refusal(TurnTool $tool): ?string;

    /** Navazuje tah na vstupy, které už vyřídil jiný tah? Pak neposouvá kurzor a ten vstup už je vyřízený. */
    public function followsUp(): bool;
}
