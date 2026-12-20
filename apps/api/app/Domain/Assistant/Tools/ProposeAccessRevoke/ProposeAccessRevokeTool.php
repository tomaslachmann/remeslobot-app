<?php

namespace App\Domain\Assistant\Tools\ProposeAccessRevoke;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\RevokeAccess\RevokeAccessCommand;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Návrh vypnutí přístupu `propose_access_revoke(access)` (#1634, story #82 UC-4, „kalendář ti už nedám“): Bára na výslovný
 * pokyn řemeslníka navrhne vypnout přístup kartou ({@see RevokeAccessCommand}, stejná akce jako vypínač v Účtu). Který
 * přístup myslí, pozná model z jeho slov; kód jen ověří druh. Změna přístupů je vždy na potvrzení, proto karta, ne zápis
 * rovnou. Karta téhož přístupu nevznikne dvakrát, různé přístupy čekají vedle sebe; přístup, který Bára nemá, kartu nedá
 * a Bára dostane větu proč. Jen v režimu řemeslník.
 */
final readonly class ProposeAccessRevokeTool implements TurnTool
{
    public const string NAME = 'propose_access_revoke';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_GRANTED = 'Tenhle přístup nemáš, není co vypínat; kartu jsem nezaložila.';

    /** Karta téhož přístupu nevznikne podruhé; různé přístupy se nenahrazují. */
    private const array REPLACING = ['access'];

    /** TODO(#746): změna textu pro model bez evalu; TODO(#1638): případ v eval sadě. */
    private const string DESCRIPTION = 'Navrhne vypnout ti přístup (access), když ti ho řemeslník výslovně bere, třeba „kalendář ti už nedám“. '
        .'Smaže se i to, co jsi z přístupu získala. Když z jeho slov není jasné, který přístup myslí, zeptej se a nehádej. '
        .'Vypne se až po jeho souhlasu; dál pracuj bez přístupu. '.CardAnswerHints::ON_CARD_OR_HERE;

    public function __construct(private CommandCards $cards, private RevokeAccessCommand $command, private AccessKinds $kinds) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'access' => ['type' => 'string', 'enum' => array_map(fn (AccessKind $kind): string => $kind->name(), $this->kinds->all()), 'description' => 'Který přístup vypnout.'],
        ]), StrictSchema::JSON_FLAGS));
    }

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

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($call, $run): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $input = RevokeAccessCommand::input(is_string($call->input['access'] ?? null) ? $call->input['access'] : '');
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }
            // Karta pro přístup, který Bára nemá, by lhala (review #2152 L1); vypnout ho jde jen v rozhovoru jeho držitele.
            $holder = $this->kinds->get($input['access'])->holder(ConversationOwner::of($run->turn));
            if (AccessGrants::state($input['access'], $holder)['state'] !== AccessGrants::GRANTED) {
                return new ToolOutcome(self::NOT_GRANTED);
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(RevokeAccessCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }
}
