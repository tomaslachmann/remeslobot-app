<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Internal\TurnRounds;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * `ask_tradesman(question, options)` (#345, návrh §1.4): z volání v tahu vznikne otázka větou
 * parťáka k subjektu tahu. Subjekt dává tah, ne argument modelu; neplatný nebo příliš velký vstup
 * se nepoloží. Otázka z nástroje nahrazuje předání (#345 S3), jen když to říká modul jejího obsahu
 * (Q2) a modul zálohy; víc různých otázek v jednom tahu je záměr (Q1). Obnovený tah otázku nezdvojí.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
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

/**
 * Tah zákazníka z SMS, ve kterém model zavolá `ask_tradesman` se vstupem `$input` a skončí textem; vynucená
 * odpověď (#1070) je `$forced`, výchozí mimo schéma, takže tah skončí zálohou.
 */
function askTurn(Company $company, array $input, ?Closure $forced = null): array
{
    $room = (string) Rooms::sms($company, '+420777123456', 'Můžete ve čtvrtek?')->roomId;
    $model = FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, $input, id: 'call_ask'), Reply::withText('Zeptám se řemeslníka a ozvu se.'), ...($forced === null ? [ReplyTurns::forcedFails()] : [$forced, ReplyTurns::checkPasses()])]);
    Turns::run($company, $room);

    return [$room, $model];
}

it('otázka z tahu zákazníka čeká na řemeslníka s možnostmi, tahem, voláním a verzí agenta', function () {
    $a = Companies::create('Hájek instalatérství');

    [$room, $model] = askTurn($a, ['topic_kind' => 'other', 'question' => 'Můžu zákazníkovi nabídnout čtvrtek odpoledne?', 'options' => ['Ano', 'Ne, až pátek']]);
    $turn = Turns::all($a)[0];

    expect(askedQuestions($a))->toBe([[
        'payload' => ['kind' => 'text', 'text' => 'Můžu zákazníkovi nabídnout čtvrtek odpoledne?', 'options' => ['Ano', 'Ne, až pátek'], 'topic_kind' => 'other'],
        'subject' => RoomSubject::NAME.":{$room}",
        'turn_id' => $turn->id,
        'tool_call_id' => 'call_ask',
        'agent_version' => $turn->agent_version,
    ]])
        ->and($model->prompts()[1]->messages[2])->toEqual(Message::toolResults(new ToolResult('call_ask', AskTradesmanTool::ASKED)))
        // Instruktivní výsledek (návrh §1.3): model nesmí slíbit, co závisí na odpovědi.
        ->and(AskTradesmanTool::ASKED)->toBe('Otázka čeká na řemeslníka. Odpověď zatím nemáš; nic, co na ní závisí, neslibuj. Jestli od řemeslníka potřebuješ ještě jiné rozhodnutí, polož další otázku hned.')
        ->and(Turns::steps($a))->toContain('gate_decision:execute');
});

it('otázka bez možností i s prázdným seznamem možností je otázka bez možností', function (array $input) {
    $a = Companies::create('Hájek instalatérství');

    askTurn($a, $input);

    expect(array_column(askedQuestions($a), 'payload'))->toBe([['kind' => 'text', 'text' => 'Kdy máte volno?', 'topic_kind' => 'other']]);
})->with([
    'bez možností' => [['topic_kind' => 'other', 'question' => 'Kdy máte volno?']],
    'prázdné možnosti' => [['topic_kind' => 'other', 'question' => 'Kdy máte volno?', 'options' => []]],
]);

it('subjekt otázky dává tah, ne argument modelu', function () {
    $a = Companies::create('Hájek instalatérství');
    $other = (string) Rooms::sms($a, '+420777999888', 'Jiný zákazník.')->roomId;
    BlindFake::knows($other, 'test posílá cizí místnost v argumentu schválně: subjekt otázky má dát tah, argument modelu se ignoruje');

    [$room] = askTurn($a, ['topic_kind' => 'other', 'question' => 'Kdy máte volno?', 'room_id' => $other, 'subject_id' => $other]);

    expect(array_column(askedQuestions($a), 'subject'))->toBe([RoomSubject::NAME.":{$room}"]);
});

