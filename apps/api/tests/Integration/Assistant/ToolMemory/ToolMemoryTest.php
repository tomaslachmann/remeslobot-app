<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\ToolMemory\ToolMemoryPolicy;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Paměť nástrojů v rozhovoru řemeslníka (#1660, rodič #1492). Odvozený fake: odpověď druhého tahu je funkce, která id
 * vyčte z bloku paměti v promptu ({@see remembered()}). Když paměť id nedodá, není odkud ho vzít a test spadne.
 * „Teď“ je pondělí 9. 11. 2026 10:00 v pásmu firmy, druhá zpráva přijde v 10:04.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();

    // Řemeslník napíše `$said` a v tahu model odpoví `$replies`, nakonec textem; vrátí model tahu.
    $this->say = function (string $said, Reply|Closure ...$replies): FakeModel {
        $model = TradesmanTurns::ask($this->scene, $said, [...$replies, Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        return $model;
    };
    $this->records = fn (): array => CompanyContext::run($this->scene->company->id, fn () => ToolRecord::query()
        ->orderBy('created_at')->orderBy('reply_seq')->orderBy('tool_index')->orderBy('id')->get()->all());
    $this->system = fn (FakeModel $model): string => $model->prompts()[0]->system;
});

afterEach(fn () => Turns::repairInserts());

/**
 * Vstup a text výsledku posledního volání `$tool` z bloku paměti v systému promptu. Bez bloku nebo bez volání test spadne.
 *
 * @return array{input: array<string, mixed>, result: string}
 */
function remembered(Prompt $prompt, string $tool): array
{
    $at = strpos($prompt->system, ToolMemoryBlock::HEADER);
    expect($at)->not->toBeFalse('V promptu není paměť nástrojů.');
    preg_match_all('~^\[[^\]\n]+\] '.preg_quote($tool, '~').'(?: (\{.*\}))?\n→ (.*)$~mu', substr($prompt->system, (int) $at), $found, PREG_SET_ORDER);
    expect($found)->not->toBe([], "V paměti není volání {$tool}.");
    $last = end($found);

    return ['input' => json_decode($last[1] === '' ? '{}' : $last[1], true, flags: JSON_THROW_ON_ERROR), 'result' => $last[2]];
}

/** Záznam paměti bez databáze pro skládání bloku. */
function toolRecord(string $tool, string $result, array $input = [], bool $error = false, string $replay = ToolRecord::REPLAY_FULL): ToolRecord
{
    return new ToolRecord(['tool_name' => $tool, 'input' => $input, 'result' => $result, 'is_error' => $error, 'replay' => $replay, 'created_at' => CarbonImmutable::parse('2026-11-09 09:00:00+00:00')]);
}

it('výpis kalendáře, pak „ten čtvrteční odpolední zruš“: zruší se záznam s id z paměti bez nového výpisu', function () {
    $morning = (string) Str::uuid7();
    $afternoon = (string) Str::uuid7();
    $this->scene->calendarRow('busy_times', ['id' => $morning, 'source' => 'said', 'during' => '[2026-11-12 09:00+01,2026-11-12 10:30+01)']);
    $this->scene->calendarRow('busy_times', ['id' => $afternoon, 'source' => 'said', 'during' => '[2026-11-12 14:00+01,2026-11-12 15:30+01)']);
    Turns::drainEvents();
    ($this->say)('Co mám zapsané tenhle týden?', Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => '2026-11-09', 'to' => '2026-11-15']));

    TimeTravel::to($this, '2026-11-09 10:04');
    $model = ($this->say)('To čtvrteční odpolední zruš.', function (Prompt $prompt): Reply {
        $entries = json_decode(remembered($prompt, ListCalendarEntriesTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['entries'];
        $thursday = array_values(array_filter($entries, fn (array $entry) => $entry['starts_at'] === '2026-11-12T14:00:00+01:00'));

        return Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $thursday[0]['id'] ?? 'nevim']);
    });

    expect(CompanyContext::run($this->scene->company->id, fn () => DB::table('busy_times')->pluck('id')->all()))->toBe([$morning])
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(array_map(fn (ToolRecord $record) => $record->tool_name, ($this->records)()))->toBe([ListCalendarEntriesTool::NAME, CancelCalendarEntryTool::NAME]);
});

