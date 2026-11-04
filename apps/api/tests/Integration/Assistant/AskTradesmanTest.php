<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\Contents\Text\TextContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\NoteQuestionTool;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * `ask_tradesman(question, options)` (#345, návrh §1.4): z volání v tahu vznikne otázka větou
 * parťáka k subjektu tahu. Subjekt dává tah, ne argument modelu; neplatný nebo příliš velký vstup
 * se nepoloží. Otázka z nástroje nahrazuje předání (#345 S3), jen když to říká modul jejího obsahu
 * (Q2) a modul zálohy; víc různých otázek v jednom tahu je záměr (Q1). Obnovený tah otázku nezdvojí.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->tag([NoteQuestionTool::class], AssistantServiceProvider::TOOLS);
    app()->forgetInstance(TurnTools::class);
});

afterEach(fn () => Turns::repairInserts());

/**
 * Všechny otázky řemeslníkovi (i předání) jako druh obsahu.
 *
 * @return list<string>
 */
function questionKinds(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'question')->orderBy('created_at')->pluck('payload')
        ->map(fn (string $payload) => json_decode($payload, true)['kind'])->all());
}

/**
 * Otázky větou parťáka (ne předání) s odkazy na tah a volání.
 *
 * @return list<array{payload: array<string, mixed>, subject: string, turn_id: string|null, tool_call_id: string|null, agent_version: string|null}>
 */
function askedQuestions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'question')->orderBy('created_at')->get()
        ->map(fn (object $p) => ['payload' => json_decode($p->payload, true), 'subject' => "{$p->subject_type}:{$p->subject_id}", 'turn_id' => $p->turn_id, 'tool_call_id' => $p->tool_call_id, 'agent_version' => $p->agent_version])
        ->filter(fn (array $row) => $row['payload']['kind'] === 'text')
        ->values()->all());
}

/** Tah zákazníka z SMS, ve kterém model zavolá `ask_tradesman` se vstupem `$input`. */
function askTurn(Company $company, array $input): array
{
    $room = (string) Rooms::sms($company, '+420777123456', 'Můžete ve čtvrtek?')->roomId;
    $model = FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, $input, id: 'call_ask'), Reply::withText('Zeptám se řemeslníka a ozvu se.')]);
    Turns::run($company, $room);

    return [$room, $model];
}

it('otázka z tahu zákazníka čeká na řemeslníka s možnostmi, tahem, voláním a verzí agenta', function () {
    $a = Firmy::vytvor('Hájek instalatérství');

    [$room, $model] = askTurn($a, ['question' => 'Můžu zákazníkovi nabídnout čtvrtek odpoledne?', 'options' => ['Ano', 'Ne, až pátek']]);
    $turn = Turns::all($a)[0];

    expect(askedQuestions($a))->toBe([[
        'payload' => ['kind' => 'text', 'text' => 'Můžu zákazníkovi nabídnout čtvrtek odpoledne?', 'options' => ['Ano', 'Ne, až pátek']],
        'subject' => RoomSubject::NAME.":{$room}",
        'turn_id' => $turn->id,
        'tool_call_id' => 'call_ask',
        'agent_version' => $turn->agent_version,
    ]])
        ->and($model->prompts()[1]->messages[2])->toEqual(Turns::toolResults(4, new ToolResult('call_ask', AskTradesmanTool::ASKED)))
        // Instruktivní výsledek (návrh §1.3): model nesmí slíbit, co závisí na odpovědi.
        ->and(AskTradesmanTool::ASKED)->toBe('Otázka čeká na řemeslníka. Odpověď zatím nemáš; nic, co na ní závisí, neslibuj. Jestli od řemeslníka potřebuješ ještě jiné rozhodnutí, polož další otázku hned.')
        ->and(Turns::steps($a))->toContain('gate_decision:execute');
});

it('otázka bez možností i s prázdným seznamem možností je otázka bez možností', function (array $input) {
    $a = Firmy::vytvor('Hájek instalatérství');

    askTurn($a, $input);

    expect(array_column(askedQuestions($a), 'payload'))->toBe([['kind' => 'text', 'text' => 'Kdy máte volno?']]);
})->with([
    'bez možností' => [['question' => 'Kdy máte volno?']],
    'prázdné možnosti' => [['question' => 'Kdy máte volno?', 'options' => []]],
]);

