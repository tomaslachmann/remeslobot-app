<?php

namespace App\Domain\Assistant\Tools\OfferQuickReplies;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\QuickReplies\TurnQuickReplies;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Conversation\Kinds\QuickReplies;

/**
 * `offer_quick_replies(replies)` (#1816, ADR 0049 zásada 8): Bára ke své odpovědi v rozhovoru s řemeslníkem připojí
 * 2 až 4 krátké odpovědi k ťuknutí. Volání nic nezapíše ani neprovede: odpovědi se připojí k závěrečné zprávě tahu
 * ({@see TurnQuickReplies}) a po ťuknutí odejdou jako obyčejná zpráva
 * řemeslníka, takže nic neschvalují. Počet a délku hlídá schéma (brána, krok `tool_input`). Jen režim řemeslníka
 * (zákazník rychlé odpovědi nemá, výloha má #1815). Rozhodnutí s důsledky zůstává `ask_for_decision`.
 */
final readonly class OfferQuickRepliesTool implements Free, TurnTool
{
    public const string NAME = 'offer_quick_replies';

    /** Výsledek pro model: odpovědi jsou přijaté a otázku má napsat sama. */
    public const string OFFERED = 'Rychlé odpovědi jsou připojené k tvé odpovědi. Teď napiš samotnou otázku; možnosti v ní znovu nevyjmenovávej.';

    private const string DESCRIPTION = 'Zavolej před odpovědí, když se řemeslníka ptáš na obyčejnou věc, na kterou mu stačí odpovědět jednou krátkou větou '
        .'z dvou až čtyř možností. Pod tvou odpovědí se mu ukážou jako tlačítka; ťuknutí pošle jeho zprávu a nic neschvaluje ani neprovede. '
        .'Psát a mluvit smí vždy dál. Nevolej u otevřené otázky („Na kolik to vidíš?“) a nevolej pro rozhodnutí s důsledky (peníze, zrušení, zpráva zákazníkovi): to je ask_for_decision.';

    private const string REPLIES_DESCRIPTION = 'Odpovědi řemeslníka, každá krátká (do %d znaků) a v 1. osobě, jak by ji řekl on sám '
        .'(třeba „Omluv se a nabídni jiný čas“, „Ozvu se mu sám“). Každá odpovídá na celou otázku, žádná není z tvého pohledu. '
        .'Možnost „jiná odpověď“ nepřidávej, psát smí vždy.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(['type' => 'object', 'properties' => [
            'replies' => [
                'type' => 'array',
                'minItems' => QuickReplies::MIN,
                'maxItems' => QuickReplies::MAX,
                'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => QuickReplies::MAX_LENGTH],
                'description' => sprintf(self::REPLIES_DESCRIPTION, QuickReplies::MAX_LENGTH),
            ],
        ], 'required' => ['replies'], 'additionalProperties' => false], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Nic nezapisuje, takže to není akce, ale třídu rizika `Free` deklaruje jako čtecí nástroje. */
    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return new ToolOutcome(self::OFFERED);
    }
}
