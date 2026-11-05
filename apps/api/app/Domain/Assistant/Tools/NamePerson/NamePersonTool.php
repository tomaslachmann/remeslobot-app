<?php

namespace App\Domain\Assistant\Tools\NamePerson;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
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
 * potřeba; kód je jen uloží. Zapíše jen člověka určeného jistě: `person_id`, celé dosavadní jméno,
 * nebo telefon či e-mail přesnou shodou. Část jména by přepsala jiného člověka („Novák“ najde
 * i Marii Novákovou), proto vrátí kandidáty i pro jednoho člověka a zápis nechá na volání s jeho
 * `person_id`. Kontakty parťák za uživatele zapíše rovnou (`FreeForUser`); jen v rozhovoru
 * s řemeslníkem, zákazník data lidí nezmění (`CustomerNever`).
 */
final readonly class NamePersonTool implements TurnTool
{
    public const string NAME = 'name_person';

    /** Kolik lidí, které jméno neurčuje jistě, model dostane na výběr. */
    private const int CANDIDATES = 5;

    /** Co dál, přímo u kandidátů: tady se model rozhoduje, jestli zapíše, nebo se zeptá. */
    private const string AFTER_CANDIDATES = 'Nic se neuložilo. Sedí-li řemeslníkova věta na jediného kandidáta, i jen příjmením, hned pošli name_person znovu s jeho person_id a novým celým jménem. Řekl to řemeslník sám, potvrzení nepotřebuješ, neptej se ho. '
        .'Když je kandidátů víc nebo věta nesedí (jiné křestní jméno, jiný rod), zeptej se řemeslníka, koho myslí.';

    private const string DESCRIPTION = 'Uloží, jak se člověk jmenuje a jak se o něm mluví, když to řemeslník řekne: pojmenuje člověka bez jména („to číslo je Karel Novák“), '
        .'přejmenuje ho, nebo opraví krátké jméno či tvar. Tvary řemeslníkovi neukazuj a neptej se na ně: vyplníš je sám. '
        .'Vždy pošli krátké jméno, iniciálu a všechny pády podle toho, jak se o něm má mluvit teď, po přejmenování z nového jména. '
        .'Rovnou se zapíše jen člověk určený jistě: celým dosavadním jménem, telefonem, e-mailem nebo person_id. Jinak výsledek vrátí kandidáty a nic nezmění. '
        .'Je-li mezi nimi jediný a řemeslník zjevně myslí jeho (řekl Svobodová, kandidátka je Eva Svobodová), pošli znovu jeho person_id. Když je jich víc, nebo věta na kandidáta nesedí (řekl pan Svoboda, kandidátka je Eva Svobodová), zeptej se řemeslníka, koho myslí. '
        .'V odpovědi řekni, koho a na co jsi změnil, ať případnou záměnu hned pozná.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Koho řemeslník myslí: jeho celé dosavadní jméno v 1. pádě, nebo tolik z něj, kolik řekl. Když řemeslník řekl číslo nebo e-mail, nebo člověk jméno nemá, jeho telefon či e-mail. Nové jméno sem nepatří, to je display_name.'],
                'person_id' => ['type' => 'string', 'description' => 'ID člověka z předchozího výsledku s kandidáty.'],
                'display_name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Nové celé jméno, jen když ho řemeslník dává nebo mění. Řekne-li jen nové příjmení, křestní jméno nech (Petr Malý, nově Velký → Petr Velký). Krátké jméno, iniciála a pády pak musí být z tohoto nového jména, ne ze starého. Když opravuje jen tvar nebo krátké jméno, vynech ho.'],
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
        $actions = app(Actions::class);
        $earlier = $actions->completed($run->actor(), NamePerson::class, $run->idempotencyKey);
        if ($earlier !== null) {
            // Obnovené volání: člověk se už jmenuje nově, hledání podle starého jména by ho nenašlo
            // a model by dostal lživé „nikoho takového“. Původní výsledek, jako podržení termínu.
            return self::outcome($earlier);
        }
        [$person, $candidates] = CompanyContext::run($run->turn->companyId, fn (): array => self::target($call));
        if ($person === null) {
            return $candidates === []
                ? new ToolOutcome('Nikoho takového mezi lidmi firmy nemáš. Zeptej se řemeslníka, koho myslí.')
                : new ToolOutcome(PersonTargets::candidates(self::NAME, $candidates)->text."\n\n".self::AFTER_CANDIDATES);
        }
        $displayName = $call->input['display_name'] ?? null;

        return self::outcome($actions->run($run->actor(), new NamePerson($person->id, is_string($displayName) ? $displayName : null, array_intersect_key($call->input, NameForms::schemaProperties())), $run->idempotencyKey));
    }

    /**
     * Koho volání určuje jistě, jinak koho by mohlo myslet: `[člověk, []]`, nebo `[null, kandidáti]`.
     *
     * @return array{0: ?Person, 1: list<Person>}
     */
    private static function target(ToolCall $call): array
    {
        $id = $call->input['person_id'] ?? null;
        $byId = is_string($id) && $id !== '';
        $name = $call->input['name'] ?? null;
        $name = is_string($name) ? trim($name) : '';
        // Přesný identifikátor má přednost: číslo může být i částí jména někoho jiného.
        $byIdentifier = $byId ? null : app(PersonLookup::class)->byAnyIdentifier($name);
        if ($byIdentifier !== null) {
            return [$byIdentifier, []];
        }
        $people = PersonTargets::of($call, self::CANDIDATES);

        return count($people) === 1 && ($byId || $people[0]->display_name === $name) ? [$people[0], []] : [null, $people];
    }

    /** Text je z dat výsledku akce, takže je po obnově stejný. */
    private static function outcome(Result $result): ToolOutcome
    {
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, "Neuloženo: {$result->reason}");
        }
        $before = $result->data['before'] ?? null;
        $after = $result->data['after'] ?? null;

        return ToolOutcome::fromAction($result, 'Uloženo: '.(is_string($before) ? $before : '').' → '.(is_string($after) ? $after : '').'. Sedí krátké jméno a tvary na nové jméno? Když ne, hned je oprav dalším voláním s novým jménem v name, neptej se.');
    }
}
