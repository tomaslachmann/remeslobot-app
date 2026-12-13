<?php

namespace App\Domain\Assistant\Tools\SkipCustomerReply;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Řemeslník Báře řekl, ať zákazníkovi nic nepíše (#827 B1, rozhodnutí manažera k review #829, precedens
 * zakladatele 8. 11. 2026 u `close_handoff`: „Respektovat (Recommended)“): `skip_customer_reply()` ukončí
 * navazující tah bez zprávy zákazníkovi a bez předání. Jestli to řemeslník chce, posoudí Bára z jeho slov,
 * kód je nečte (ADR 0041). Stejně skončí navazující tah, jehož odpověď už zákazníkovi odešla s jinou zprávou (#1993, `in_flight`).
 *
 * Projde jen v navazujícím tahu ({@see TurnSource::followsUp()}); v tahu nad
 * zprávou zákazníka by zákazník zůstal bez odpovědi, tam ho nástroj odmítne. Tah, který ho použil, je
 * vyřízený ({@see self::skipped()}). Když Bára neodpoví ani ho nepoužije, záloha zůstává: předání se neztratí.
 * Nic nezapisuje ani neposílá, třída rizika je čtení (značka `Free`).
 *
 * TODO(#746): eval sada zatím neumí navazující tah; chybí v ní případ „nic mu nepiš“ a „Ne“ k nástroji
 * `skip_customer_reply` a odpovědi na kartu (#827).
 */
final readonly class SkipCustomerReplyTool implements Free, TurnTool
{
    public const string NAME = 'skip_customer_reply';

    private const string DESCRIPTION = 'Jen u vstupu from tradesman_answer: zavolej, když řemeslník nechce, aby se to zákazník od tebe dozvěděl '
        .'(třeba ozve se mu sám), nebo když už mu to odešlo v dřívější zprávě. Zákazníkovi nic nepošleš a tím končíš. Jinak odpověz přes reply_customer.';

    public const string SKIPPED = 'Zákazníkovi nic nepíšeš.';

    public const string NOT_HERE = 'Tohle jde jen, když předáváš, co řekl řemeslník. Zákazník čeká na odpověď: odpověz mu, nebo se zeptej řemeslníka.';

    public function __construct(private TurnJournal $journal) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{}}');
    }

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
        return [AssistantMode::Customer];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Zdroje tahu až tady: jejich graf vede zpět ke katalogu nástrojů a v konstruktoru by vznikl cyklus.
        if (! app(TurnSources::class)->of($run->turn)->followsUp()) {
            return ToolOutcome::error(self::NOT_HERE);
        }

        return new ToolOutcome(self::SKIPPED, endsTurn: true);
    }

    /** Použila Bára v tahu `$turn` nástroj a prošel? Pak je tah vyřízený bez zprávy zákazníkovi. */
    public function skipped(AssistantTurn $turn): bool
    {
        return $this->journal->steps($turn)->succeeded(self::NAME);
    }
}