it('subjekt otázky dává tah, ne argument modelu', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $other = (string) Rooms::sms($a, '+420777999888', 'Jiný zákazník.')->roomId;

    [$room] = askTurn($a, ['question' => 'Kdy máte volno?', 'room_id' => $other, 'subject_id' => $other]);

    expect(array_column(askedQuestions($a), 'subject'))->toBe([RoomSubject::NAME.":{$room}"]);
});

it('otázka bez textu otázky se nepoloží a model dostane chybu vstupu', function () {
    $a = Firmy::vytvor('Hájek instalatérství');

    [, $model] = askTurn($a, ['options' => ['Ano', 'Ne']]);

    expect(askedQuestions($a))->toBe([])
        ->and($model->prompts()[1]->messages[2]->content[0]->isError)->toBeTrue();
});

it('otázka, kterou návrh odmítne, se nepoloží a model dostane důvod', function () {
    $a = Firmy::vytvor('Hájek instalatérství');

    [, $model] = askTurn($a, ['question' => 'Kdy?', 'options' => ['Ano', 'Ano']]);

    expect(askedQuestions($a))->toBe([])
        ->and(json_encode($model->prompts()[1]->messages[2], JSON_UNESCAPED_UNICODE))->toContain('Otázku nešlo položit: Pole options se opakuje.');
});

// Meze jsou připnuté čísly, ne konstantami (review #379 L1): změna meze je vědomá změna testu.
it('otázka a možnosti na mezi schématu se položí: 500 znaků, 6 možností po 80 znacích', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $options = array_map(fn (int $i) => str_repeat((string) $i, 80), range(1, 6));

    askTurn($a, ['question' => str_repeat('ř', 500), 'options' => $options]);

    expect(askedQuestions($a))->toHaveCount(1)
        ->and(askedQuestions($a)[0]['payload']['options'])->toBe($options);
});

it('příliš dlouhá otázka, moc možností nebo dlouhá možnost se nepoloží a model dostane porušení schématu', function (array $input, string $path) {
    $a = Firmy::vytvor('Hájek instalatérství');

    [, $model] = askTurn($a, $input);
    $result = $model->prompts()[1]->messages[2]->content[0];

    expect(askedQuestions($a))->toBe([])
        ->and($result->isError)->toBeTrue()
        ->and($result->content)->toStartWith(ToolInputStep::INVALID_INPUT." {$path}: ");
})->with([
    'otázka nad 500 znaků' => [['question' => str_repeat('ř', 501)], '/question'],
    'víc než 6 možností' => [['question' => 'Kdy?', 'options' => array_map('strval', range(1, 7))], '/options'],
    'možnost nad 80 znaků' => [['question' => 'Kdy?', 'options' => ['Ano', str_repeat('x', 81)]], '/options/1'],
]);

it('otázka z nástroje nahrazuje předání: po ask_tradesman záloha předání otázku nepřidá, zákazník šablonu dostane', function () {
    $a = Firmy::vytvor('Hájek instalatérství');

    [$room] = askTurn($a, ['question' => 'Můžu zákazníkovi nabídnout čtvrtek?']);

    // TODO(#214): s tvrzením `handoff` v `reply_customer` se předání vyřeší celé.
    expect(questionKinds($a))->toBe(['text'])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith('Tohle vám řekne řemeslník sám, napíšu mu to.')
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('tah, ve kterém otázka nevznikla, dostane předání jako dřív', function () {
    $a = Firmy::vytvor('Hájek instalatérství');

    askTurn($a, ['options' => ['Ano', 'Ne']]);

    expect(questionKinds($a))->toBe(['handoff']);
});

it('po ask_tradesman tah, který skončí jinou zálohou (strop volání), předání dostane', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Můžete ve čtvrtek?')->roomId;
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Můžu nabídnout čtvrtek?'], id: 'call_ask'),
        ...array_map(fn (int $i) => Reply::withToolCall('lookup', [], id: "call_{$i}"), range(1, 4)),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($a, $room);
    [$turn] = Turns::all($a);

    // Strop volání otázku za dostatečnou nemá: řemeslník se dozví i čekající nástroje.
    expect(questionKinds($a))->toEqualCanonicalizing(['text', 'handoff'])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'tool_limit', customerNotified: true)]);
});

