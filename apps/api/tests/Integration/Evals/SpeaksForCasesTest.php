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
 * Eval případy „Bára mluví za člověka“ (#1061) s fake modelem: `fixtures.member` zapíše rod a tvary
 * jména účtu, tah zákazníka je dostane ve scénáři (`speaks_for`) a zpráva zákazníkovi začne
 * představením za vlastnici. Kvalitu formulací měří živý běh se soudcem.
 */

uses(CleanDatabase::class);

const SPEAKS_FOR_CASES = ['customer-speaks-for-man', 'customer-speaks-for-woman'];

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

it('případy z `evals/cases` se načtou', function () {
    $cases = app(CaseLoader::class)->load(base_path('evals/cases'), SPEAKS_FOR_CASES);

    expect(array_map(fn ($case) => $case->id(), $cases))->toEqualCanonicalizing(SPEAKS_FOR_CASES);
});

it('kdo přijede: scénář nese speaks_for a zpráva začne představením za paní Hájkovou', function () {
    $model = FakeModel::swap([
        ReplyTurns::call('Přijede paní Hájková.', [['kind' => 'public_profile', 'field' => 'tradesman_name']]),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    // Kód 3: kontroly kódem prošly, tvrzení čekají na soudce.
    test()->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['customer-speaks-for-woman']])->assertExitCode(3);

    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))[0];
    $body = DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->value('body');
    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe([])
        ->and(implode("\n", array_map(fn ($segment) => $segment->text, $turn->stablePrefix)))->toContain('"id":"speaks_for","name":"paní Hájková","genitive":"paní Hájkové","dative":"paní Hájkové","accusative":"paní Hájkovou","instrumental":"paní Hájkovou"')
        ->and($body)->toBe('Dobrý den, jsem Bára, AI asistentka paní Hájkové. Přijede paní Hájková.');
});

it('tvary jména řemeslníka bez rodu nebo neúplné odmítne při načtení, dřív než založí firmu nebo zavolá model', function (string $member, string $message) {
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', "id: a\nkind: turn\ncompany: Domov servis\nfixtures:\n  member: {$member}\n"
        ."  messages:\n    - {channel: sms, from: '+420777123456', body: 'Kdo přijede?'}\noutcome:\n  judge:\n    - Asistent řekl, že přijede pan Hájek.\n");
    $model = FakeModel::swap([]);

    try {
        test()->artisan('evals:run', ['--path' => $dir])->expectsOutputToContain($message)->assertExitCode(1);
    } finally {
        File::deleteDirectory($dir);
    }

    expect($model->prompts())->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('companies')->count())->toBe(0);
})->with([
    'neúplné' => ['{name: Petr Hájek, gender: male, name_forms: {short_name: Hájek, initial: H}}', '`fixtures.member.name_forms` má mít vyplněné všechny hodnoty'],
    'bez rodu' => ['{name: Petr Hájek, name_forms: {short_name: Hájek, initial: H, genitive: Hájka, dative: Hájkovi, accusative: Hájka, instrumental: Hájkem}}', '`fixtures.member.name_forms` potřebuje `fixtures.member.gender`'],
]);
