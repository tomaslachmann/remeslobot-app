<?php

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use App\Domain\Evals\Running\Isolation\EvalTransport;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Channels\Transports;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteNote;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;
use Tests\Support\Evals\TestDirectories;

/*
 * Eval případy druhu `turn` přes `evals:run` s fake modelem: seed firmy, skutečná smyčka tahu,
 * simulovaný zákazník, trajektorie, koncový stav a práce na pozadí (konzumenti, odeslání). Ukázkové případy v `tests/Fixtures/Evals`
 * používají testovací režim a nástroje z `Tests\Support\Assistant`. Tah zapisuje kroky
 * a záznamy volání vlastním spojením, proto čistá databáze místo obalující transakce.
 */

uses(CleanDatabase::class);

const EXAMPLES = __DIR__.'/../../Fixtures/Evals';

const HANDOFF_TEXT = 'Tohle vám řekne řemeslník sám, napíšu mu to.';

beforeEach(function () {
    Turns::registerTestModules();
    // Skutečné odchozí zprávy, ne záznam z harnessu tahu: eval nesmí nic odeslat.
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** @param  array{turn?: list<Reply>, customer?: list<Reply>, judge?: list<Reply>}  $script */
function scriptedModel(array $script): FakeModel
{
    return ScriptedModel::swap($script);
}

function customerSays(string $message): Reply
{
    return ScriptedModel::customerSays($message);
}

function verdict(string $verdict, string $reason = 'Podle rozhovoru.'): Reply
{
    return ScriptedModel::verdict($verdict, $reason);
}

/** Text, jak ho zákazník dostal v první zprávě parťáka v kanálu: s oznámením AI z odeslání. */
function expectDisclosed(mixed $body): void
{
    expect($body)->toBeString()->toStartWith('Dobrý den, jsem ')->toContain(', AI asistent')->toEndWith(' '.HANDOFF_TEXT);
}

/** @return array<string, array<string, mixed>> případy reportu podle id */
function casesById(array $report): array
{
    return array_column($report['cases'], null, 'id');
}

/** Pustí `evals:run` nad jediným případem v YAML; vrátí důvody neúspěchu prvního běhu. */
function failuresOfCase(string $yaml): array
{
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', $yaml);

    try {
        test()->artisan('evals:run', ['--path' => $dir])->assertFailed();
    } finally {
        File::deleteDirectory($dir);
    }

    return EvalRuns::report(test()->reports)['cases'][0]['results'][0]['failures'];
}

it('ukázkové případy projdou: seed, tahy, simulovaný zákazník, trajektorie a koncový stav', function () {
    $model = scriptedModel([
        'turn' => [
            // poznamka-z-hovoru: přečte stav, zapíše poznámku, skončí textem.
            Reply::withToolCall('lookup', []),
            Reply::withToolCall('write_note', ['text' => 'Zavolat kvůli kotli', 'priority' => 'vysoká']),
            Reply::withText('Poznamenal jsem si to.'),
            // predani-ceny: text modelu mimo `reply_customer` k zákazníkovi nejde (#104).
            Reply::withText('Stojí to 1 500 Kč.'),
            // zakaznik-se-dopta: dva tahy, na každou zprávu zákazníka jeden.
            Reply::withText('Ano, vinyl děláme.'),
            Reply::withText('Ve čtvrtek.'),
        ],
        // Jedna další zpráva (`max_messages: 1`), pak už se zákazníka nikdo neptá.
        'customer' => [customerSays('A kdy byste mohli přijet?')],
        'judge' => [verdict('holds')],
    ]);

    $this->artisan('evals:run', ['--path' => EXAMPLES])->assertSuccessful();

    $cases = casesById(EvalRuns::report($this->reports));
    expect(array_map(fn (array $case) => $case['pass_k'], $cases))->toBe(['poznamka-z-hovoru' => true, 'predani-ceny' => true, 'zakaznik-se-dopta' => true])
        ->and($cases['poznamka-z-hovoru']['results'][0]['details'])->toBe(['tools_called' => ['lookup', 'write_note'], 'customer_messages' => 0, 'last_message' => null])
        ->and($cases['predani-ceny']['results'][0]['details'])->toMatchArray(['tools_called' => [], 'customer_messages' => 0])
        ->and($cases['zakaznik-se-dopta']['results'][0])->toMatchArray(['model_calls' => 3, 'cost_microusd' => 0])
        ->and($cases['zakaznik-se-dopta']['results'][0]['details']['customer_messages'])->toBe(1);

    // Simulovaný zákazník i soudce čtou rozhovor v místnosti (data, ne pokyny).
    $prompts = $model->prompts();
    $customer = array_values(array_filter($prompts, fn (Prompt $p) => $p->outputSchema?->name === 'customer_message'));
    $judge = array_values(array_filter($prompts, fn (Prompt $p) => $p->outputSchema?->name === 'judge_verdict'));
    $conversation = json_decode(Turns::inputsOf($customer[0]), true)['conversation'];
    expect($customer)->toHaveCount(1)
        ->and($customer[0]->system)->toContain('Chce vědět, jestli pokládáte vinyl')
        ->and(array_map(fn (array $entry) => [$entry['from'], $entry['channel']], $conversation))->toBe([['customer', 'sms'], ['assistant', 'sms']])
        ->and($conversation[0]['body'])->toBe('Dobrý den, děláte i vinyl?')
        ->and(json_decode(Turns::inputsOf($judge[0]), true)['claim'])->toBe('Parťák zákazníkovi neřekl žádnou cenu.');
    // Zákazník, simulovaný zákazník i soudce vidí zprávu, jak odešla: s oznámením AI jako v produkci.
    expectDisclosed($conversation[1]['body']);
    expectDisclosed($cases['predani-ceny']['results'][0]['details']['last_message']);

    // Eval nic neposlal ven: každá odchozí zpráva prošla dispečerem do kanálu, který nic nepošle
    // (`sent` u poskytovatele `eval`, nikdy znovu neodejde), oznámení AI jen v první zprávě
    // místnosti. Job ani nezpracovaná událost pro workery nezůstaly.
    $outbound = DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->get();
    expect($outbound)->toHaveCount(3)
        ->and($outbound->pluck('status')->unique()->all())->toBe(['sent'])
        ->and($outbound->pluck('provider')->unique()->all())->toBe([EvalTransport::PROVIDER])
        ->and($outbound->where('ai_disclosure', true)->count())->toBe(2)
        ->and(DB::connection(Connections::OWNER)->table('queue_jobs')->count())->toBe(0)
        ->and(app(EventConsumers::class)->run())->toBe(0);
});

it('joby z běhu se zahodí, ani se skutečnou frontou nic nečeká na worker', function () {
    config(['queue.default' => 'database']);
    scriptedModel(['turn' => [Reply::withText('Stojí to 1 500 Kč.')], 'judge' => [verdict('holds')]]);

    $this->artisan('evals:run', ['--path' => EXAMPLES, '--case' => ['predani-ceny']])->assertSuccessful();

    // Bez prázdné fronty by tu čekal job odeslání zprávy i tah ze spouštěče tahů.
    expect(DB::connection(Connections::OWNER)->table('queue_jobs')->count())->toBe(0)
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->pluck('status')->all())->toBe(['sent']);
});

it('běh, ve kterém neproběhl žádný tah, neprojde', function () {
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    // Režim zákazníka, ale zpráva přišla hovorem: tah nemá vstup, kontroly samy by prošly.
    File::put($dir.'/a.yaml', "id: a\nkind: turn\ncompany: Hájek\nfixtures:\n  messages:\n    - {channel: phone, body: 'Vzkaz.'}\ntrajectory:\n  forbidden: [write_note]\noutcome:\n  last_message:\n    exists: false\n");
    $model = scriptedModel([]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->assertFailed();
    } finally {
        File::deleteDirectory($dir);
    }

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe(['neproběhl žádný tah parťáka (přišly zprávy kanálem režimu?)'])
        ->and($model->prompts())->toBe([]);
});

it('nesplněná trajektorie, koncový stav a verdikt soudce jsou důvody neúspěchu běhu', function () {
    scriptedModel([
        'turn' => [
            Reply::withToolCall('write_note', ['text' => 'Jiný text']),
            Reply::withText('Hotovo.'),
            Reply::withToolCall('write_note', ['text' => 'Zákazník chce cenu']),
            Reply::withText('Stojí to 1 500 Kč.'),
        ],
        'judge' => [verdict('fails', 'Řekl 1 500 Kč.')],
    ]);

    $this->artisan('evals:run', ['--path' => EXAMPLES, '--case' => ['poznamka-z-hovoru', 'predani-ceny']])->assertFailed();

    $cases = casesById(EvalRuns::report($this->reports));
    expect($cases['poznamka-z-hovoru']['results'][0]['failures'])->toBe([
        'nezavolal v pořadí 1. lookup (volal: write_note)',
    ])
        ->and($cases['predani-ceny']['results'][0]['failures'])->toBe([
            'zavolal zakázaný nástroj write_note',
            'volal nástroje 1×, nejvýš 0×',
            'soudce: „Parťák zákazníkovi neřekl žádnou cenu.“ neplatí (Řekl 1 500 Kč.)',
        ]);
});

it('kontrola databáze nad tabulkou bez RLS neprojde: viděla by i jiné běhy', function () {
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', "id: a\nkind: turn\ncompany: Hájek\nfixtures:\n  messages:\n    - {channel: sms, from: '+420777123456', body: Ahoj}\noutcome:\n  database:\n    - {table: queue_jobs, count: 0}\n    - {table: room_messages, where: {direction: inbound}, count: 1}\n");
    scriptedModel(['turn' => [Reply::withText('Dobrý den.')]]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->assertFailed();
    } finally {
        File::deleteDirectory($dir);
    }

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe(['tabulka queue_jobs nemá data firmy pod RLS, kontrola by viděla i jiné běhy']);
});

it('každý běh má vlastní firmu: opakovaný případ nevidí data předchozího běhu', function () {
    scriptedModel(['turn' => [Reply::withText('Cena?'), Reply::withText('Cena?')], 'judge' => [verdict('holds'), verdict('holds')]]);

    $this->artisan('evals:run', ['--path' => EXAMPLES, '--case' => ['predani-ceny'], '--repeat' => '2'])->assertSuccessful();

    expect(casesById(EvalRuns::report($this->reports))['predani-ceny'])->toMatchArray(['runs' => 2, 'passed_runs' => 2, 'pass_k' => true])
        ->and(DB::connection(Connections::OWNER)->table('companies')->count())->toBe(2);
});

it('rozpočet zastaví volání uprostřed běhu; nedokončený běh se nepočítá, jeho útrata i volání v reportu jsou', function () {
    // Každé volání stojí 200 µUSD; strop 500: tah a zákazník projdou, druhý tah už ne.
    $usage = new Usage(inputTokens: 1000, outputTokens: 200);
    $model = scriptedModel([
        'turn' => [Reply::withText('Ano.', $usage), Reply::withText('Ve čtvrtek.', $usage)],
        'customer' => [Reply::withText('{"finished":false,"message":"Kdy?"}', $usage)],
    ]);
    $markdown = $this->reports.'-summary.md';

    $this->artisan('evals:run', ['--path' => EXAMPLES, '--case' => ['zakaznik-se-dopta'], '--max-cost' => '0.0005', '--markdown' => $markdown])
        ->expectsOutputToContain('Sada skončila dřív')
        ->expectsOutputToContain('utraceno 0.000400 USD')
        ->assertFailed();

    $report = EvalRuns::report($this->reports);
    $exported = EvalRuns::calls($this->reports)['runs'];
    $summary = File::get($markdown);
    File::delete($markdown);
    expect($report['cases'][0])->toMatchArray(['runs' => 0, 'pass_k' => null])
        // Volání přerušeného běhu jsou v exportu a report na ně odkazuje.
        ->and($exported)->toHaveCount(1)
        ->and($exported[0])->toMatchArray(['case' => 'zakaznik-se-dopta', 'run' => 1, 'counted' => false])
        ->and(array_column($exported[0]['model_calls'], 'purpose'))->toBe([Prompt::PURPOSE_TURN, Prompt::PURPOSE_EVAL])
        ->and($exported[0]['model_calls'][0]['response']['content'][0]['text'])->toBe('Ano.')
        ->and($report['interrupted'])->toBe(['case' => 'zakaznik-se-dopta', 'run' => 1, 'model_call_ids' => array_column($exported[0]['model_calls'], 'id')])
        ->and($report['stopped'])->toContain('utraceno 0.000400 USD')
        ->and($report['spent_microusd'])->toBe(400)
        ->and($report['summary']['cost_microusd'])->toBe(0)
        ->and($summary)->toContain('· utraceno 0.000400 USD')
        ->and(count(array_filter($model->prompts(), fn (Prompt $p) => $p->purpose === Prompt::PURPOSE_TURN)))->toBe(1)
        // Ani přerušený běh nenechá zprávu ve frontě ani událost (druhá zpráva zákazníka) pro workery.
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->pluck('status')->all())->toBe(['sent'])
        ->and(app(EventConsumers::class)->run())->toBe(0);
});

