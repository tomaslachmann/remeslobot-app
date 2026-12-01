<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\SearchAnswer\SearchAnswerCheck;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\People\Actions\NamePerson;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Drawer\SummedRecordKind;
use Tests\Support\People;

/*
 * Řádek a záznam zakázky pro Báru a pro aplikaci (#949, manažer v 1. kole recenze): aplikace
 * dostane celý tvar ke kreslení, Bára jen to, co o zakázce smí říct. Jméno zákazníka je v podtitulu
 * a česká jména Bára skloňuje sama, takže v řádku krátké jméno, iniciálu a pády nedostane. Průběh
 * nedostane nikde: počítá i návštěvy kolegů a Bára by je přisoudila řemeslníkovi.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

/** Adam Novák ze scény s krátkým jménem, iniciálou a pády od modelu. */
function recordToolsNamedAdam(Appointments $scene, Appointments $adam): void
{
    People::run($scene->company, new NamePerson($adam->customerId, null, ['short_name' => 'Novák', 'initial' => 'A', 'genitive' => 'Nováka', 'dative' => 'Novákovi', 'accusative' => 'Nováka', 'instrumental' => 'Novákem']));
}

/**
 * Řádek zakázky `$job` tak, jak ho dostane aplikace: z téhož registru jako výpis v API.
 *
 * @return array<string, mixed>
 */
function recordToolsAppRow(Appointments $scene, string $job): array
{
    $kinds = app(RecordKinds::class);
    $rows = CompanyContext::run($scene->company->id, fn () => array_map(fn ($row) => $row->toArray(), $kinds->list($kinds->query('jobs'), $scene->tradesman())->items));

    return collect($rows)->firstWhere('address', "jobs/{$job}");
}

it('výpis i hledání dají Báře u zakázky adresu zákazníka, větu a nabídku; jméno, jeho tvary a průběh má jen aplikace', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    recordToolsNamedAdam($scene, $adam);
    $run = RecordTools::run($scene, AssistantMode::Tradesman, $scene->tradesman());

    $listed = collect(RecordTools::body(RecordTools::call($run, ListRecordsTool::NAME, ['kind' => 'jobs'])->text)['items'])->firstWhere('address', "jobs/{$adam->jobId}");
    $found = RecordTools::body(RecordTools::call($run, SearchRecordsTool::NAME, ['query' => 'Dejvice', 'kinds' => ['jobs']])->text)['items'][0];
    $app = recordToolsAppRow($scene, $adam->jobId);

    expect($listed['job'])->toBe(['customer' => ['address' => "people/{$adam->customerId}"], 'sentence' => null, 'quoted_at' => null, 'muted' => false])
        ->and($listed['subtitle'])->toBe('Adam Novák, Dejvická 5, Praha')
        ->and($found)->toBe($listed)
        // Tvary jména jsou v databázi jako JSON bez pořadí klíčů, proto `toEqual`.
        ->and($app['job']['customer'])->toEqual([
            'address' => "people/{$adam->customerId}",
            'name' => 'Adam Novák',
            'short_name' => 'Novák',
            'initial' => 'A',
            'name_forms' => ['genitive' => 'Nováka', 'dative' => 'Novákovi', 'accusative' => 'Nováka', 'instrumental' => 'Novákem'],
        ])
        ->and($app['job'])->toMatchArray(['sentence' => null, 'progress' => ['day' => 1, 'days' => 1, 'next_at' => null], 'quoted_at' => null, 'muted' => false]);
});

it('get_record dá Báře zakázku bez průběhu; aplikace ho ve čtení má', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    $address = "jobs/{$adam->jobId}";

    $model = RecordTools::body(RecordTools::call(RecordTools::run($scene, AssistantMode::Tradesman, $scene->tradesman()), GetRecordTool::NAME, ['address' => $address])->text)['record'];
    $app = CompanyContext::run($scene->company->id, fn () => app(RecordKinds::class)->read($address, $scene->tradesman()));

    expect($model)->not->toHaveKey('progress')
        ->and($model)->toMatchArray(['sentence' => null, 'quoted_at' => null, 'muted' => false, 'visits_count' => 1])
        ->and($model['customer'])->toBe(['address' => "people/{$adam->customerId}", 'name' => 'Adam Novák', 'short_name' => null, 'initial' => null, 'name_forms' => null])
        ->and($app)->toMatchArray(['progress' => ['day' => 1, 'days' => 1, 'next_at' => null], 'sentence' => null, 'quoted_at' => null, 'muted' => false]);
});

it('kontrola věty hledání čte zakázku pod větou jako Bára: bez průběhu', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    // Věta s penězi jde přes kontrolu; součet dá testovací druh s mírou.
    SummedRecordKind::register(['Adam Novák' => 'payer-net']);
    app()->forgetInstance(TurnTools::class);
    DrawerSearches::ask($scene, 'Kolik mi dluží Adam za kotel?');
    $total = CompanyContext::run($scene->company->id, fn () => app(RecordKinds::class)->total(SummedRecordKind::NAME, SummedRecordKind::OWED, [], Actor::assistantFor($scene->company->id, $scene->workerId)))->id();
    // Tah začíná rovnou odpovědí: test hlídá jen, co kontrola věty čte pod větou, ne cestu k součtu a k zakázce.
    BlindFake::knows($total, 'součet z přípravy testu; Bára ho má z get_total v témže tahu, test ten krok vynechává');
    BlindFake::knows($adam->jobId, 'zakázka z přípravy testu; Bára ji má z hledání v témže tahu, test ten krok vynechává');
    $model = FakeModel::swap([
        Reply::withToolCall(AnswerSearchTool::NAME, ['text' => 'Za kotel ti dluží {total:1}.', 'refs' => ["jobs/{$adam->jobId}"], 'totals' => [$total]], id: 'call_answer'),
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    [$check] = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === SearchAnswerCheck::NAME));
    $message = ReplyTurns::firstMessage($check);
    $records = json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR)['records'];

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['address' => "jobs/{$adam->jobId}", 'sentence' => null, 'quoted_at' => null, 'muted' => false])
        ->and($records[0])->not->toHaveKey('progress');
});
