<?php

namespace App\Domain\Assistant\Tools\ProposeTradesmanAddress;

use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetTradesmanAddress\SetTradesmanAddressCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Návrh oslovení `propose_tradesman_address` (#1646, UC-3): řemeslník řekne, jestli mu má parťák tykat, nebo vykat
 * („vykej mi“, „tykej mi“), a Bára to navrhne kartou. Jen tykání/vykání; co řemeslník řekl, rozhodne model a kód tvar
 * jen uloží (ADR 0041). Oslovení patří členovi, který rozhovor vede, jiného člena karta nezmění. Zapíše se až po
 * souhlasu ({@see SetTradesmanAddressCommand}). Třída nástroje je zápis bez dopadu ven (`RaiseProposal`), zakládá jen
 * kartu. Jen v režimu řemeslník; zákazník operaci nemá (`CustomerNever`).
 */
final readonly class ProposeTradesmanAddressTool implements TurnTool
{
    public const string NAME = 'propose_tradesman_address';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téhož příkazu. */
    private const array REPLACING = [];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi, jak ho oslovuješ: tykáš mu (informal), nebo vykáš (formal). Volej, když o to řekne („vykej mi“, „tykej mi“, „nevykej mi“) '
        .'nebo když ses ho na to v seznámení zeptala a odpověděl. Platí jen pro něj a jen pro to, jak mluvíš ty; zákazníkům vykáš dál a texty aplikace se nemění. '
        .'Nic si nedomýšlej: když z jeho slov není jasné, jestli tykání, nebo vykání, zeptej se. Změní se až po jeho souhlasu. '.CardAnswerHints::ON_CARD_OR_HERE;

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string WITHDRAWN = 'Oslovení je už takhle nastavené, není co měnit. Čekající kartu s jiným oslovením jsem stáhla, ať ji řemeslník omylem neschválí; nic dalšího nenavrhuj.';

    public function __construct(private CommandCards $cards, private SetTradesmanAddressCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'address' => ['type' => 'string', 'enum' => array_column(TradesmanAddress::cases(), 'value'), 'description' => 'informal = tykáš mu, formal = vykáš mu.'],
            ],
            'required' => ['address'],
            'additionalProperties' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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

    /** Karta s oslovením, nebo proč nevznikla (neplatná hodnota, nic se nemění). Stejnou čekající kartu nová nezdvojí, jinou nahradí ({@see CommandCards}). */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $worker = TradesmanCalendar::worker($run);

        return $this->cards->raiseUnlessUnchanged($call, $run, $this->command->name(), function (SubjectRef $subject) use ($call, $worker): Deferral|Rejection {
            try {
                $address = TradesmanAddress::tryFrom(is_string($call->input['address'] ?? null) ? $call->input['address'] : '')
                    ?? throw new Rejection('invalid_address', 'Pošli address: informal (tykání), nebo formal (vykání).');
                $membership = Membership::activeFor($worker) ?? throw new Rejection('no_member', 'řemeslník nemá aktivní členství ve firmě.');
                $input = SetTradesmanAddressCommand::input($address);
                if ($membership->address_form === $address) {
                    throw new Rejection('unchanged', 'Oslovení je už takhle nastavené, není co měnit.');
                }
                $this->command->validate($input, $subject);

                return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetTradesmanAddressCommand::NAME, $input));
            } catch (Rejection $rejection) {
                return $rejection;
            }
        }, self::FAILED, self::NOT_PROPOSED, self::WITHDRAWN, self::REPLACING);
    }
}