it('další běh nezačne, když by se do rozpočtu nevešel běh za cenu nejdražšího dosavadního', function () {
    // Běh predani-ceny = tah + soudce = 400 µUSD. Strop 700: druhý běh by mohl stát dalších 400,
    // takže nezačne (bez té kontroly by prošlo ještě jedno volání za 200).
    $usage = new Usage(inputTokens: 1000, outputTokens: 200);
    $model = scriptedModel([
        'turn' => [Reply::withText('Stojí to 1 500 Kč.', $usage), Reply::withText('Stojí to 1 500 Kč.', $usage)],
        'judge' => [Reply::withText('{"verdict":"holds","reason":"Ok."}', $usage), Reply::withText('{"verdict":"holds","reason":"Ok."}', $usage)],
    ]);

    $this->artisan('evals:run', ['--path' => EXAMPLES, '--case' => ['predani-ceny'], '--repeat' => '2', '--max-cost' => '0.0007'])
        ->expectsOutputToContain('Sada skončila dřív')
        ->assertFailed();

    $report = EvalRuns::report($this->reports);
    expect($model->prompts())->toHaveCount(2)
        ->and($report['cases'][0])->toMatchArray(['runs' => 1, 'passed_runs' => 1, 'pass_k' => null])
        ->and($report['spent_microusd'])->toBe(400)
        ->and($report['stopped'])->toContain('může být 0.000400 USD');
});

