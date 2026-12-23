<?php

namespace App\Domain\Assistant\Tools\ProposeAccountDeletion;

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
use App\Domain\Proposals\Commands\AccountDeletion\AccountDeletionCards;

/**
 * Návrh smazání účtu `propose_account_deletion(with_export)` (#323, story #72, „chci smazat účet“): Bára napřed vysvětlí,
 * co smazání znamená, a nabídne data ke stažení; jestli je řemeslník chce, řekne modelu on. Karta s podpisem vznikne hned,
 * nebo až jdou data stáhnout ({@see AccountDeletionCards::waitsForExport()}). U účtu, který už ke smazání je, vznikne
 * karta obnovení. Jen v režimu řemeslník.
 */
final readonly class ProposeAccountDeletionTool implements TurnTool
{
    public const string NAME = 'propose_account_deletion';

    /** Výsledek, když karta čeká na export. TODO(#746): změna textu pro model bez evalu. */
    public const string WAITS_FOR_EXPORT = 'Data ke stažení se připravují. Účet se zatím nemaže; otázka na smazání řemeslníkovi přijde sama, až půjdou data stáhnout. Když se data připravit nepodaří, otázka nepřijde a řemeslník o tom dostane zprávu.';

    private const string FAILED = 'Návrh nešel založit';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /**
     * Lhůta uchování faktur je schválně bez čísla, dokud ji nepotvrdí účetní (zakladatel 23. 12. 2026).
     * TODO(#746): změna textu pro model bez evalu; TODO(#1638): případ v eval sadě.
     */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi smazat jeho účet, když o to sám požádá. '
        .'Než ho zavoláš, řekni mu, co smazání znamená: odhlásí se ze všech zařízení, 30 dní může účet obnovit tím, že se přihlásí a obnovení potvrdí, zákazníkům v té době jen potvrdíš příjem zpráv a nic nového nedomluvíš, a pak se smaže všechno včetně faktur. '
        .'Zároveň mu nabídni stáhnout si předtím všechna data a počkej, co odpoví; nepřemlouvej ho. '
        .'Faktury si musí řemeslník podle zákona uchovat sám, i když účet smaže: řekni mu to a doporuč mu data stáhnout. Jak dlouho, neuváděj. '
        .'Když je jeho účet už ke smazání, zeptá se místo toho, jestli ho obnovit. '
        .'Účet se začne mazat až po jeho souhlasu. '.CardAnswerHints::IN_PHONE_SIGNED;

    public function __construct(private CommandCards $cards, private AccountDeletionCards $deletion) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'with_export' => ['type' => 'boolean', 'description' => 'true, když si řemeslník chce data předtím stáhnout; false, když je nechce.'],
            ],
            'required' => ['with_export'],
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
        // Obnovený tah kartu už má: export se kvůli ní znovu nespustí.
        if ($this->cards->raised($run, self::FAILED) === null) {
            try {
                if ($this->deletion->waitsForExport($run->actor(), $run->turn->companyId, ConversationOwner::of($run->turn), $call->input['with_export'] === true, $run->idempotencyKey)) {
                    return new ToolOutcome(self::WAITS_FOR_EXPORT);
                }
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }
        }

        return $this->cards->raise($call, $run, function () use ($run): Deferral|ToolOutcome {
            try {
                [$command, $text] = $this->deletion->card(ConversationOwner::of($run->turn));
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral(app(TurnSubjects::class)->proposalSubjectOf($run->turn), $text, $command);
        }, self::FAILED, [], cardInResult: true);
    }
}