it('výpis plateb je chyba s daty: uloží se, v bloku má (chyba) a „ta pětistovka“ vezme payment_id i job_id z paměti', function () {
    $job = DocumentDrafts::job($this->scene->company);
    $pay = function (int $payable, int $amount) use ($job): string {
        $document = DocumentDrafts::create($this->scene->company, job: $job);
        expect(CompanyActions::run($this->scene->company, new IssueDocumentContent($document, lumpSum: $payable))->ok())->toBeTrue()
            ->and(CompanyActions::run($this->scene->company, new RecordManualPayment($document, $amount), actor: Actor::tradesman($this->scene->company->id, $this->scene->workerId))->ok())->toBeTrue();

        return CompanyContext::run($this->scene->company->id, fn () => (string) DB::table('payment_allocations')->where('document_id', $document)->value('payment_id'));
    };
    $small = $pay(900000, 50000);
    $pay(400000, 120000);
    Turns::drainEvents();
    ($this->say)('Stornuj platbu, jednu jsem zapsal omylem.', Reply::withToolCall(ReversePaymentTool::NAME, ['job_id' => $job, 'document_number' => null, 'payment_id' => null]));

    TimeTravel::to($this, '2026-11-09 10:04');
    $model = ($this->say)('Tu pětistovku.', function (Prompt $prompt): Reply {
        $listed = remembered($prompt, ReversePaymentTool::NAME);
        preg_match('~^'.preg_quote(ToolMemoryBlock::ERROR, '~').'.*?([0-9a-f-]{36}): 500 Kč~u', $listed['result'], $payment);

        return Reply::withToolCall(ReversePaymentTool::NAME, ['job_id' => $listed['input']['job_id'], 'document_number' => null, 'payment_id' => $payment[1] ?? 'nevim']);
    });
    $card = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [ReversePaymentTool::NAME])->value('payload'));

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(json_decode((string) $card, true)['command']['input']['payment_id'] ?? null)->toBe($small)
        ->and(($this->records)()[0]->is_error)->toBeTrue();
});

it('dvě kandidátky, pak „Jana“: get_person_contact s person_id z paměti', function () {
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    People::create($this->scene->company, 'Eva Nováková', '+420777555333');
    ($this->say)('Jaký má telefon Nováková?', Reply::withToolCall(PersonContactTool::NAME, ['name' => 'Nováková']));

    TimeTravel::to($this, '2026-11-09 10:04');
    $model = ($this->say)('Jana.', function (Prompt $prompt): Reply {
        $candidates = json_decode(remembered($prompt, PersonContactTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['candidates'];
        $jana = array_values(array_filter($candidates, fn (array $candidate) => $candidate['name'] === 'Jana Nováková'));

        return Reply::withToolCall(PersonContactTool::NAME, ['name' => 'Nováková', 'person_id' => $jana[0]['person_id'] ?? 'nevim']);
    });
    $body = json_decode(explode("\n\n", ReplyTurns::results($model)[0][0])[0], true, flags: JSON_THROW_ON_ERROR)['body'];

    expect($body['name'])->toBe('Jana Nováková')
        ->and($body['identifiers'])->toBe([['type' => 'phone', 'value' => '+420 777 555 444']]);
});

it('ukládá se čistý text výsledku a vstup; blok je ve vrstvě 5 hned za subjektem, ne ve stabilním prefixu', function () {
    $first = ($this->say)('Co mám tenhle týden?', Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => '2026-11-09', 'to' => '2026-11-15']));
    $record = ($this->records)()[0];

    TimeTravel::to($this, '2026-11-09 10:04');
    $second = ($this->say)('Díky.');
    $prompt = $second->prompts()[0];

    expect($record->result)->toBe(ReplyTurns::results($first)[0][0])
        ->and($record->input)->toEqual(['from' => '2026-11-09', 'to' => '2026-11-15'])
        ->and([$record->mode, $record->scope_person_id, $record->replay, $record->is_error])->toBe(['tradesman', null, 'full', false])
        ->and($prompt->system)->toContain(ToolMemoryBlock::HEADER."\n[pondělí 9. 11. v 10:00] list_calendar_entries {\"to\":\"2026-11-15\",\"from\":\"2026-11-09\"}\n→ ".$record->result)
        ->and(implode("\n", array_map(fn ($segment) => $segment->text, $prompt->stablePrefix)))->not->toContain(ToolMemoryBlock::HEADER)
        ->and(($this->system)($first))->not->toContain(ToolMemoryBlock::HEADER);
});

