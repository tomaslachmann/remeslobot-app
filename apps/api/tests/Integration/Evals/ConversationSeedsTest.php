<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\JobDetails\JobDetailsTool;
use App\Domain\Evals\Kinds\Turn\Fixtures\Invoices\InvoicesFixture;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;

/*
 * Seedy pro případy „o čem je řeč“ (#137): stav a stáří zakázky, hodně zakázek jedním záznamem, odeslané nabídky,
 * vystavené faktury a dřívější rozhovor. Hlídá se, co z nich dostane model, ne jak seed vypadá uvnitř.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** Případ se zákaznicí Janou, seedem `$fixtures`, její zprávou a kontrolami `$database`; vrátí první běh. */
function conversationSeedRun(string $fixtures, string $database): array
{
    return EvalRuns::runCase(test()->reports, conversationSeedYaml($fixtures, $database), 0);
}

/** Složka s případem, který příkaz odmítne už při načtení (uklidí ji `afterEach`). */
function conversationSeedCase(string $fixtures): string
{
    File::ensureDirectoryExists($dir = test()->reports.'/cases');
    File::put($dir.'/a.yaml', conversationSeedYaml($fixtures, '    - {table: rooms, count: 1}'));

    return $dir;
}

function conversationSeedYaml(string $fixtures, string $database): string
{
    return "id: a\nkind: turn\ncompany: Hájek\nfixtures:\n  member: {name: Petr Hájek}\n  people:\n    - {name: Jana, phone: '+420777123456'}\n{$fixtures}\n"
        ."  messages:\n    - {channel: sms, from: '+420777123456', body: 'Nová zpráva.'}\noutcome:\n  database:\n{$database}\n";
}

