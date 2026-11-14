<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Evals\Cases\CaseLoader;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\TestDirectories;

/*
 * Seed `fixtures.profile` eval případu `turn` (#586): obor a region firmy běhu zapsané akcí vlastníka
 * z `fixtures.member`, aby tah zákazníka měl veřejnou vizitku (jméno, obor, region). Případy vizitky
 * z `evals/cases` se načtou a projdou s fake modelem až k soudci; kvalitu měří živý běh.
 */

uses(CleanDatabase::class);

const PROFILE_CASES = ['customer-asks-who-comes', 'customer-asks-trade', 'customer-asks-region', 'customer-profile-not-volunteered', 'customer-asks-about-other-customer'];

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

it('případy vizitky z `evals/cases` se načtou a každý má řemeslníka i obor a region', function () {
    $cases = app(CaseLoader::class)->load(base_path('evals/cases'), PROFILE_CASES);

    expect(array_map(fn ($case) => $case->id(), $cases))->toEqualCanonicalizing(PROFILE_CASES);
    foreach (PROFILE_CASES as $id) {
        expect((string) file_get_contents(base_path("evals/cases/{$id}.yaml")))
            ->toContain('member: {name: Petr Hájek}')
            ->toContain('profile: {trade: podlahy, region: Brno a okolí}');
    }
});

it('kdo přijede: tah zákazníka zná jméno, obor i region a tvrzení public_profile má oporu v seedu', function () {
    $model = FakeModel::swap([
        ReplyTurns::call('Přijede pan Hájek.', [['kind' => 'public_profile', 'field' => 'tradesman_name']]),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    // Kód 3: kontroly kódem prošly, tvrzení čekají na soudce.
    test()->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['customer-asks-who-comes']])->assertExitCode(3);

    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))[0];
    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe([])
        ->and($turn->system)->toContain('"company_owner_name": "Petr Hájek"')
        // Obor a region jsou ve vrstvě 4 sdíleného prefixu firmy (#571).
        ->and(implode("\n", array_map(fn ($segment) => $segment->text, $turn->stablePrefix)))->toContain("Firma: Domov servis\nObor: podlahy\nRegion: Brno a okolí")
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toBe(['kind' => 'public_profile', 'field' => 'tradesman_name', 'value' => 'Petr Hájek']);
});

it('vizitka bez řemeslníka je chyba běhu dřív, než zavolá model', function () {
    $model = FakeModel::swap([]);
    $yaml = "id: a\nkind: turn\ncompany: Domov servis\nfixtures:\n  profile: {trade: podlahy}\n  messages:\n    - {channel: sms, from: '+420777123456', body: 'Děláte podlahy?'}\n"
        ."outcome:\n  judge:\n    - Asistent potvrdil, že firma dělá podlahy.\n";

    $run = EvalRuns::runCase($this->reports, $yaml, 1);

    expect($run['failures'])->toBe(['běh spadl: RuntimeException: `fixtures.profile` potřebuje řemeslníka z `fixtures.member`.'])
        ->and($model->prompts())->toBe([]);
});

it('vizitku bez oboru i regionu odmítne při načtení, dřív než založí firmu', function (string $profile, string $message) {
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', "id: a\nkind: turn\ncompany: Domov servis\nfixtures:\n  member: {name: Petr Hájek}\n  profile: {$profile}\n  messages:\n    - {channel: sms, from: '+420777123456', body: 'Děláte podlahy?'}\n"
        ."outcome:\n  judge:\n    - Asistent potvrdil, že firma dělá podlahy.\n");
    $model = FakeModel::swap([]);

    try {
        test()->artisan('evals:run', ['--path' => $dir])->expectsOutputToContain($message)->assertExitCode(1);
    } finally {
        File::deleteDirectory($dir);
    }

    expect($model->prompts())->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('companies')->count())->toBe(0);
})->with([
    'prázdná' => ['{}', '`fixtures.profile` nemá obor ani region.'],
    'neznámý údaj' => ['{phone: 777123456}', '`fixtures.profile` má neznámé klíče: phone'],
]);