it('odmítnutí brány se neukládá, provedené volání vedle něj ano', function () {
    ($this->say)('Co mám?', Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => "2026-11-09\u{0}", 'to' => '2026-11-15']), Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => '2026-11-09', 'to' => '2026-11-10']));

    expect(array_map(fn (ToolRecord $record) => $record->input, ($this->records)()))->toEqual([['from' => '2026-11-09', 'to' => '2026-11-10']]);
});

it('obnovený tah zápis nezdvojí: jeden řádek v tabulce a obnova prompt neskládá znovu', function () {
    ($this->say)('Co mám?', Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => '2026-11-09', 'to' => '2026-11-15']));
    TimeTravel::to($this, '2026-11-09 10:04');
    $first = FakeModel::swap([Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => '2026-11-16', 'to' => '2026-11-22'])]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'A příští týden?']);
    expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
    $before = array_map(fn (ToolRecord $record) => $record->id, ($this->records)());

    Turns::repairInserts();
    $restored = FakeModel::swap([Reply::withText('Hotovo.')]);
    TradesmanTurns::run($this->scene);

    expect($before)->toHaveCount(2)
        ->and(array_map(fn (ToolRecord $record) => $record->id, ($this->records)()))->toBe($before)
        ->and(Turns::all($this->scene->company)[1]->state)->toBe('done')
        ->and(($this->system)($first))->toContain(ToolMemoryBlock::HEADER)
        ->and(($this->system)($restored))->toBe(($this->system)($first));
});

it('přehrává se jen z posledních 6 tahů a nejvýš 72 hodin starý výsledek', function (int $between, string $later, bool $replayed) {
    ($this->say)('Co mám?', Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => '2026-11-09', 'to' => '2026-11-15']));
    for ($i = 1; $i <= $between; $i++) {
        TimeTravel::to($this, sprintf('2026-11-09 11:%02d', $i));
        ($this->say)("Zpráva {$i}.");
    }

    TimeTravel::to($this, $later);
    $model = ($this->say)('A teď?');

    expect(str_contains(($this->system)($model), ToolMemoryBlock::HEADER))->toBe($replayed);
})->with([
    'výpis je šestý tah zpět' => [5, '2026-11-09 12:00', true],
    'výpis je sedmý tah zpět' => [6, '2026-11-09 12:00', false],
    'po 72 hodinách' => [0, '2026-11-12 10:00', true],
    'po 72 hodinách a minutě' => [0, '2026-11-12 10:01', false],
]);

it('tah režimu bez zásady paměti nic nezapíše a blok nedostane (zákazník do #1662, Hlídač, hledání v šuplíku)', function () {
    Rooms::sms($this->scene->company, '777123456', 'Máte příští týden čas?');
    $room = (string) CompanyContext::run($this->scene->company->id, fn () => Room::query()->where('person_id', $this->scene->customerId)->value('id'));
    $ask = fn (): FakeModel => FakeModel::swap([
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-13'], id: 'call_slots'),
        Reply::withText('Předám to.'),
        ReplyTurns::forcedFails(),
    ]);
    $first = $ask();
    Turns::run($this->scene->company, $room);
    TimeTravel::to($this, '2026-11-09 10:04');
    Rooms::sms($this->scene->company, '777123456', 'A ve středu?');
    $second = $ask();
    Turns::run($this->scene->company, $room);

    expect(ReplyTurns::results($first))->not->toBe([])
        ->and(($this->records)())->toBe([])
        ->and(($this->system)($second))->not->toContain(ToolMemoryBlock::HEADER);
});