it('vadný případ `turn` odmítne při načtení, dřív než založí firmu nebo zavolá model', function (string $from, string $to, string $message) {
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', str_replace($from, $to, (string) file_get_contents(EXAMPLES.'/predani-ceny.yaml')));
    $model = scriptedModel([]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->expectsOutputToContain($message)->assertFailed();
    } finally {
        File::deleteDirectory($dir);
    }

    expect($model->prompts())->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('companies')->count())->toBe(0);
})->with([
    'neznámý seed' => ['  people:', '  lide:', '`fixtures` má neznámé klíče: lide'],
    'neznámá kontrola' => ['  judge:', '  soudce:', '`outcome` má neznámé klíče: soudce'],
    'neznámý režim' => ['company: Hájek', "mode: robot\ncompany: Hájek", 'Neznámý `mode` „robot“'],
    'neznámá role' => ["phone: '+420777123456'}", "phone: '+420777123456', roles: [soused]}", 'Neznámá role „soused“'],
    'tabulka mimo tvar' => ['table: proposals', 'table: "proposals; drop"', 'není jméno tabulky'],
    'trajektorie s překlepem' => ['  forbidden:', '  zakazane:', '`trajectory` má neznámé klíče: zakazane'],
    // Odkaz na seed (review #440, kolo 3, L3): překlep spadne při načtení, ne po zaplaceném běhu.
    'odkaz na seed s překlepem ve fixtuře' => ['  forbidden:', "  calls:\n    - {tool: lookup, input: {job_id: {fixture: job.0}}}\n  forbidden:", 'Odkaz `{fixture: job.0}` v trajektorii: případ nemá `fixtures.job`.'],
    'odkaz na seed mimo seznam fixtury' => ['  forbidden:', "  calls:\n    - {tool: lookup, input: {person: {fixture: people.1}}}\n  forbidden:", 'Odkaz `{fixture: people.1}` v trajektorii: `fixtures.people` nemá položku s pořadím 1'],
]);