it('otázka bez textu otázky se nepoloží a model dostane chybu vstupu', function () {
    $a = Companies::create('Hájek instalatérství');

    [, $model] = askTurn($a, ['options' => ['Ano', 'Ne']]);

    expect(askedQuestions($a))->toBe([])
        ->and($model->prompts()[1]->messages[2]->content[0]->isError)->toBeTrue();
});

it('otázka, kterou návrh odmítne, se nepoloží a model dostane důvod', function () {
    $a = Companies::create('Hájek instalatérství');

    [, $model] = askTurn($a, ['topic_kind' => 'other', 'question' => 'Kdy?', 'options' => ['Ano', 'Ano']]);

    expect(askedQuestions($a))->toBe([])
        ->and(json_encode($model->prompts()[1]->messages[2], JSON_UNESCAPED_UNICODE))->toContain('Otázku nešlo položit: Pole options se opakuje.');
});

// Meze jsou připnuté čísly, ne konstantami (review #379 L1): změna meze je vědomá změna testu.
it('otázka a možnosti na mezi schématu se položí: 500 znaků, 6 možností po 80 znacích', function () {
    $a = Companies::create('Hájek instalatérství');
    // Možnost s mezerami: dlouhý řetězec číslic bez mezer by slepý fake bral za id.
    $options = array_map(fn (int $i) => $i.$i.str_repeat(" {$i}", 39), range(1, 6));

    askTurn($a, ['topic_kind' => 'other', 'question' => str_repeat('ř', 500), 'options' => $options]);

    expect(askedQuestions($a))->toHaveCount(1)
        ->and(askedQuestions($a)[0]['payload']['options'])->toBe($options);
});

it('příliš dlouhá otázka, moc možností nebo dlouhá možnost se nepoloží a model dostane porušení schématu', function (array $input, string $path) {
    $a = Companies::create('Hájek instalatérství');

    [, $model] = askTurn($a, $input);
    $result = $model->prompts()[1]->messages[2]->content[0];

    expect(askedQuestions($a))->toBe([])
        ->and($result->isError)->toBeTrue()
        ->and($result->content)->toStartWith(ToolInputStep::INVALID_INPUT." {$path}: ");
})->with([
    'otázka nad 500 znaků' => [['topic_kind' => 'other', 'question' => str_repeat('ř', 501)], '/question'],
    'víc než 6 možností' => [['topic_kind' => 'other', 'question' => 'Kdy?', 'options' => array_map('strval', range(1, 7))], '/options'],
    'možnost nad 80 znaků' => [['topic_kind' => 'other', 'question' => 'Kdy?', 'options' => ['Ano', str_repeat('x', 81)]], '/options/1'],
]);

it('po ask_tradesman tah, který skončí textem, dostane vynucené volání a zákazník jeho odpověď, bez předání', function () {
    $a = Companies::create('Hájek instalatérství');
    // Odpověď pod klíčem volání hledá režim ve frontě odchozích zpráv; testovací záznamník klíč do místnosti nepíše.
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();

    [$room] = askTurn($a, ['topic_kind' => 'other', 'question' => 'Můžu zákazníkovi nabídnout čtvrtek?'], ReplyTurns::forced('Zeptám se řemeslníka a ozvu se vám.'));

    expect(questionKinds($a))->toBe(['text'])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith('Zeptám se řemeslníka a ozvu se vám.')
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('otázka z nástroje nahrazuje předání: když ani vynucené volání neodpoví, záloha předání otázku nepřidá, zákazník šablonu dostane', function () {
    $a = Companies::create('Hájek instalatérství');

    [$room] = askTurn($a, ['topic_kind' => 'other', 'question' => 'Můžu zákazníkovi nabídnout čtvrtek?']);

    expect(questionKinds($a))->toBe(['text'])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith('Tohle vám řekne řemeslník sám, napíšu mu to.')
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('tah, ve kterém otázka nevznikla, dostane předání jako dřív', function () {
    $a = Companies::create('Hájek instalatérství');

    askTurn($a, ['options' => ['Ano', 'Ne']]);

    expect(questionKinds($a))->toBe(['handoff']);
});

it('po ask_tradesman tah, který skončí jinou zálohou (pojistka kol), předání dostane', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Můžete ve čtvrtek?')->roomId;
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Můžu nabídnout čtvrtek?'], id: 'call_ask'),
        ...array_map(fn (int $i) => Reply::withToolCall('lookup', ['n' => $i], id: "call_{$i}"), range(1, TurnRounds::LIMIT - 1)),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($a, $room);
    [$turn] = Turns::all($a);

    $question = CompanyContext::run($a->id, fn () => DB::table('proposals')->where('type', 'question')->where('payload->kind', 'text')->value('id'));

    // Pojistka kol otázku za dostatečnou nemá: řemeslník se dozví i čekající nástroje a předání odkáže na čekající otázku (#1726).
    expect(questionKinds($a))->toEqualCanonicalizing(['text', 'handoff'])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'tool_limit', customerNotified: true, done: ['waiting_cards' => [$question]])]);
});

