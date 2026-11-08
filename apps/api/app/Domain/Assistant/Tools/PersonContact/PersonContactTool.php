<?php

namespace App\Domain\Assistant\Tools\PersonContact;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\PersonSearch;
use App\Support\Tenancy\CompanyContext;

/**
 * Čtecí nástroj `person_contact(name, person_id)` (#704, „Jaký má telefon Nováková?“): telefon
 * a e-mail člověka ve firmě tahu, nic dalšího. Člověka najde podle jména
 * ({@see PersonSearch}), jméno do 1. pádu převede model (ADR 0041); víc shod vrátí modelu a ten
 * se doptá řemeslníka. Celý seznam lidí nečte: model by dostal adresář firmy, na který se nikdo
 * konkrétně neptal. Jen v rozhovoru s řemeslníkem; třída rizika je čtení.
 */
final readonly class PersonContactTool implements Free, TurnTool
{
    public const string NAME = 'person_contact';

    /** Kolik lidí se stejným jménem model dostane na výběr (stejně jako `visits`). */
    public const int LIMIT = 5;

    private const string DESCRIPTION = 'Telefon a e-mail člověka podle jména. Pošli jméno v 1. pádě a s háčky a čárkami (Nováková, ne Novákovou ani Novakova). '
        .'Když se jménem shoduje víc lidí, zeptej se řemeslníka, kterého myslí, a pak pošli znovu jméno spolu s jeho person_id. '
        .'Řekni mu celé jméno a to, na co se ptal: číslo uvidí jen ve tvé odpovědi. '
        .'Když chce všechny najednou, zeptej se, koho hledá.';

    /** Pro model, když jménu odpovídá víc lidí, než dostal na výběr. */
    private const string MORE_PEOPLE = 'Takových lidí je víc, než je tady. Zeptej se řemeslníka na celé jméno.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, PersonTargets::INPUT_SCHEMA);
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
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        if (self::withoutPerson($call)) {
            return new ToolOutcome('Bez jména nikoho nedohledáš. Zeptej se řemeslníka, koho hledá.');
        }

        return CompanyContext::run($run->turn->companyId, function () use ($call): ToolOutcome {
            // TODO(#596): člen vidí jen lidi ze svých zakázek.
            // O jednoho víc, než model dostane: jen tak se pozná, že na výběr nejsou všichni.
            $people = PersonTargets::of($call, self::LIMIT + 1);

            if ($people === []) {
                return new ToolOutcome('Nikoho takového mezi lidmi firmy nemáš. Zeptej se řemeslníka, jak se jmenuje.');
            }
            if (count($people) > self::LIMIT) {
                return new ToolOutcome(PersonTargets::candidates(self::NAME, array_slice($people, 0, self::LIMIT))->text."\n\n".self::MORE_PEOPLE);
            }
            if (count($people) > 1) {
                return PersonTargets::candidates(self::NAME, $people);
            }

            return SourcedResult::of(self::NAME, ['name' => $people[0]->display_name, 'identifiers' => $people[0]->shownIdentifiers()]);
        });
    }

    /** Volání, které neříká, koho hledá (řemeslník chtěl všechny, ne jednoho). */
    private static function withoutPerson(ToolCall $call): bool
    {
        $name = $call->input['name'] ?? null;
        $id = $call->input['person_id'] ?? null;

        return (! is_string($name) || trim($name) === '') && (! is_string($id) || $id === '');
    }
}
