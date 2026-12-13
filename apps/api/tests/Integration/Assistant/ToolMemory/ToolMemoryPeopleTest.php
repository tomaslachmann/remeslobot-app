<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\NamePerson\NamePersonTool;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\Visits\VisitsTool;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\People;

/*
 * Paměť nástrojů u lidí (#1667, rodič #1492): kandidáty, které nástroj vrátil v dřívější zprávě, Bára ve druhé zprávě
 * použije rovnou přes `person_id`, bez nového hledání jménem. Odvozený fake: odpověď druhého tahu je funkce, která
 * id vyčte z bloku paměti v promptu ({@see ToolMemories::remembered()}); bez paměti test spadne. Pravdu drží kód:
 * `person_id` z paměti se při čtení i zápisu ověří proti databázi (zaniklý člověk dá chybu se jménem čtecího nástroje).
 * „Teď“ je pondělí 23. 11. 2026 10:00 v pásmu firmy, druhá zpráva přijde v 10:04.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dvě kandidátky, pak „Jana“ | `get_person_contact` s `person_id` z bloku, bez `name`, kontakt té Jany |
 * | dva se stejným jménem, pak „ten s telefonem 602…“ | kontakt správného záznamu podle identifikátoru v bloku |
 * | návštěvy: kandidáti, pak jeden | `list_visits` s `person_id` z bloku |
 * | kandidát a „jo“ u přejmenování | `name_person` s `person_id` z bloku zapíše nové jméno |
 * | člověk z paměti mezitím zanikl | chyba jmenuje `search_records`, nic se nezapíše, tah pokračuje |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();

    // Kandidáti z výsledku `$tool` v bloku paměti: person_id, jméno a identifikátor.
    $this->candidates = fn (Prompt $prompt, string $tool): array => json_decode(explode("\n\n", ToolMemories::remembered($prompt, $tool)['result'])[0], true, flags: JSON_THROW_ON_ERROR)['body']['candidates'];
    // `person_id` kandidáta z paměti, který má v `$field` hodnotu `$value`.
    $this->pick = function (Prompt $prompt, string $tool, string $field, string $value): string {
        foreach (($this->candidates)($prompt, $tool) as $candidate) {
            if ($candidate[$field] === $value) {
                return $candidate['person_id'];
            }
        }
        throw new RuntimeException("V paměti není kandidát {$field} = {$value}.");
    };
    $this->body = fn (string $text): array => json_decode(explode("\n\n", $text)[0], true, flags: JSON_THROW_ON_ERROR)['body'];
    $this->secondMessage = fn () => TimeTravel::to($this, '2026-11-23 10:04');
});

afterEach(fn () => Turns::repairInserts());

it('dvě kandidátky, pak „Jana“: get_person_contact s person_id z paměti, bez nového hledání jménem', function () {
    $jana = People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    People::create($this->scene->company, 'Eva Nováková', '+420777555333');
    ToolMemories::say($this->scene, 'Jaký má telefon Nováková?', Reply::withToolCall(PersonContactTool::NAME, ['name' => 'Nováková']));
    ($this->secondMessage)();

    $model = ToolMemories::say($this->scene, 'Jana.', fn (Prompt $prompt) => Reply::withToolCall(PersonContactTool::NAME, ['person_id' => ($this->pick)($prompt, PersonContactTool::NAME, 'name', 'Jana Nováková')]));

    [$text, $error] = ReplyTurns::results($model)[0];
    $last = array_last(ToolMemories::records($this->scene->company));
    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and($error)->toBeFalse()
        ->and(($this->body)($text))->toMatchArray(['name' => 'Jana Nováková', 'identifiers' => [['type' => 'phone', 'value' => '+420 777 555 444']]])
        ->and($last->input)->toBe(['person_id' => $jana]);
});

it('dva se stejným jménem, pak „ten s telefonem 602…“: kontakt správného záznamu podle bloku', function () {
    People::create($this->scene->company, 'Petr Svoboda', '+420777111222');
    $second = People::create($this->scene->company, 'Petr Svoboda', '+420602333444');
    ToolMemories::say($this->scene, 'Jaký má telefon Petr Svoboda?', Reply::withToolCall(PersonContactTool::NAME, ['name' => 'Petr Svoboda']));
    ($this->secondMessage)();

    $model = ToolMemories::say($this->scene, 'Ten s telefonem na 602.', function (Prompt $prompt) {
        $chosen = array_values(array_filter(($this->candidates)($prompt, PersonContactTool::NAME), fn (array $candidate) => str_contains((string) $candidate['identifier'], '602')));
        expect($chosen)->toHaveCount(1);

        return Reply::withToolCall(PersonContactTool::NAME, ['person_id' => $chosen[0]['person_id']]);
    });

    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(($this->body)(ReplyTurns::results($model)[0][0])['identifiers'])->toBe([['type' => 'phone', 'value' => '+420 602 333 444']])
        ->and(array_last(ToolMemories::records($this->scene->company))->input)->toBe(['person_id' => $second]);
});

it('návštěvy: kandidáti, pak jeden z nich: list_visits s person_id z paměti', function () {
    $first = RecordTools::customer($this->scene, 'Marie Horáková', '+420777000011', 'Kotel Dejvice');
    $second = RecordTools::customer($this->scene, 'Marie Horáková', '+420602000022', 'Kotel Břevnov');
    // Proběhlá návštěva se zakládá v čase před ní (nabídnout se dá jen budoucí čas); pak je „teď“ zpět.
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $first->agreed(Appointments::slot('2026-11-16 08:00'));
    $this->travelTo(Appointments::at('2026-11-23 10:00'));
    ToolMemories::say($this->scene, 'Kdy jsem byl u Horákové?', Reply::withToolCall(VisitsTool::NAME, ['name' => 'Horáková']));
    ($this->secondMessage)();

    $model = ToolMemories::say($this->scene, 'U té s číslem na 777.', function (Prompt $prompt) {
        $chosen = array_values(array_filter(($this->candidates)($prompt, VisitsTool::NAME), fn (array $candidate) => str_contains((string) $candidate['identifier'], '777')));

        return Reply::withToolCall(VisitsTool::NAME, ['person_id' => $chosen[0]['person_id']]);
    });

    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(array_last(ToolMemories::records($this->scene->company))->input)->toBe(['person_id' => $first->customerId])
        ->and(($this->body)(ReplyTurns::results($model)[0][0])['visits'])->toHaveCount(1)
        ->and($second->customerId)->not->toBe($first->customerId);
});

it('„myslíš Marii?“ a „jo“: name_person s person_id z paměti zapíše nové jméno; druhá Marie zůstane', function () {
    $marie = People::create($this->scene->company, 'Marie Svobodová', '+420777555444');
    $other = People::create($this->scene->company, 'Marie Svobodová', '+420602555333');
    $forms = ['short_name' => 'Dvořáková', 'initial' => 'D', 'genitive' => 'Dvořákové', 'dative' => 'Dvořákové', 'accusative' => 'Dvořákovou', 'instrumental' => 'Dvořákovou'];
    ToolMemories::say($this->scene, 'Svobodová se vdala, je z ní Dvořáková.', Reply::withToolCall(NamePersonTool::NAME, ['name' => 'Svobodová', 'display_name' => 'Marie Dvořáková', ...$forms]));
    expect(People::load($this->scene->company, $marie)['person']->display_name)->toBe('Marie Svobodová');
    ($this->secondMessage)();

    $model = ToolMemories::say($this->scene, 'Jo, ta na 777.', function (Prompt $prompt) use ($forms) {
        $chosen = array_values(array_filter(($this->candidates)($prompt, NamePersonTool::NAME), fn (array $candidate) => str_contains((string) $candidate['identifier'], '777')));

        return Reply::withToolCall(NamePersonTool::NAME, ['name' => 'Marie Svobodová', 'person_id' => $chosen[0]['person_id'], 'display_name' => 'Marie Dvořáková', ...$forms]);
    });

    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(People::load($this->scene->company, $marie)['person']->display_name)->toBe('Marie Dvořáková')
        ->and(People::load($this->scene->company, $other)['person']->display_name)->toBe('Marie Svobodová');
});

it('person_id z paměti už nikoho neurčuje: chyba jmenuje search_records, nic se nezapíše, tah pokračuje', function (string $tool, array $input) {
    $jana = People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    People::create($this->scene->company, 'Eva Nováková', '+420777555333');
    ToolMemories::say($this->scene, 'Kdo je Nováková?', Reply::withToolCall($tool, [...$input, 'name' => 'Nováková']));
    // Člověk se dnes maže jen výmazem, který tu není; paměť ho ale dál nese: v záznamu se jeho id změní na neexistující.
    DB::connection(Connections::OWNER)->update('update assistant_tool_records set result = replace(result, ?, ?)', [$jana, (string) Str::uuid7()]);
    ($this->secondMessage)();

    $model = ToolMemories::say($this->scene, 'Jana.', fn (Prompt $prompt) => Reply::withToolCall($tool, ['person_id' => ($this->pick)($prompt, $tool, 'name', 'Jana Nováková'), ...$input]));

    [$text, $error] = ReplyTurns::results($model)[0];
    expect($error)->toBeTrue()
        ->and($text)->toContain(SearchRecordsTool::NAME);
})->with([
    'get_person_contact' => [PersonContactTool::NAME, []],
    'list_visits' => [VisitsTool::NAME, []],
    'name_person' => [NamePersonTool::NAME, ['name' => 'Jana Nováková', 'display_name' => 'Jana Dvořáková', 'short_name' => 'Dvořáková', 'initial' => 'D', 'genitive' => 'Dvořákové', 'dative' => 'Dvořákové', 'accusative' => 'Dvořákovou', 'instrumental' => 'Dvořákovou']],
]);

it('čtecí nástroje lidí nevyžadují jméno, když je person_id; popis neříká „pošli znovu jméno“', function (string $tool) {
    $definition = app(TurnTools::class)->get($tool)->definition();
    $schema = json_decode($definition->parametersSchema, true);

    expect($schema['required'] ?? [])->not->toContain('name')
        ->and($definition->description)->not->toContain('znovu jméno');
})->with([PersonContactTool::NAME, VisitsTool::NAME]);
