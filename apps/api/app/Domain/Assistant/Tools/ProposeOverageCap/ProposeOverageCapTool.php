<?php

namespace App\Domain\Assistant\Tools\ProposeOverageCap;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetOverageCap\SetOverageCapCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Subscriptions\Subscription;
use App\Domain\Units\Money\MoneyInput;

/**
 * Změna stropu doplatku větou `propose_overage_cap(overage_cap)` (#1637, story #82 UC-8, „zvedni strop doplatku na 300“):
 * karta s podpisem ({@see SetOverageCapCommand}), do souhlasu platí dosavadní strop. Nová karta nahradí čekající; když se
 * řemeslník vrátí ke stropu, který už platí, čekající karta se stáhne. Předplatné je vždy firmy tahu. Jen v režimu
 * řemeslník, zákazník nástroj nemá.
 */
final readonly class ProposeOverageCapTool implements TurnTool
{
    public const string NAME = 'propose_overage_cap';

    public const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WITHDRAWN = 'Strop doplatku zůstává, jaký je: tuhle částku už má. Dřívější návrh na jeho změnu už neplatí.';

    private const string FAILED = 'Návrh nešel založit';

    /** TODO(#746): změna textu pro model bez evalu; TODO(#1638): případ v eval sadě. */
    private const string DESCRIPTION = 'Navrhne nový měsíční strop doplatku, tedy kolik nejvýš řemeslník za měsíc doplatí za minuty nad ty, které má v ceně („zvedni strop doplatku na 300“). '
        .'Částku musí říct on; když ji neřekl, zeptej se. Strop je vždy kladná částka, zrušit ani vynulovat ho nejde. '
        .'Dnešní strop přečteš přes get_account_overview. Není to strop útraty za AI, ten nastavit nejde. '
        .'Změní se až po jeho souhlasu a platí hned. '.CardAnswerHints::IN_PHONE_SIGNED;

    public function __construct(private CommandCards $cards, private SetOverageCapCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'overage_cap' => MoneyInput::schema('Nový měsíční strop doplatku, jak ho řemeslník řekl.'),
            ],
            'required' => ['overage_cap'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        // Nástroj jen zakládá kartu; strop mění až příkaz po souhlasu s podpisem.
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
        $cap = MoneyInput::minorUnits($call->input['overage_cap'] ?? null);
        if ($cap === null) {
            return ToolOutcome::error(self::NOT_PROPOSED.MoneyInput::INVALID);
        }

        return $this->cards->raiseUnlessUnchanged($call, $run, $this->command->name(), function (SubjectRef $subject) use ($cap): Deferral|Rejection {
            $input = ['overage_cap' => $cap, 'expected_version' => Subscription::query()->first()->version ?? 0];
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return $rejection;
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall($this->command->name(), $input));
        }, self::FAILED, self::NOT_PROPOSED, self::WITHDRAWN);
    }
}
