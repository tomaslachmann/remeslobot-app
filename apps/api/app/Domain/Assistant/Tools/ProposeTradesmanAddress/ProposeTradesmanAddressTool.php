<?php

namespace App\Domain\Assistant\Tools\ProposeTradesmanAddress;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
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
use App\Domain\Proposals\Types\CommandCall;
use Illuminate\Database\Eloquent\ModelNotFoundException;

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
        .'Nic si nedomýšlej: když z jeho slov není jasné, jestli tykání, nebo vykání, zeptej se. Změní se až po jeho souhlasu na kartě, tak mu řekni, že ji má ke schválení.';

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
        $withdraw = null;
        $outcome = $this->cards->raise($call, $run, function () use ($call, $run, $worker, &$withdraw): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $waiting = null;
            try {
                $address = TradesmanAddress::tryFrom(is_string($call->input['address'] ?? null) ? $call->input['address'] : '')
                    ?? throw new Rejection('invalid_address', 'Pošli address: informal (tykání), nebo formal (vykání).');
                $membership = Membership::activeFor($worker) ?? throw new ModelNotFoundException;
                $waiting = CommandCards::pending($subject, $this->command->name(), [])->last();
                $input = SetTradesmanAddressCommand::input($membership->version, $address);
                if ($membership->address_form === $address) {
                    throw new Rejection('unchanged', 'Oslovení je už takhle nastavené, není co měnit.');
                }
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                // Oslovení se vrátilo na stav člena: čekající karta s jiným by šla omylem schválit, stáhne se po složení karty.
                if ($rejection->reasonCode === 'unchanged' && $waiting !== null) {
                    $withdraw = $waiting->id;

                    return ToolOutcome::error(self::WITHDRAWN);
                }

                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            } catch (ModelNotFoundException) {
                return ToolOutcome::error(self::NOT_PROPOSED.'řemeslník nemá aktivní členství ve firmě.');
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetTradesmanAddressCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);

        return $this->cards->withdrawn($run, $withdraw, self::WITHDRAWN) ?? $outcome;
    }
}
