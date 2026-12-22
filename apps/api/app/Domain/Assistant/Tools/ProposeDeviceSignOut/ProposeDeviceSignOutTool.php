<?php

namespace App\Domain\Assistant\Tools\ProposeDeviceSignOut;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Modes\Tradesman\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\Devices\DevicesTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SignOutDevice\SignOutDeviceCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Users\Actions\SignOutOtherDevice;

/**
 * Návrh odhlášení zařízení `propose_device_sign_out(device_id)` (#1633, story #82 UC-5, „ztratil jsem starý iPhone“):
 * Bára vybere zařízení ze seznamu {@see DevicesTool} a navrhne ho odhlásit kartou s podpisem ({@see SignOutDeviceCommand},
 * stejná akce jako odhlášení z Účtu). Které zařízení řemeslník myslí, pozná model z jeho slov; kód jen ověří, že zařízení
 * je jeho a přihlášené. Zařízení, které mezi jeho zařízeními není (odhlášené, cizí), zařízení, ze kterého řemeslník píše
 * ({@see TurnInputs::device()}, stejné pravidlo jako akce: {@see SignOutOtherDevice::assertNotCurrent()}), i jediné zařízení
 * řemeslníka kartu nedají: výsledek je chyba „Nic se nenavrhlo: …“ s důvodem a u zařízení, ze kterého píše, i s tím, kde
 * se odhlásí sám (živá zkouška 31: z výsledku bez chyby a bez „nic se nenavrhlo“ Bára složila „návrh je připravený“).
 * Odhlásí se až po souhlasu s podpisem; zařízení, které souhlas podepíše, odhlásit nejde. Jen v režimu řemeslník. Karta
 * stejného zařízení nevznikne dvakrát, karty různých zařízení čekají vedle sebe.
 */
final readonly class ProposeDeviceSignOutTool implements TurnTool
{
    public const string NAME = 'propose_device_sign_out';

    /** Začátek každého výsledku bez karty (chyba, jako u ostatních nástrojů `propose_*`): nic nevzniklo, na nic se nečeká. */
    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /**
     * Výsledek bez karty: zařízení mezi jeho zařízeními není. Odhlášené zařízení ze seznamu zmizí a od cizího nebo
     * neznámého id ho rozlišit nejde, proto věta neříká, které z toho to je. TODO(#746): změna textu pro model bez evalu.
     */
    public const string NOT_AMONG_DEVICES = self::NOT_PROPOSED.'zařízení s tímhle id mezi zařízeními řemeslníka není. Odhlášené zařízení ze seznamu zařízení zmizí.';

    /**
     * Výsledek bez karty: z tohoto zařízení řemeslník píše; kde se odhlásí sám, říká fakt sdílený s výpisem
     * ({@see DevicesTool::SIGN_OUT_HERE}). TODO(#746): změna textu pro model bez evalu.
     */
    public const string WRITING_FROM_IT = self::NOT_PROPOSED.'z tohoto zařízení řemeslník právě píše. '.DevicesTool::SIGN_OUT_HERE;

    /** Výsledek bez karty: zařízení je jediné, tedy to, ze kterého řemeslník píše. TODO(#746): změna textu pro model bez evalu. */
    public const string ONLY_DEVICE = self::NOT_PROPOSED.'je to jediné přihlášené zařízení řemeslníka, tedy to, ze kterého teď píše. '.DevicesTool::SIGN_OUT_HERE;

    private const string FAILED = 'Návrh nešel založit';

    /** Karta téhož zařízení nevznikne podruhé; různá zařízení se nenahrazují. */
    private const array REPLACING = ['device_id'];

    /** TODO(#746): změna textu pro model bez evalu; TODO(#1638): případ v eval sadě. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi odhlásit jeho jiné přihlášené zařízení, třeba ztracený nebo prodaný telefon: přestane na něm platit přihlášení i potvrzování Face ID nebo kódem telefonu. '
        .'device_id vezmi z list_devices. Když jeho slovům odpovídá víc zařízení nebo žádné, zeptej se ho, které myslí (platforma, kdy ho naposledy použil), a nehádej. '
        .'Když výsledek řekne, že zařízení mezi jeho zařízeními není, nic nenavrhuj; když ho list_devices dřív vrátil, je už odhlášené. '
        .'Odhlásí se až po jeho souhlasu. '.CardAnswerHints::IN_PHONE_SIGNED;

    public function __construct(private CommandCards $cards, private SignOutDeviceCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'device_id' => ['type' => 'string', 'description' => 'id zařízení z list_devices.'],
            ],
            'required' => ['device_id'],
        ], StrictSchema::JSON_FLAGS));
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
            // Zařízení jsou vlastníka rozhovoru, stejně jako v list_devices; subjekt karty je jeho rozhovor.
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $devices = SignOutDeviceCommand::devices(ConversationOwner::of($run->turn));
            $device = SignOutDeviceCommand::device($devices, is_string($call->input['device_id'] ?? null) ? $call->input['device_id'] : '');
            if ($device === null) {
                return ToolOutcome::error(self::NOT_AMONG_DEVICES);
            }
            try {
                SignOutOtherDevice::assertNotCurrent($device['id'], TurnInputs::device($run->turn));
            } catch (Rejection) {
                // Pravidlo je akce; důvod akce („obyčejné odhlášení“) je pro API, Bára dostane, kde se odhlásí sám.
                return ToolOutcome::error(self::WRITING_FROM_IT);
            }
            if (count($devices) === 1) {
                return ToolOutcome::error(self::ONLY_DEVICE);
            }
            $input = SignOutDeviceCommand::input($device);
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SignOutDeviceCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }
}