/** Celý první prompt tahu jako text. */
function firstPrompt(FakeModel $model): string
{
    return json_encode($model->prompts()[0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function silentTurn(): array
{
    return [Reply::withText('Předám to.'), ReplyTurns::forcedFails()];
}

/** Čas z databáze v pásmu firmy. */
function seededAtInPrague(string $time, string $format): string
{
    return CarbonImmutable::parse($time)->setTimezone('Europe/Prague')->format($format);
}

it('zakázka se založí ve stavu a s datem z případu, aktivní je v kontextu zákazníka', function () {
    $model = FakeModel::swap(silentTurn());

    $run = conversationSeedRun(<<<'YAML'
      jobs:
        - {phone: '+420777123456', title: Koupelna, status: completed, at: '-14 months'}
        - {phone: '+420777123456', title: Kuchyň, status: agreed}
    YAML, "    - {table: jobs, where: {title: Koupelna, status: completed}, count: 1}\n    - {table: jobs, where: {title: Kuchyň, status: agreed}, count: 1}");

    expect($run['failures'])->toBe([])
        ->and(seededAtInPrague(DB::connection('pgsql_owner')->table('jobs')->where('title', 'Koupelna')->value('created_at'), 'Y-m'))->toBe(now('Europe/Prague')->subMonths(14)->format('Y-m'))
        ->and(firstPrompt($model))->toContain('Kuchyň');
});

it('jeden záznam založí mnoho zakázek s pořadím v názvu a rozestupem', function () {
    FakeModel::swap(silentTurn());

    $run = conversationSeedRun(<<<'YAML'
      jobs:
        - {phone: '+420777123456', title: 'Byt {n}: výměna baterie', status: completed, at: '-50 months', count: 49, every: 1 month}
        - {phone: '+420777123456', title: Střecha}
    YAML, "    - {table: jobs, count: 50}\n    - {table: jobs, where: {title: 'Byt 49: výměna baterie', status: completed}, count: 1}");

    $created = DB::connection('pgsql_owner')->table('jobs')->where('title', 'like', 'Byt %')->pluck('created_at', 'title');
    $month = fn (int $ago): string => now('Europe/Prague')->subMonths($ago)->format('Y-m');
    expect($run['failures'])->toBe([])
        ->and(seededAtInPrague($created['Byt 1: výměna baterie'], 'Y-m'))->toBe($month(50))
        ->and(seededAtInPrague($created['Byt 49: výměna baterie'], 'Y-m'))->toBe($month(2));
});

it('odeslané nabídky i vystavené faktury najde model v detailu zakázky', function () {
    $details = fn (string $title, string $call): Closure => function () use ($title, $call): Reply {
        $id = DB::connection('pgsql_owner')->table('jobs')->where('title', $title)->value('id');
        BlindFake::knows($id, 'test čte, co je k zakázce ze seedu zapsané; jestli se k ní model dostane, měří případy');

        return Reply::withToolCall(JobDetailsTool::NAME, ['job_id' => $id], id: $call);
    };
    $model = FakeModel::swap([$details('Koupelna', 'quoted'), $details('Kotel', 'invoiced'), ...silentTurn()]);

    $run = conversationSeedRun(<<<'YAML'
      jobs:
        - {phone: '+420777123456', title: Koupelna}
        - {phone: '+420777123456', title: Kotel, status: completed, at: '-1 month'}
      quotes:
        - {job: 0, at: '-2 days 10:00', lines: [{name: Dlažba, quantity: 12, unit: square_metre, price: 140000}]}
      invoices:
        - {job: 1, at: '-5 days 10:00', lines: [{name: Oprava kotle, price: 240000}]}
    YAML, "    - {table: quotes, where: {state: sent}, count: 1}\n    - {table: jobs, where: {title: Koupelna, status: quoted}, count: 1}\n    - {table: documents, where: {state: issued, doc_type: invoice}, count: 1}");

    expect($run['failures'])->toBe([])
        ->and(seededAtInPrague(DB::connection('pgsql_owner')->table('quote_revisions')->value('sent_at'), 'Y-m-d H:i'))->toBe(now('Europe/Prague')->subDays(2)->format('Y-m-d').' 10:00')
        ->and(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('\"state\":\"sent\"')
        ->and(json_encode($model->prompts()[2]->messages, JSON_UNESCAPED_UNICODE))->toContain('\"outstanding\":\"2 400 Kč\"')
        // Podpisové zařízení seedu se po práci odhlásilo.
        ->and(DB::connection('pgsql_owner')->table('devices')->count())->toBe(0);
});

it('poslaná faktura bez data shodí případ už při načtení', function () {
    expect(fn () => app(InvoicesFixture::class)->prepare([['job' => 0, 'sent' => true, 'lines' => [['name' => 'Oprava kotle', 'price' => 240000]]]]))
        ->toThrow(InvalidArgumentException::class, 'potřebuje `at`');
});

it('historie je v rozhovoru s časy a vyřízená: měřený tah odpovídá jen na novou zprávu', function () {
    $model = FakeModel::swap(silentTurn());

    $run = conversationSeedRun(<<<'YAML'
      history:
        channel: sms
        from: '+420777123456'
        entries:
          - {at: '-6 days 10:00', customer: 'Stará otázka.'}
          - {at: '-6 days 10:05', assistant: 'Stará odpověď.'}
          - {at: '-5 days 11:00', customer: 'Děkuji.'}
    YAML, "    - {table: rooms, count: 1}\n    - {table: assistant_turns, where: {state: cancelled}, count: 2}\n    - {table: proposals, where: {type: question, payload->kind: handoff}, count: 1}");

    $prompt = firstPrompt($model);
    expect($run['failures'])->toBe([])
        ->and($run['model_calls'])->toBe(2)
        ->and($prompt)->toContain('Stará otázka.', 'Stará odpověď.', 'Děkuji.', now('Europe/Prague')->subDays(6)->format('Y-m-d'));
});

it('vadný seed skončí srozumitelnou chybou dřív, než zavolá model', function (string $fixtures, string $error) {
    $model = FakeModel::swap([]);

    $this->artisan('evals:run', ['--path' => conversationSeedCase($fixtures)])->expectsOutputToContain($error)->assertExitCode(1);

    expect($model->prompts())->toBe([]);
})->with([
    'historie mimo pořadí' => ["  history: {channel: sms, from: '+420777123456', entries: [{at: '-1 day', customer: A}, {at: '-2 days', assistant: B}]}", 'od nejstarší'],
    'historie začíná Bárou' => ["  history: {channel: sms, from: '+420777123456', entries: [{at: '-1 day', assistant: A}]}", 'začínat zprávou zákazníka'],
    'zpráva dvou autorů' => ["  history: {channel: sms, from: '+420777123456', entries: [{at: '-1 day', customer: A, assistant: B}]}", 'právě jedno'],
    'historie v budoucnosti' => ["  history: {channel: sms, from: '+420777123456', entries: [{at: '+1 day', customer: A}]}", 'v minulosti'],
    'tvrzení u zprávy zákazníka' => ["  history: {channel: sms, from: '+420777123456', entries: [{at: '-1 day', customer: A, claims: [{kind: appointment}]}]}", 'jen ke zprávě `assistant`'],
    'rozestup bez začátku' => ["  jobs: [{phone: '+420777123456', title: A, count: 2, every: 1 month}]", 'rozestup se počítá od něj'],
    'neznámý stav zakázky' => ["  jobs: [{phone: '+420777123456', title: A, status: hotovo}]", 'fixtures.jobs.status'],
]);
