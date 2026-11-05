<?php

namespace App\Domain\Assistant\Tools\NamePerson;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Person;
use App\Domain\People\PersonLookup;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápisový nástroj `name_person` (#458): řemeslník větou člověka pojmenuje, přejmenuje, nebo opraví,
 * jak se o něm mluví („Horáková se vdala, je z ní Dvořáková“, „Malému říkej Pepa“). Tvary dodává
 * model přímo ve volání stejně jako na pozadí ({@see NameForms}), takže druhé volání modelu není
 * potřeba; kód je jen uloží. Člověka najde jako `visits` podle jména, a člověka bez jména podle
 * telefonu nebo e-mailu přesnou shodou. Kontakty parťák za uživatele zapíše rovnou (`FreeForUser`);
 * jen v rozhovoru s řemeslníkem, zákazník data lidí nezmění (`CustomerNever`).
 */
final readonly class NamePersonTool implements TurnTool
{
    public const string NAME = 'name_person';

    /** Kolik lidí se stejným jménem model dostane na výběr. */
    private const int CANDIDATES = 5;

    private const string DESCRIPTION = 'Uloží, jak se člověk jmenuje a jak se o něm mluví, když to řemeslník řekne: pojmenuje člověka bez jména („to číslo je Karel Novák“), '
        .'přejmenuje ho, nebo opraví krátké jméno či tvar. Řekl-li to řemeslník, ulož to rovnou, nic se ho neptej a tvary mu neukazuj: vyplníš je sám. '
        .'Vždy pošli krátké jméno, iniciálu a všechny pády podle toho, jak se o něm má mluvit teď, po přejmenování z nového jména. '
        .'Když se jménem shoduje víc lidí, zeptej se řemeslníka, kterého myslí, a pak pošli jeho person_id.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Koho řemeslník myslí: jeho dosavadní jméno v 1. pádě, nebo u člověka bez jména jeho telefon či e-mail.'],
                'person_id' => ['type' => 'string', 'description' => 'ID člověka z předchozího výsledku, když se jménem shodovalo víc lidí.'],
                'display_name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Nové celé jméno, jen když ho řemeslník dává nebo mění. Když opravuje jen tvar nebo krátké jméno, vynech ho.'],
                ...NameForms::schemaProperties(),
            ],
            'required' => ['name', ...array_keys(NameForms::schemaProperties())],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return NamePerson::class;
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
        $people = CompanyContext::run($run->turn->companyId, fn (): array => self::people($call));

        if ($people === []) {
            return new ToolOutcome('Nikoho takového mezi lidmi firmy nemáš. Zeptej se řemeslníka, koho myslí.');
        }
        if (count($people) > 1) {
            return PersonTargets::candidates(self::NAME, $people);
        }
        $displayName = $call->input['display_name'] ?? null;
        $result = app(Actions::class)->run($run->actor(), new NamePerson($people[0]->id, is_string($displayName) ? $displayName : null, array_intersect_key($call->input, NameForms::schemaProperties())), $run->idempotencyKey);

        return ToolOutcome::fromAction($result, $result->ok() ? 'Uloženo. Od teď se o něm v aplikaci mluví takhle.' : "Neuloženo: {$result->reason}");
    }

    /** @return list<Person> */
    private static function people(ToolCall $call): array
    {
        $people = PersonTargets::of($call, self::CANDIDATES);
        $name = $call->input['name'] ?? null;
        if ($people !== [] || ! is_string($name) || ($call->input['person_id'] ?? '') !== '') {
            return $people;
        }
        $byIdentifier = app(PersonLookup::class)->byAnyIdentifier($name);

        return $byIdentifier === null ? [] : [$byIdentifier];
    }
}