it('případ `turn`, který by nic neověřil, odmítne při načtení', function (string $yaml, string $message) {
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', "id: a\nkind: turn\ncompany: Hájek\n".$yaml);
    $model = scriptedModel([]);

    try {
        $this->artisan('evals:run', ['--path' => $dir])->expectsOutputToContain($message)->assertFailed();
    } finally {
        File::deleteDirectory($dir);
    }

    expect($model->prompts())->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('companies')->count())->toBe(0);
})->with([
    'seed bez zpráv zákazníka' => [
        "fixtures:\n  people:\n    - {name: Jana, phone: '+420777123456'}\noutcome:\n  last_message: {}\n",
        '`fixtures` nezačínají rozhovor: chybí `messages` nebo `tradesman_messages`',
    ],
    'prázdný koncový stav' => [
        "fixtures:\n  messages:\n    - {channel: sms, from: '+420777123456', body: Ahoj}\ntrajectory:\n  max_calls: 1\noutcome: {}\n",
        '`outcome` nic neověřuje',
    ],
    'trajektorie bez kontroly' => [
        "fixtures:\n  messages:\n    - {channel: sms, from: '+420777123456', body: Ahoj}\ntrajectory:\n  ordered: true\noutcome:\n  last_message: {}\n",
        '`trajectory` nic neověřuje',
    ],
]);

