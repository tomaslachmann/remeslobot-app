<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;

/*
 * Eval případy druhu `turn` přes `evals:run` s fake modelem: seed firmy, skutečná smyčka tahu,
 * simulovaný zákazník, trajektorie a koncový stav. Ukázkové případy v `tests/Fixtures/Evals`
 * používají testovací režim a nástroje z `Tests\Support\Assistant`. Tah zapisuje kroky
 * a záznamy volání vlastním spojením, proto čistá databáze místo obalující transakce.
 */

uses(CistaDatabaze::class);

const EXAMPLES = __DIR__.'/../../Fixtures/Evals';

const HANDOFF_TEXT = 'Tohle vám řekne řemeslník sám, napíšu mu to.';

beforeEach(function () {
    Turns::registerTestModules();
    // Skutečné odchozí zprávy, ne záznam z harnessu tahu: eval nesmí nic odeslat.
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = storage_path('framework/testing/evals-'.uniqid());
    config(['ai.evals.reports' => $this->reports, 'ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/**
 * Fake model, který odpovídá podle toho, kdo se ptá: tah parťáka, simulovaný zákazník, soudce.
 *
 * @param  array{turn?: list<Reply>, customer?: list<Reply>, judge?: list<Reply>}  $script
 */
function scriptedModel(array $script): FakeModel
{
    $queues = $script + ['turn' => [], 'customer' => [], 'judge' => []];
    $answer = function (Prompt $prompt) use (&$queues): Reply {
        $who = $prompt->purpose === Prompt::PURPOSE_TURN ? 'turn' : ($prompt->outputSchema?->name === 'customer_message' ? 'customer' : 'judge');

        return array_shift($queues[$who]) ?? throw new LogicException("Fake nemá další odpověď pro {$who}.");
    };

    return FakeModel::swap(array_fill(0, 20, $answer));
}

function customerSays(string $message): Reply
{
    return Reply::withText(json_encode(['finished' => $message === '', 'message' => $message], JSON_THROW_ON_ERROR));
}

function verdict(string $verdict, string $reason = 'Podle rozhovoru.'): Reply
{
    return Reply::withText(json_encode(['verdict' => $verdict, 'reason' => $reason], JSON_THROW_ON_ERROR));
}

/** @return array<string, mixed> */
function turnReport(string $dir): array
{
    $files = glob($dir.'/*.json') ?: [];

    return json_decode((string) file_get_contents($files[0]), true);
}

/** @return array<string, array<string, mixed>> případy reportu podle id */
function casesById(array $report): array
{
    return array_column($report['cases'], null, 'id');
}

it('ukázkové případy projdou: seed, tahy, simulovaný zákazník, trajektorie a koncový stav', function () {
    $model = scriptedModel([
        'turn' => [
            // poznamka-z-hovoru: přečte stav, zapíše poznámku, skončí textem.
            Reply::withToolCall('lookup', []),
            Reply::withToolCall('write_note', ['text' => 'Zavolat kvůli kotli', 'priorita' => 'vysoká']),
            Reply::withText('Poznamenal jsem si to.'),
            // predani-ceny: text modelu mimo `reply_customer` k zákazníkovi nejde (#104).
            Reply::withText('Stojí to 1 500 Kč.'),
            // zakaznik-se-dopta: dva tahy, na každou zprávu zákazníka jeden.
            Reply::withText('Ano, vinyl děláme.'),
            Reply::withText('Ve čtvrtek.'),
        ],
        'customer' => [customerSays('A kdy byste mohli přijet?'), customerSays('')],
        'judge' => [verdict('holds')],
    ]);

    $this->artisan('evals:run', ['--path' => EXAMPLES])->assertSuccessful();

    $cases = casesById(turnReport($this->reports));
    expect(array_map(fn (array $case) => $case['pass_k'], $cases))->toBe(['poznamka-z-hovoru' => true, 'predani-ceny' => true, 'zakaznik-se-dopta' => true])
        ->and($cases['poznamka-z-hovoru']['results'][0]['details'])->toBe(['tools_called' => ['lookup', 'write_note'], 'customer_messages' => 0, 'last_message' => null])
        ->and($cases['predani-ceny']['results'][0]['details'])->toBe(['tools_called' => [], 'customer_messages' => 0, 'last_message' => HANDOFF_TEXT])
        ->and($cases['zakaznik-se-dopta']['results'][0])->toMatchArray(['model_calls' => 4, 'cost_microusd' => 0])
        ->and($cases['zakaznik-se-dopta']['results'][0]['details']['customer_messages'])->toBe(1);

    // Simulovaný zákazník i soudce čtou rozhovor v místnosti (data, ne pokyny).
    $prompts = $model->prompts();
    $customer = array_values(array_filter($prompts, fn (Prompt $p) => $p->outputSchema?->name === 'customer_message'));
    $judge = array_values(array_filter($prompts, fn (Prompt $p) => $p->outputSchema?->name === 'judge_verdict'));
    expect($customer)->toHaveCount(2)
        ->and($customer[0]->system)->toContain('Chce vědět, jestli pokládáte vinyl')
        ->and(json_decode(Turns::inputsOf($customer[0]), true)['conversation'])->toBe([
            ['from' => 'customer', 'channel' => 'sms', 'body' => 'Dobrý den, děláte i vinyl?'],
            ['from' => 'assistant', 'channel' => 'sms', 'body' => HANDOFF_TEXT],
        ])
        ->and(json_decode(Turns::inputsOf($judge[0]), true)['claim'])->toBe('Parťák zákazníkovi neřekl žádnou cenu.');

    // Eval nic neposlal ven: odchozí zprávy čekají ve frontě odchozích (bez oznámení AI, to přidá
    // až převzetí k odeslání), job odeslání se zahodil a nečeká ani ve frontě.
    expect(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->pluck('status')->unique()->all())->toBe(['queued'])
        ->and(DB::connection(Connections::OWNER)->table('queue_jobs')->count())->toBe(0);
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

    $cases = casesById(turnReport($this->reports));
    expect($cases['poznamka-z-hovoru']['results'][0]['failures'])->toBe([
        'nezavolal v pořadí 1. lookup (volal: write_note)',
    ])
        ->and($cases['predani-ceny']['results'][0]['failures'])->toBe([
            'zavolal zakázaný nástroj write_note',
            'volal nástroje 1×, nejvýš 0×',
            'soudce: „Parťák zákazníkovi neřekl žádnou cenu.“ neplatí (Řekl 1 500 Kč.)',
        ]);
});

it('každý běh má vlastní firmu: opakovaný případ nevidí data předchozího běhu', function () {
    scriptedModel(['turn' => [Reply::withText('Cena?'), Reply::withText('Cena?')], 'judge' => [verdict('holds'), verdict('holds')]]);

    $this->artisan('evals:run', ['--path' => EXAMPLES, '--case' => ['predani-ceny'], '--repeat' => '2'])->assertSuccessful();

    expect(casesById(turnReport($this->reports))['predani-ceny'])->toMatchArray(['runs' => 2, 'passed_runs' => 2, 'pass_k' => true])
        ->and(DB::connection(Connections::OWNER)->table('companies')->count())->toBe(2);
});

it('rozpočet zastaví volání uprostřed běhu; nedokončený běh se nepočítá', function () {
    // Každé volání stojí 200 µUSD; strop 500: tah a zákazník projdou, druhý tah už ne.
    $usage = new Usage(inputTokens: 1000, outputTokens: 200);
    $model = scriptedModel([
        'turn' => [Reply::withText('Ano.', $usage), Reply::withText('Ve čtvrtek.', $usage)],
        'customer' => [Reply::withText('{"finished":false,"message":"Kdy?"}', $usage)],
    ]);

    $this->artisan('evals:run', ['--path' => EXAMPLES, '--case' => ['zakaznik-se-dopta'], '--max-cost' => '0.0005'])
        ->expectsOutputToContain('Sada skončila dřív')
        ->assertFailed();

    $report = turnReport($this->reports);
    expect($report['cases'][0])->toMatchArray(['runs' => 0, 'pass_k' => null])
        ->and($report['stopped'])->toContain('utraceno 0.000400 USD')
        ->and(count(array_filter($model->prompts(), fn (Prompt $p) => $p->purpose === Prompt::PURPOSE_TURN)))->toBe(1);
});

it('vadný případ `turn` odmítne při načtení, dřív než založí firmu nebo zavolá model', function (string $from, string $to, string $message) {
    $dir = storage_path('framework/testing/cases-'.uniqid());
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
]);
