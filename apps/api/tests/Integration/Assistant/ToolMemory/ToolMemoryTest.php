<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\ContextAnnotations;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\People;
use Tests\TestCase;

/*
 * Paměť nástrojů v rozhovoru řemeslníka (#1660, rodič #1492): scény, zápis, místo bloku v promptu, obnova a selhání
 * zápisu. Odvozený fake: odpověď druhého tahu je funkce, která id vyčte z bloku paměti v promptu
 * ({@see ToolMemories::remembered()}). Když paměť id nedodá, není odkud ho vzít a test spadne.
 * „Teď“ je pondělí 9. 11. 2026 10:00 v pásmu firmy, druhá zpráva přijde v 10:04.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('výpis kalendáře, pak „ten čtvrteční odpolední zruš“: zruší se záznam s id z paměti bez nového výpisu', function () {
    $morning = (string) Str::uuid7();
    $afternoon = (string) Str::uuid7();
    $this->scene->calendarRow('busy_times', ['id' => $morning, 'source' => 'said', 'during' => '[2026-11-12 09:00+01,2026-11-12 10:30+01)']);
    $this->scene->calendarRow('busy_times', ['id' => $afternoon, 'source' => 'said', 'during' => '[2026-11-12 14:00+01,2026-11-12 15:30+01)']);
    Turns::drainEvents();
    ToolMemories::say($this->scene, 'Co mám zapsané tenhle týden?', ToolMemories::listing());

    TimeTravel::to($this, '2026-11-09 10:04');
    $model = ToolMemories::say($this->scene, 'To čtvrteční odpolední zruš.', function (Prompt $prompt): Reply {
        $entries = json_decode(ToolMemories::remembered($prompt, ListCalendarEntriesTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['entries'];
        $thursday = array_values(array_filter($entries, fn (array $entry) => $entry['starts_at'] === '2026-11-12T14:00:00+01:00'));

        return Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $thursday[0]['id'] ?? 'nevim']);
    });

    expect(CompanyContext::run($this->scene->company->id, fn () => DB::table('busy_times')->pluck('id')->all()))->toBe([$morning])
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(array_map(fn (ToolRecord $record) => $record->tool_name, ToolMemories::records($this->scene->company)))->toBe([ListCalendarEntriesTool::NAME, CancelCalendarEntryTool::NAME]);
});

it('výpis plateb je chyba s daty: uloží se, v bloku má (chyba) a „ta pětistovka“ vezme payment_id i job_id z paměti', function () {
    $company = $this->scene->company;
    $job = DocumentDrafts::job($company);
    $pay = function (int $payable, int $amount) use ($job, $company): string {
        $document = DocumentDrafts::create($company, job: $job);
        expect(CompanyActions::run($company, new IssueDocumentContent($document, lumpSum: $payable))->ok())->toBeTrue()
            ->and(CompanyActions::run($company, new RecordManualPayment($document, $amount), actor: Actor::tradesman($company->id, $this->scene->workerId))->ok())->toBeTrue();

        return CompanyContext::run($company->id, fn () => (string) DB::table('payment_allocations')->where('document_id', $document)->value('payment_id'));
    };
    $small = $pay(900000, 50000);
    $pay(400000, 120000);
    Turns::drainEvents();
    ToolMemories::say($this->scene, 'Stornuj platbu, jednu jsem zapsal omylem.', Reply::withToolCall(ReversePaymentTool::NAME, ['job_id' => $job, 'document_number' => null, 'payment_id' => null]));
    // První tah je příprava: id zakázky dodává test, nález se zahodí. Druhý tah je slepý, id bere jen z paměti.
    BlindFake::takeViolations();

    TimeTravel::to($this, '2026-11-09 10:04');
    $model = ToolMemories::say($this->scene, 'Tu pětistovku.', function (Prompt $prompt): Reply {
        $listed = ToolMemories::remembered($prompt, ReversePaymentTool::NAME);
        preg_match('~^'.preg_quote(ToolMemoryBlock::ERROR, '~').'.*?([0-9a-f-]{36}): 500 Kč~u', $listed['result'], $payment);

        return Reply::withToolCall(ReversePaymentTool::NAME, ['job_id' => $listed['input']['job_id'], 'document_number' => null, 'payment_id' => $payment[1] ?? 'nevim']);
    });
    $card = CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [ReversePaymentTool::NAME])->value('payload'));

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(json_decode((string) $card, true)['command']['input']['payment_id'] ?? null)->toBe($small)
        ->and(ToolMemories::records($company)[0]->is_error)->toBeTrue();
});

it('dvě kandidátky, pak „Jana“: get_person_contact s person_id z paměti', function () {
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    People::create($this->scene->company, 'Eva Nováková', '+420777555333');
    ToolMemories::say($this->scene, 'Jaký má telefon Nováková?', Reply::withToolCall(PersonContactTool::NAME, ['name' => 'Nováková']));

    TimeTravel::to($this, '2026-11-09 10:04');
    $model = ToolMemories::say($this->scene, 'Jana.', function (Prompt $prompt): Reply {
        $candidates = json_decode(ToolMemories::remembered($prompt, PersonContactTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['candidates'];
        $jana = array_values(array_filter($candidates, fn (array $candidate) => $candidate['name'] === 'Jana Nováková'));

        return Reply::withToolCall(PersonContactTool::NAME, ['name' => 'Nováková', 'person_id' => $jana[0]['person_id'] ?? 'nevim']);
    });
    $body = json_decode(explode("\n\n", ReplyTurns::results($model)[0][0])[0], true, flags: JSON_THROW_ON_ERROR)['body'];

    expect($body['name'])->toBe('Jana Nováková')
        ->and($body['identifiers'])->toBe([['type' => 'phone', 'value' => '+420 777 555 444']]);
});

it('ukládá se čistý text výsledku a vstup; blok je ve vrstvě 5 hned za popisem subjektu, ne ve stabilním prefixu', function () {
    $first = ToolMemories::say($this->scene, 'Co mám tenhle týden?', ToolMemories::listing());
    $record = ToolMemories::records($this->scene->company)[0];

    TimeTravel::to($this, '2026-11-09 10:04');
    $prompt = ToolMemories::say($this->scene, 'Díky.')->prompts()[0];
    $block = ToolMemoryBlock::HEADER."\n[pondělí 9. 11. v 10:00] list_calendar_entries {\"to\":\"2026-11-15\",\"from\":\"2026-11-09\"}\n→ ".$record->result;
    // Popis subjektu je JSON rozhovoru s dnešním dnem; blok jde za něj, ne před tón a subjekt.
    $subject = strpos($prompt->system, '"today"');

    expect($record->result)->toBe(ReplyTurns::results($first)[0][0])
        ->and($record->input)->toEqual(['from' => '2026-11-09', 'to' => '2026-11-15'])
        ->and([$record->mode, $record->scope_person_id, $record->replay, $record->is_error])->toBe(['tradesman', null, 'full', false])
        ->and($subject)->not->toBeFalse()
        ->and(strpos($prompt->system, $block))->toBeGreaterThan($subject)
        ->and(implode("\n", array_map(fn ($segment) => $segment->text, $prompt->stablePrefix)))->not->toContain(ToolMemoryBlock::HEADER)
        ->and(ToolMemories::replayed($first))->toBeFalse();
});

it('odmítnutí brány se neukládá, provedené volání vedle něj ano', function () {
    ToolMemories::say($this->scene, 'Co mám?', ToolMemories::listing("2026-11-09\u{0}"), ToolMemories::listing(to: '2026-11-10'));

    expect(array_map(fn (ToolRecord $record) => $record->input, ToolMemories::records($this->scene->company)))->toEqual([['from' => '2026-11-09', 'to' => '2026-11-10']]);
});

/**
 * Druhý tah vypíše příští týden a spadne před krokem s výsledkem; vrátí model padlého tahu. Paměť má z prvního tahu
 * výpis tohoto týdne a z druhého výpis příštího (zápis je před krokem s výsledkem).
 */