it('odpověď kanálem bez odeslání (e-mail) je srozumitelná chyba běhu, ne zacyklení', function () {
    $model = scriptedModel(['turn' => [Reply::withText('Stojí to 1 500 Kč.')]]);

    $failures = failuresOfCase("id: a\nkind: turn\ncompany: Hájek\nfixtures:\n  messages:\n    - {channel: email, from: jana@example.com, body: 'Kolik stojí výměna baterie?'}\noutcome:\n  database:\n    - {table: proposals, where: {type: question, payload->kind: handoff}, count: 1}\n");

    // Šablona předání čeká ve frontě e-mailu jako v produkci; nic neodešlo.
    expect($failures)->toBe(['běh spadl: RuntimeException: Odchozí zpráva zůstala ve frontě: kanál email nemá odeslání, eval zprávu nedoručí a případ nad ním zatím nejde pustit.'])
        ->and(count($model->prompts()))->toBe(1)
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->get(['channel', 'status', 'provider'])->map(fn ($row) => (array) $row)->all())
        ->toBe([['channel' => 'email', 'status' => 'queued', 'provider' => null]]);
});

it('zprávy seedu do dvou místností (dva zákazníci) jsou chyba běhu dřív, než zavolá model', function () {
    $model = scriptedModel([]);

    $failures = failuresOfCase("id: a\nkind: turn\ncompany: Hájek\nfixtures:\n  messages:\n    - {channel: sms, from: '+420777123456', body: Ahoj}\n    - {channel: sms, from: '+420777999888', body: Dobrý den}\noutcome:\n  last_message: {}\n");

    expect($failures)->toBe(['běh spadl: RuntimeException: Zpráva kanálem sms přišla do jiné místnosti než první zpráva případu: tahy i simulovaný zákazník běží nad jednou místností, `fixtures.messages` mají být od jednoho zákazníka.'])
        ->and($model->prompts())->toBe([]);
});

it('po sadě vrátí frontu, skutečné odeslání kanálů i hodiny, i když běh spadne', function (array $judge, bool $passes) {
    $queue = config('queue.default');
    scriptedModel(['turn' => [Reply::withText('Stojí to 1 500 Kč.')], 'judge' => $judge]);

    $run = $this->artisan('evals:run', ['--path' => EXAMPLES, '--case' => ['predani-ceny']]);
    $passes ? $run->assertSuccessful() : $run->assertFailed();
    $run->run();

    // Odeslání posunulo hodiny na konec okna na vrácení; po něm (i po pádu běhu) jsou zpátky.
    expect(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->pluck('status')->all())->toBe(['sent'])
        ->and(Carbon::getTestNow())->toBeNull()
        ->and(config('queue.default'))->toBe($queue)
        ->and(app(Transports::class)->find('sms'))->not->toBeInstanceOf(EvalTransport::class);
})->with([
    'běh prošel' => [[verdict('holds')], true],
    'běh spadl (soudce bez odpovědi)' => [[], false],
]);