it('otázka z předchozího tahu nepotlačí předání dalšího tahu v téže místnosti', function () {
    $a = Companies::create('Hájek instalatérství');
    [$room] = askTurn($a, ['topic_kind' => 'other', 'question' => 'Můžu nabídnout čtvrtek?']);
    Rooms::sms($a, '+420777123456', 'A šlo by to i v pátek?');
    FakeModel::swap([Reply::withText('Zeptám se řemeslníka.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);
    [$first, $second] = Turns::all($a);

    expect(array_column(askedQuestions($a), 'turn_id'))->toBe([$first->id])
        ->and(array_column(Turns::handoffs($a), 'turn_id'))->toBe([$second->id]);
});

it('dvě různá ask_tradesman v jednom tahu zákazníka jsou dvě otázky, každá s vlastními možnostmi, a předání se vynechá', function () {
    // #345 Q1: nic se neodmítá ani neslučuje; proti spamu seskupení pushů (#245), ne číslo v kódu.
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Můžete ve čtvrtek? A odvezete starý kotel?')->roomId;
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Můžu nabídnout čtvrtek?', 'options' => ['Ano', 'Ne']], id: 'call_day'),
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Odvezeme starý kotel?', 'options' => ['Odvézt', 'Nechat']], id: 'call_boiler'),
        Reply::withText('Zeptám se řemeslníka na obojí a ozvu se.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($a, $room);

    expect(array_map(fn (array $q) => [$q['tool_call_id'], $q['payload']['options']], askedQuestions($a)))
        ->toEqualCanonicalizing([['call_day', ['Ano', 'Ne']], ['call_boiler', ['Odvézt', 'Nechat']]])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('poznámka od zákazníka (G3), jejíž obsah předání nenahrazuje, předání nevynechá; s ask_tradesman v témž tahu ano', function (array $tools, array $kinds) {
    // #345 Q2: rozhoduje modul obsahu (výchozí `false`), ne jádro podle druhu.
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Řekněte mu, ať zvoní dvakrát.')->roomId;
    $inputs = [NoteFromCustomerTool::NAME => ['text' => 'Zvonit dvakrát.', 'about_money' => false], AskTradesmanTool::NAME => ['topic_kind' => 'other', 'question' => 'Můžu nabídnout čtvrtek?']];
    FakeModel::swap([
        ...array_map(fn (string $tool, int $i) => Reply::withToolCall($tool, $inputs[$tool], id: "call_{$i}"), $tools, array_keys($tools)),
        Reply::withText('Napíšu mu to.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($a, $room);

    expect(questionKinds($a))->toEqualCanonicalizing($kinds);
})->with([
    'jen poznámka' => [[NoteFromCustomerTool::NAME], ['customer_note', 'handoff']],
    'poznámka a ask_tradesman' => [[NoteFromCustomerTool::NAME, AskTradesmanTool::NAME], ['customer_note', 'text']],
]);

it('obnovený tah otázku nezdvojí: pád po položení otázky a před výsledkem nástroje, nový běh, pořád jedna otázka', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Můžete ve čtvrtek?')->roomId;
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Můžu nabídnout čtvrtek?'], id: 'call_ask'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    expect(questionKinds($a))->toBe(['text'])
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute']);

    Turns::repairInserts();
    Turns::run($a, $room);

    expect(questionKinds($a))->toBe(['text'])
        ->and(Turns::steps($a))->toBe(['model_reply', 'gate_decision:execute', 'tool_result', 'model_reply', 'model_failure'])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});
