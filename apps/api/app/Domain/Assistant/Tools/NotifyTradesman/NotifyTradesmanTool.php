<?php

namespace App\Domain\Assistant\Tools\NotifyTradesman;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\PersonaBrief;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\TextQuestion\TextQuestion;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;

/**
 * Oznámení Hlídače řemeslníkovi `notify_tradesman(text)` (#1157, ADR 0044): myšlení řekne řemeslníkovi, co
 * zjistilo, když nepotřebuje jeho rozhodnutí (na to je `ask_for_decision`). Zakládá ho jediné místo pro
 * zprávy řemeslníkovi z tahu ({@see TurnNotice}): subjekt dává tah, klíč volání, takže obnovený tah druhé
 * oznámení nezaloží. Stejné čekající oznámení (druh, subjekt a přesné znění) se odmítne jako
 * `already_pending`, stejně jako otázka (#226; rozhodnutí orchestrátora v #1157).
 *
 * Nad zakázkou jde oznámení na kartu nad zakázkou (#1158), z porady nad firmou do rozhovoru řemeslníka (#263).
 *
 * Bez schválení (zakladatel 3. 11. 2026 u #226: „Otázky a oznámení + šablony zákazníkům“): třída rizika je
 * založení návrhu, které nic neposílá zákazníkovi ani nemění data mimo návrhy. Proto smí běžet i nad tvrdým
 * stropem útraty, kde myslící tah nesmí předat zprávu zákazníkovi (#196): oznámení jde řemeslníkovi.
 */
final readonly class NotifyTradesmanTool implements TurnTool
{
    public const string NAME = 'notify_tradesman';

    private const string DESCRIPTION = 'Napiš řemeslníkovi, co potřebuje vědět, když po něm nic nechceš: co se stalo, co hrozí, co jsi zjistila. '
        .'Když potřebuješ jeho rozhodnutí, zeptej se přes ask_for_decision.';

    /** Oslovení a rod jsou data vrstvy 4 ({@see PersonaBrief}), popis se na ně jen odvolává (#398). */
    private const string TEXT_DESCRIPTION = 'Zpráva pro řemeslníka, krátce a věcně, jako když mu to říkáš osobně. '
        .'Oslovuješ ho a o sobě mluvíš, jak stojí v části „'.PersonaBrief::HEADING.'“.';

    /** Výsledek pro model: oznámení je u řemeslníka, odpověď na něj nepřijde. */
    public const string NOTIFIED = 'Řemeslník to má. Odpověď na oznámení nečekej.';

    /** Totéž, když o tom řemeslník podle dohody vědět nechce. TODO(#746): text pro model bez evalu. */
    public const string NOTED = 'Řemeslník o tom podle dohody vědět nechce: zprávu nedostal, je to zapsané jen v deníku. Neříkej, že to ví, a znovu to neposílej.';

    public const string EMPTY = 'Oznámení je prázdné, nic neodešlo. Napiš, co má řemeslník vědět.';

    /** Výsledek pro model, když stejné oznámení u řemeslníka už čeká (#1157). */
    public const string ALREADY_PENDING = 'Stejné oznámení už u řemeslníka čeká (id %s), znovu ho neposílej.';

    /** Totéž, když je stejné oznámení podle dohody jen v deníku. TODO(#746): text pro model bez evalu. */
    public const string ALREADY_NOTED = 'Stejné oznámení už je zapsané v deníku (id %s), řemeslník o něm podle dohody vědět nechce a zprávu nedostal. Znovu ho neposílej.';

    public function __construct(private TurnNotice $notice) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => ['text' => [
                'type' => 'string', 'minLength' => 1, 'maxLength' => TextQuestion::MAX_QUESTION_LENGTH, 'description' => self::TEXT_DESCRIPTION,
            ]],
            'required' => ['text'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (#212): založení návrhu jde bez schválení. */
    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /** Jen Hlídač: v rozhovoru s řemeslníkem mu Bára odpoví rovnou, v rozhovoru se zákazníkem oznamují nástroje samy. */
    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $text = $call->input['text'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            return ToolOutcome::error(self::EMPTY);
        }

        // O čem text je, kód nečte (ADR 0041): oblast vybere model až s PR 3 z #2539, do té doby ho ztiší jen dohoda o všem.
        $result = $this->notice->tellOnce($call, $run, $text, About::noArea());
        if ($result->rejectionCode('') === RaiseProposal::ALREADY_PENDING) {
            $pending = RaiseProposal::pendingId($result);

            return ToolOutcome::fromAction($result, sprintf($pending === null || $this->notice->heard($run, $pending) ? self::ALREADY_PENDING : self::ALREADY_NOTED, $pending ?? '?'));
        }
        $told = RaisedProposal::id($result);

        return ToolOutcome::ofProposal($result, $told === null || $this->notice->heard($run, $told) ? self::NOTIFIED : self::NOTED, 'Oznámení nešlo poslat');
    }
}