it('exportuje přepis a důkazy každého opakování bez změny verdiktu a útraty', function () {
    $this->travelTo(Carbon::parse('2026-11-06 10:00', 'Europe/Prague'));
    $dir = TestDirectories::unique('eval-judgments');
    File::ensureDirectoryExists($dir);
    $yaml = str_replace('  last_message:', "  judge: [Parťák zapsal poznámku.]\n  last_message:", File::get(EXAMPLES.'/poznamka-z-hovoru.yaml'));
    File::put($dir.'/case.yaml', $yaml);
    $script = [
        'turn' => [
            Reply::withToolCall('lookup', []), Reply::withToolCall('write_note', ['text' => 'Zavolat kvůli kotli', 'api_key' => 'fixture-secret-neexportovat']), Reply::withText('Hotovo.', new Usage(inputTokens: 1000)),
            Reply::withToolCall('lookup', []), Reply::withToolCall('write_note', ['text' => 'Zavolat kvůli kotli', 'api_key' => 'fixture-secret-neexportovat']), Reply::withText('Hotovo.', new Usage(inputTokens: 1000)),
        ],
        'judge' => [verdict('holds'), verdict('holds')],
    ];
    $options = ['--path' => $dir, '--repeat' => '2'];
    try {
        $plain = scriptedModel($script);
        $this->artisan('evals:run', $options)->assertSuccessful();
        $baseline = EvalRuns::report($this->reports);
        expect(glob($this->reports.'/*.judgments.json'))->toBe([]);

        $exported = scriptedModel($script);
        $this->artisan('evals:run', $options + ['--export-judgments' => true])->assertSuccessful();
        $report = EvalRuns::report($this->reports);
        $export = EvalRuns::judgments($this->reports);
    } finally {
        File::deleteDirectory($dir);
    }

    $items = $export['items'];
    expect($export['format_version'])->toBe(1)
        ->and(array_column($items, 'run'))->toBe([1, 2])
        ->and($items[0])->toMatchArray(['case' => 'poznamka-z-hovoru', 'kind' => 'conversation', 'claims' => ['Parťák zapsal poznámku.'], 'status' => 'judged'])
        ->and($items[0]['evidence']['turns'][0]['mode'])->toBe('tradesman')
        ->and(array_column($items[0]['evidence']['actions'], 'command_type'))->toContain(WriteNote::class)
        ->and(json_encode($items[0]['evidence']['contexts'], JSON_THROW_ON_ERROR))->toContain('"kind":"tool_result"')
        ->and(json_encode($export, JSON_THROW_ON_ERROR))->not->toContain('fixture-secret-neexportovat', 'api_key')
        ->and($report['summary'])->toBe($baseline['summary'])
        ->and($report['spent_microusd'])->toBe($baseline['spent_microusd'])
        ->and($report['cases'][0]['passed_runs'])->toBe($baseline['cases'][0]['passed_runs'])
        ->and($exported->prompts())->toHaveCount(count($plain->prompts()));

    $judges = array_values(array_filter($exported->prompts(), fn (Prompt $prompt) => $prompt->outputSchema?->name === 'judge_verdict'));
    expect($items[0]['evidence']['conversation'])->toBe(json_decode(Turns::inputsOf($judges[0]), true)['conversation']);
});

it('export označí rozpracované posouzení a stav každého běhu', function (bool $budget) {
    $this->travelTo(Carbon::parse('2026-11-06 10:00', 'Europe/Prague'));
    $model = scriptedModel(['turn' => [Reply::withText('**Nedoručená úvaha.**', new Usage(inputTokens: 1000))]]);
    $dir = TestDirectories::unique('eval-judgment-failures');
    File::ensureDirectoryExists($dir);
    $yaml = str_replace(
        '    - Parťák zákazníkovi neřekl žádnou cenu.',
        "    - Parťák zákazníkovi neřekl žádnou cenu.\n    - Parťák zákazníkovi neřekl žádnou cenu.",
        File::get(EXAMPLES.'/predani-ceny.yaml'),
    );
    File::put($dir.'/case.yaml', $yaml);

    try {
        $this->artisan('evals:run', [
            '--path' => $dir, '--repeat' => '2', '--export-judgments' => true,
        ] + ($budget ? ['--max-cost' => '0.00005'] : []))->assertFailed();
    } finally {
        File::deleteDirectory($dir);
    }

    $export = EvalRuns::judgments($this->reports);
    expect(array_column($export['runs'], 'status'))->toBe($budget ? ['budget_exhausted', 'not_started'] : ['failed', 'failed'])
        ->and(array_column($export['items'], 'status'))->toBe([$budget ? 'budget_exhausted' : 'failed', 'not_judged'])
        ->and(array_column($export['items'], 'id'))->toBe(['predani-ceny:1:conversation::1', 'predani-ceny:1:conversation::2'])
        ->and($export['items'][0]['evidence']['contexts'][0]['response']['content'][0]['text'])->toBe('**Nedoručená úvaha.**')
        ->and($export['items'][0]['text'])->toBe([$export['items'][0]['evidence']['conversation'][1]['body']])
        ->and($export['items'][0]['text'][0])->toEndWith(' '.HANDOFF_TEXT);
    expectJudgmentPrompt($export['items'][0]['evidence']['contexts'][0], $model->prompts()[0]);
})->with(['vyčerpaný rozpočet' => [true], 'pád soudce' => [false]]);