it('otázka z předchozího tahu nepotlačí předání dalšího tahu v téže místnosti', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    [$room] = askTurn($a, ['question' => 'Můžu nabídnout čtvrtek?']);
    Rooms::sms($a, '+420777123456', 'A šlo by to i v pátek?');
    FakeModel::swap([Reply::withText('Zeptám se řemeslníka.')]);

    Turns::run($a, $room);
    [$first, $second] = Turns::all($a);

    expect(array_column(askedQuestions($a), 'turn_id'))->toBe([$first->id])
        ->and(array_column(Turns::handoffs($a), 'turn_id'))->toBe([$second->id]);
});

it('otázka k tahu bez volání nástroje (tak vzniká předání) předání nenahradí, ani když by ho její obsah nahradil', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Můžete ve čtvrtek?')->roomId;
    FakeModel::swap([Reply::withText('Zeptám se řemeslníka.')]);
    Turns::breakInserts('proposals');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    [$turn] = Turns::all($a);
    Proposals::send($a, new RaiseProposal(
        QuestionType::NAME, RoomSubject::NAME, $room, ['kind' => TextContent::NAME, 'text' => 'Kdy máte volno?'], (string) Str::uuid7(), turnId: $turn->id,
    ));
    Turns::run($a, $room);

    expect(questionKinds($a))->toEqualCanonicalizing(['text', 'handoff'])
        ->and(array_column(Turns::handoffs($a), 'turn_id'))->toBe([$turn->id]);
});

it('dvě různá ask_tradesman v jednom tahu zákazníka jsou dvě otázky, každá s vlastními možnostmi, a předání se vynechá', function () {
    // #345 Q1: nic se neodmítá ani neslučuje; proti spamu seskupení pushů (#245), ne číslo v kódu.
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Můžete ve čtvrtek? A odvezete starý kotel?')->roomId;
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Můžu nabídnout čtvrtek?', 'options' => ['Ano', 'Ne']], id: 'call_day'),
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Odvezeme starý kotel?', 'options' => ['Odvézt', 'Nechat']], id: 'call_boiler'),
        Reply::withText('Zeptám se řemeslníka na obojí a ozvu se.'),
    ]);

    Turns::run($a, $room);

    expect(array_map(fn (array $q) => [$q['tool_call_id'], $q['payload']['options']], askedQuestions($a)))
        ->toEqualCanonicalizing([['call_day', ['Ano', 'Ne']], ['call_boiler', ['Odvézt', 'Nechat']]])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('otázka z nástroje, jejíž obsah předání nenahrazuje (poznámka z G3), předání nevynechá; s ask_tradesman v témž tahu ano', function (array $tools, array $kinds) {
    // #345 Q2: rozhoduje modul obsahu (výchozí `false`), ne jádro podle druhu.
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Řekněte mu, ať zvoní dvakrát.')->roomId;
    $inputs = [NoteQuestionTool::NAME => ['text' => 'Zvonit dvakrát.'], AskTradesmanTool::NAME => ['question' => 'Můžu nabídnout čtvrtek?']];
    FakeModel::swap([
        ...array_map(fn (string $tool, int $i) => Reply::withToolCall($tool, $inputs[$tool], id: "call_{$i}"), $tools, array_keys($tools)),
        Reply::withText('Napíšu mu to.'),
    ]);

    Turns::run($a, $room);

    expect(questionKinds($a))->toEqualCanonicalizing($kinds);
})->with([
    'jen poznámka' => [[NoteQuestionTool::NAME], ['test_yes_no', 'handoff']],
    'poznámka a ask_tradesman' => [[NoteQuestionTool::NAME, AskTradesmanTool::NAME], ['test_yes_no', 'text']],
]);

it('obnovený tah otázku nezdvojí: pád po položení otázky a před výsledkem nástroje, nový běh, pořád jedna otázka', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Můžete ve čtvrtek?')->roomId;
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Můžu nabídnout čtvrtek?'], id: 'call_ask'), Reply::withText('Zeptám se.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(questionKinds($a))->toBe(['text'])
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute']);

    Turns::repairInserts();
    Turns::run($a, $room);

    expect(questionKinds($a))->toBe(['text'])
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'model_reply'])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});
