<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Paměť nástrojů u šuplíku (#1667, rodič #1492): adresy řádků a kurzor výpisu, které nástroj vrátil v dřívější zprávě,
 * Bára ve druhé zprávě použije rovnou: „ukaž tu koupelnu“ po výpisu a „a další“ po stránce s `next_cursor`. Odvozený
 * fake (adresa a kurzor z bloku paměti v promptu, bez bloku test spadne). Pravdu drží kód: adresa se čte jen ve firmě
 * tahu a zaniklý záznam vrátí větu s čtecími nástroji. „Teď“ je pondělí 9. 11. 2026 10:00, druhá zpráva přijde v 10:04.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | výpis zakázek, pak „ukaž tu břevnovskou“ | `get_record` s adresou řádku z bloku, bez nového výpisu |
 * | výpis s `next_cursor`, pak „a další“ | `list_records` se stejnými filtry a kurzorem z bloku, vrátí zbytek |
 * | adresa z paměti už záznam nemá | věta jmenuje `search_records` i `list_records`, tah pokračuje |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['scene' => $this->scene] = RecordTools::scene();
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    Turns::drainEvents();

    $this->parse = fn (string $text): array => json_decode(explode("\n\n", $text)[0], true, flags: JSON_THROW_ON_ERROR)['body'];
    $this->body = fn (Prompt $prompt, string $tool): array => ($this->parse)(ToolMemories::remembered($prompt, $tool)['result']);
    $this->secondMessage = fn () => TimeTravel::to($this, '2026-11-09 10:04');
    $this->firstPage = fn () => ToolMemories::say($this->scene, 'Vypiš mi zakázky.', Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'jobs', 'sort' => 'oldest', 'limit' => 2]));
});

afterEach(fn () => Turns::repairInserts());

it('výpis zakázek, pak „ukaž tu břevnovskou“: get_record s adresou řádku z paměti, bez nového výpisu', function () {
    ToolMemories::say($this->scene, 'Vypiš mi zakázky.', Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'jobs']));
    ($this->secondMessage)();

    $model = ToolMemories::say($this->scene, 'Ukaž tu břevnovskou.', function (Prompt $prompt) {
        $rows = array_column(($this->body)($prompt, ListRecordsTool::NAME)['items'], 'address', 'title');

        return Reply::withToolCall(GetRecordTool::NAME, ['address' => $rows['Kotel Břevnov']]);
    });

    [$text, $error] = ReplyTurns::results($model)[0];
    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and($error)->toBeFalse()
        ->and(($this->parse)($text)['record']['title'])->toBe('Kotel Břevnov')
        ->and(array_last(ToolMemories::records($this->scene->company))->input['address'])->toStartWith('jobs/');
});

it('výpis s next_cursor, pak „a další“: list_records se stejnými filtry a kurzorem z paměti vrátí zbytek', function () {
    ($this->firstPage)();
    ($this->secondMessage)();

    $firstPage = [];
    $model = ToolMemories::say($this->scene, 'A další.', function (Prompt $prompt) use (&$firstPage) {
        $first = ($this->body)($prompt, ListRecordsTool::NAME);
        $firstPage = array_column($first['items'], 'address');
        expect($firstPage)->toHaveCount(2);

        return Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'jobs', 'sort' => 'oldest', 'limit' => 2, 'cursor' => $first['next_cursor']]);
    });

    $rest = ($this->parse)(ReplyTurns::results($model)[0][0]);
    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and($rest['count'])->toBe(4)
        ->and($rest['items'])->toHaveCount(2)
        ->and($rest)->not->toHaveKey('next_cursor')
        ->and(array_intersect(array_column($rest['items'], 'address'), $firstPage))->toBe([]);
});

it('adresa z paměti už záznam nemá: věta jmenuje search_records a list_records, tah pokračuje', function () {
    ($this->firstPage)();
    $row = ToolMemories::records($this->scene->company)[0];
    $address = ($this->parse)($row->result)['items'][0]['address'];
    // Záznam zakázky se mezi tahy ztratil: v paměti zůstala jeho adresa, ve firmě už není.
    DB::connection(Connections::OWNER)->update('update assistant_tool_records set result = replace(result, ?, ?)', [$address, 'jobs/'.Str::uuid7()]);
    ($this->secondMessage)();

    $model = ToolMemories::say($this->scene, 'Ukaž tu první.', function (Prompt $prompt) {
        // Zaniklá adresa je první v bloku; první položka se po náhradě nese pod novým id.
        return Reply::withToolCall(GetRecordTool::NAME, ['address' => ($this->body)($prompt, ListRecordsTool::NAME)['items'][0]['address']]);
    });

    [$text, $error] = ReplyTurns::results($model)[0];
    expect($error)->toBeFalse()
        ->and($text)->toContain(SearchRecordsTool::NAME)->toContain(ListRecordsTool::NAME)
        ->and($model->prompts())->toHaveCount(2);
});

it('popisy čtecích nástrojů šuplíku posílají k adrese a kurzoru z dřívějšího výsledku', function () {
    $tools = app(TurnTools::class);

    expect($tools->get(GetRecordTool::NAME)->definition()->description)->toContain('dřívějšího tahu')
        ->and($tools->get(ListRecordsTool::NAME)->definition()->description)->toContain('z dřívějška');
});