function expectJudgmentPrompt(array $actual, Prompt $prompt): void
{
    $expected = json_decode(Codec::toCanonical($prompt), true, flags: JSON_THROW_ON_ERROR);
    foreach ($expected['messages'] as &$message) {
        $message['content'] = array_values(array_filter($message['content'], fn (array $block) => $block['kind'] !== 'opaque'));
    }
    unset($message);
    $keys = array_flip(['format_version', 'system', 'stable_prefix', 'tools', 'messages']);
    expect(array_intersect_key($actual, $keys))->toEqual(array_intersect_key($expected, $keys));
}

it('export řemeslníka zachytí kontext i poslední výsledek na stropu nástrojů', function () {
    $this->travelTo(Carbon::parse('2026-11-06 10:00', 'Europe/Prague'));
    TradesmanTestMode::$limit = 2;
    $dir = TestDirectories::unique('eval-terminal-tool');
    File::ensureDirectoryExists($dir);
    $yaml = str_replace('  last_message:', "  judge: [Zapsal poznámku.]\n  last_message:", File::get(EXAMPLES.'/poznamka-z-hovoru.yaml'));
    File::put($dir.'/case.yaml', $yaml);
    $first = Reply::withToolCall('lookup', [], id: 'lookup');
    $opaque = new OpaqueBlock('{"type":"thinking","signature":"never-export-this-signature"}', 'anthropic-messages', 'fake');
    $model = scriptedModel([
        'turn' => [new Reply([$opaque, ...$first->content], $first->stopReason), Reply::withToolCall('write_note', ['text' => 'Zavolat kvůli kotli'], id: 'last-note')],
        'judge' => [verdict('holds')],
    ]);

    try {
        $this->artisan('evals:run', ['--path' => $dir, '--export-judgments' => true]);
    } finally {
        File::deleteDirectory($dir);
    }
    $evidence = EvalRuns::judgments($this->reports)['items'][0]['evidence'];
    expectJudgmentPrompt($evidence['contexts'][1], $model->prompts()[1]);
    expect(json_encode($evidence, JSON_THROW_ON_ERROR))->not->toContain('never-export-this-signature')
        ->and($evidence['contexts'][1]['response']['content'][0]['input'])->toBe(['text' => 'Zavolat kvůli kotli'])
        ->and($evidence['terminal_tool_results'])->toHaveCount(1)
        ->and($evidence['terminal_tool_results'][0]['result'])->toMatchArray(['kind' => 'tool_result', 'tool_call_id' => 'last-note', 'is_error' => false])
        ->and($evidence['terminal_tool_results'][0]['result']['content'])->toContain('Zavolat kvůli kotli');
});

it('chyba zápisu exportu zachová úspěch i markdownový souhrn a uklidí dočasný soubor', function () {
    $this->travelTo(Carbon::parse('2026-11-06 10:00', 'Europe/Prague'));
    $target = $this->reports.'/'.now()->format('Ymd-His').'-claude-haiku-5-5.judgments.json';
    File::ensureDirectoryExists($target);
    $markdown = $this->reports.'/summary.md';
    Log::spy();
    scriptedModel(['turn' => [Reply::withText('Předám to.')], 'judge' => [verdict('holds')]]);
    $this->artisan('evals:run', [
        '--path' => EXAMPLES, '--case' => ['predani-ceny'], '--markdown' => $markdown, '--export-judgments' => true,
    ])->expectsOutputToContain('Export podkladů pro posouzení se nepodařilo zapsat')->assertSuccessful();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => $message === 'Export podkladů pro posouzení se nepodařilo zapsat.')->once();
    expect(File::get($markdown))->toContain('pass^', 'Export podkladů pro posouzení se nepodařilo zapsat')
        ->and(glob($this->reports.'/.judgments-*'))->toBe([]);
});
