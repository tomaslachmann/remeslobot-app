<?php

namespace App\Domain\Assistant\Tools\ProposeAccountNameForms;

use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\Names\NameForms;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\CorrectAccountNameForms\CorrectAccountNameFormsCommand;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Návrh tvarů jména řemeslníka `propose_account_name_forms` (#1651, UC-3): řemeslník řekne, jak o něm má Bára mluvit
 * („říkej o mně Petr, ne pan Hájek“), a Bára to navrhne kartou. Tvary (krátké jméno, iniciála a čtyři pády) dodá model
 * v tomhle volání, kód je jen uloží (ADR 0041). Jméno patří členovi, který rozhovor vede: nástroj nemá, čí jméno, takže
 * cizí jméno nezmění. Zapíše se až po souhlasu ({@see CorrectAccountNameFormsCommand}). Třída nástroje je zápis bez dopadu
 * ven (`RaiseProposal`), zakládá jen kartu. Jen v režimu řemeslník; jména lidí řeší `name_person`.
 */
final readonly class ProposeAccountNameFormsTool implements TurnTool
{
    public const string NAME = 'propose_account_name_forms';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téhož příkazu. */
    private const array REPLACING = [];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne, jak o řemeslníkovi píšeš zákazníkům a jak se jeho jméno skloňuje („zákazníkům o mně piš pan Hájek“, „skloňuješ mě špatně: Hájka, Hájkovi“). '
        .'Nepoužívej to na „říkej mi Pepo“, to je oslovení v rozhovoru (propose_tradesman_salutation). '
        .'Platí jen pro jeho vlastní jméno, ne pro zákazníky, jejich jména zapisuj přes name_person, a o jiném členovi firmy se tady nic nemění. '
        .'Krátké jméno je to, co řemeslník řekl, i když je to křestní jméno; pravidlo o příjmení u pole short_name pro tento nástroj neplatí. Iniciálu a pády vyplň sám z toho, co řekl, a nedomýšlej si, co neřekl; když z jeho slov není jasné, jak se o něm má psát, zeptej se. '
        .'Změní se až po jeho souhlasu. '.CardAnswerHints::ON_CARD_OR_HERE;

    public function __construct(private CommandCards $cards, private CorrectAccountNameFormsCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object(NameForms::schemaProperties()), StrictSchema::JSON_FLAGS));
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

    /** Karta s tvary jména, nebo proč nevznikla (tvary nejsou úplné). Stejnou čekající kartu nová nezdvojí, jinou nahradí ({@see CommandCards}). */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($call, $run): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            try {
                $input = CorrectAccountNameFormsCommand::input($call->input);
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(CorrectAccountNameFormsCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }
}