function crashedSecondListing(Appointments $scene, TestCase $test): FakeModel
{
    ToolMemories::say($scene, 'Co mám?', ToolMemories::listing());
    TimeTravel::to($test, '2026-11-09 10:04');
    $crashed = FakeModel::swap([ToolMemories::listing('2026-11-16', '2026-11-22')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'A příští týden?']);
    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();

    return $crashed;
}

it('obnova prompt neskládá znovu: záznam dřívějšího tahu přidaný po pádu v obnoveném tahu není', function () {
    $crashed = crashedSecondListing($this->scene, $this);
    $before = array_map(fn (ToolRecord $record) => $record->id, ToolMemories::records($this->scene->company));
    // Tah založený před začátkem padlého tahu: nově složený prompt by jeho záznam přehrál.
    TimeTravel::to($this, '2026-11-09 10:02');
    ToolMemories::earlierTurn($this->scene, AssistantMode::Tradesman, 'message', null, 'get_person_contact', 'PO-PADU');

    TimeTravel::to($this, '2026-11-09 10:06');
    $restored = FakeModel::swap([Reply::withText('Hotovo.')]);
    TradesmanTurns::run($this->scene);

    $listings = array_filter(ToolMemories::records($this->scene->company), fn (ToolRecord $record) => $record->tool_name === ListCalendarEntriesTool::NAME);
    $turns = Turns::all($this->scene->company);

    $after = array_values(array_map(fn (ToolRecord $record) => $record->id, $listings));
    $presented = ContextAnnotations::from($crashed->prompts()[0]);
    expect($before)->toHaveCount(2)
        ->and($after)->toHaveCount(2)
        ->and($after[0])->toBe($before[0])
        ->and($after[1])->not->toBe($before[1])
        ->and($presented?->toolMemory[0]->id)->toBe($before[0])
        ->and(ContextAnnotations::from($restored->prompts()[0]))->toEqual($presented)
        ->and(end($turns)->state)->toBe('done')
        ->and(ToolMemories::replayed($crashed))->toBeTrue()
        ->and(ToolMemories::system($restored))->toBe(ToolMemories::system($crashed))
        ->and(ToolMemories::system($restored))->not->toContain('PO-PADU');
});

it('obnovený tah s jiným výsledkem téhož volání přepíše řádek: jeden záznam s novým textem', function () {
    crashedSecondListing($this->scene, $this);
    $added = (string) Str::uuid7();
    $this->scene->calendarRow('busy_times', ['id' => $added, 'source' => 'said', 'during' => '[2026-11-17 09:00+01,2026-11-17 10:00+01)']);
    Turns::drainEvents();

    FakeModel::swap([Reply::withText('Hotovo.')]);
    TradesmanTurns::run($this->scene);
    $records = ToolMemories::records($this->scene->company);

    expect($records)->toHaveCount(2)
        ->and($records[1]->input)->toEqual(['from' => '2026-11-16', 'to' => '2026-11-22'])
        ->and($records[1]->result)->toContain($added);
});

it('selhání zápisu paměti tah nezastaví: tah doběhne, chyba se nahlásí, záznam není', function () {
    Exceptions::fake();
    Turns::breakInserts('assistant_tool_records');

    $model = ToolMemories::say($this->scene, 'Co mám?', ToolMemories::listing());

    expect(Turns::all($this->scene->company)[0]->state)->toBe('done')
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ToolMemories::records($this->scene->company))->toBe([]);
    Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getMessage(), 'assistant_tool_records'));
});