it('cizí firma paměť nevidí (RLS)', function () {
    ($this->say)('Co mám?', Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => '2026-11-09', 'to' => '2026-11-15']));
    $other = Appointments::scene(phone: '602999888');

    expect(($this->records)())->toHaveCount(1)
        ->and(CompanyContext::run($other->company->id, fn () => ToolRecord::query()->count()))->toBe(0);
});

it('blok plní od nejnovějšího, výsledek nad strop a přes rozpočet nahradí značka, ne uříznutý JSON; blok strop nepřekročí', function () {
    $policy = new ToolMemoryPolicy(turns: 6, maxAgeHours: 72, totalChars: 8000, resultChars: 3000);
    $records = [
        toolRecord('old_a', '{"a":"'.str_repeat('a', 2500).'"}'),
        toolRecord('old_b', '{"b":"'.str_repeat('b', 2500).'"}'),
        toolRecord('huge', '{"h":"'.str_repeat('h', 3001).'"}', ['q' => 1]),
        toolRecord('new_c', '{"c":"'.str_repeat('c', 2500).'"}'),
        toolRecord('new_d', '{"d":"'.str_repeat('d', 2500).'"}'),
    ];

    $block = (string) ToolMemoryBlock::of($records, $policy, Timezone::fromName('Europe/Prague'));

    expect(mb_strlen($block))->toBeLessThanOrEqual(8000)
        ->and($block)->toStartWith(ToolMemoryBlock::HEADER."\n[pondělí 9. 11. v 10:00] old_a {}\n→ ".ToolMemoryBlock::MARKER."\n")
        ->and($block)->toContain("] huge {\"q\":1}\n→ ".ToolMemoryBlock::MARKER)
        ->and($block)->toContain(str_repeat('b', 2500))
        ->and($block)->toContain(str_repeat('c', 2500))
        ->and($block)->toContain(str_repeat('d', 2500))
        ->and($block)->not->toContain(str_repeat('h', 100))
        ->and(substr_count($block, ToolMemoryBlock::MARKER))->toBe(2);
});

it('značek je nejvýš 10 (starší zmizí), dlouhý vstup jen jménem nástroje, chyba s předponou, input_only jako značka', function () {
    $policy = new ToolMemoryPolicy(turns: 6, maxAgeHours: 72, totalChars: 8000, resultChars: 3000);
    $big = array_map(fn (int $i) => toolRecord("big_{$i}", str_repeat('x', 3001)), range(1, 12));
    $records = [...$big, toolRecord('long_input', '{}', ['q' => str_repeat('q', 500)]), toolRecord('failed', 'Nejde to.', error: true), toolRecord('sum', '{"total":1}', replay: ToolRecord::REPLAY_INPUT_ONLY)];

    $block = (string) ToolMemoryBlock::of($records, $policy, Timezone::fromName('Europe/Prague'));

    expect(substr_count($block, ToolMemoryBlock::MARKER))->toBe(10)
        ->and($block)->not->toContain('] big_1 {}')->not->toContain('] big_2 {}')->not->toContain('] big_3 {}')
        ->and($block)->toContain('] big_4 {}')->toContain('] big_12 {}')
        ->and($block)->toContain("] long_input\n→ {}")
        ->and($block)->toContain("] failed {}\n→ (chyba) Nejde to.")
        ->and($block)->toContain("] sum {}\n→ ".ToolMemoryBlock::MARKER)
        ->and($block)->not->toContain('"total"')
        ->and(ToolMemoryBlock::of([], $policy, Timezone::fromName('Europe/Prague')))->toBeNull();
});
