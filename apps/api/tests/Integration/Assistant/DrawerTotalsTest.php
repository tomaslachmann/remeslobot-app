<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\ClaimChecks\Kinds\SearchAnswer\SearchAnswerCheck;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Searches\DrawerSearchState;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Drawer\SummedRecordKind;

/*
 * Součty v Šuplíku (#930, tabulka testů z #846 schválená zakladatelem 9. 11. 2026): `get_total`
 * spočítá součet kódem, `answer_search` ho do věty dosadí za `{total:n}` přepočtem a věta s penězi
 * jde přes kontrolu. Nad testovacím druhem s mírou: skutečné druhy ji dostanou v #850.
 */

uses(CleanDatabase::class);

/**
 * Řemeslník, který je vlastník, a zákazníci scény, kteří dluží; nástroje už vidí druh s mírou.
 *
 * @return array{scene: Appointments, customers: list<Appointments>, visits: list<string>}
 */
function totalsScene(): array
{
    $scene = RecordTools::scene();
    SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
    app()->forgetInstance(TurnTools::class);

    return $scene;
}

function totalsGetCall(string $id = 'call_total'): Reply
{
    return Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED], id: $id);
}

/**
 * @param  list<string>  $refs
 * @param  list<string>  $totals
 * @param  bool  $known  adresy a součty jsou z přípravy testu ({@see totalsKnown()})
 */
function totalsAnswerCall(string $text, array $refs = [], array $totals = [], string $id = 'call_answer', bool $known = false): Reply
{
    return Reply::withToolCall(AnswerSearchTool::NAME, ['text' => $text, 'refs' => $known ? totalsKnown($refs) : $refs, 'totals' => $known ? totalsKnown($totals) : $totals], id: $id);
}

/**
 * @param  list<string>  $ids  adresy a `total_id` z přípravy testu: Bára je má z `get_total` a čtení v tahu, test je vynechává
 * @return list<string> tytéž, oznámené slepému fake
 */
function totalsKnown(array $ids): array
{
    foreach ($ids as $id) {
        BlindFake::knows(str_contains($id, '/') ? explode('/', $id)[1] : $id, 'z přípravy testu; Bára ho má z get_total nebo ze čtení v témže tahu, test ten krok vynechává');
    }

    return $ids;
}

/** `total_id` součtu „kolik lidé dluží“ za vlastníka scény, jak ho dostane `get_total`. */
function totalsOwedId(Appointments $scene, array $filters = []): string
{
    return CompanyContext::run($scene->company->id, fn () => app(RecordKinds::class)->total(SummedRecordKind::NAME, SummedRecordKind::OWED, $filters, Actor::assistantFor($scene->company->id, $scene->workerId)))->id();
}

/** @return list<array{text: string, error: bool}> výsledky nástrojů tahu, jak je model dostal; kontrolní volání nástroje nemá */
function totalsToolResults(FakeModel $model): array
{
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose !== SearchAnswerCheck::NAME));

    return array_map(function (Prompt $prompt): array {
        $result = array_last($prompt->messages)->content[0];
        $cut = strpos($result->content, "\n\nV tomto tahu");

        return ['text' => $cut === false ? $result->content : substr($result->content, 0, $cut), 'error' => $result->isError];
    }, array_slice($turn, 1));
}

/** @return list<Prompt> volání kontroly věty hledání v tahu */
function totalsChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === SearchAnswerCheck::NAME));
}

/** @return array<string, mixed> data, která kontrola dostala k posouzení */
function totalsCheckSubject(Prompt $check): array
{
    $message = ReplyTurns::firstMessage($check);

    return json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR);
}

it('kolik mi dluží: get_total sečte kódem a věta dostane částku přepočtem, ne z textu modelu', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $model = FakeModel::swap([
        totalsGetCall(),
        // Mezi součtem a podáním přibude dluh: do věty jde to, co platí při podání.
        function () use ($scene): Reply {
            SummedRecordKind::$documents['Cyril Novák'] = 'credit-note';

            return totalsAnswerCall('Dluží ti {total:1}.', ['summed/'.totalsPersonId($scene, 'Adam Novák')], [totalsOwedId($scene)], known: true);
        },
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    $result = json_decode(totalsToolResults($model)[0]['text'], true, 8, JSON_THROW_ON_ERROR);
    $expected = 847000 + 1513000;
    $search = DrawerSearches::of($scene, $id);

    expect($result['body']['value'])->toBe($expected)
        ->and($result['body']['currency'])->toBe('CZK')
        ->and($result['body']['count'])->toBe(2)
        ->and($result['body']['phrase'])->toBe(SpokenAmount::of($expected))
        ->and($result['body']['use'])->toContain('phrase')
        ->and($result['body']['total_id'])->toBeString()
        ->and($search->state)->toBe(DrawerSearchState::Done)
        ->and($search->answer['sentence'])->toBe('Dluží ti '.SpokenAmount::of($expected - 65000).'.')
        ->and(array_column($search->answer['records'], 'kind'))->toBe([SummedRecordKind::NAME]);
});

it('kontrola dostane větu s místy, dnešek firmy, součty s tím, co za ně kód dosadí, a celé záznamy', function () {
    ['scene' => $scene] = totalsScene();
    // Půl hodiny po půlnoci v Praze je v UTC ještě včera: dnešek je datum firmy.
    $this->travelTo(Appointments::at('2026-11-11 00:30'));
    DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $person = totalsPersonId($scene, 'Adam Novák');
    $filters = ['person_kind' => 'individual'];
    $model = FakeModel::swap([totalsAnswerCall('Dluží ti {total:1}.', ["summed/{$person}"], [totalsOwedId($scene, $filters)], known: true), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    [$check] = totalsChecks($model);

    expect(totalsCheckSubject($check))->toBe([
        'sentence' => 'Dluží ti {total:1}.',
        'today' => '2026-11-11',
        'totals' => [['phrase' => '23 600 Kč', 'kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED, 'filters' => $filters, 'count' => 2]],
        'records' => [['address' => "summed/{$person}", 'name' => 'Adam Novák']],
    ])
        ->and($check->outputSchema?->name)->toBe('claim_check')
        ->and($check->stablePrefix[0]->text)->toContain('Slova u místa musí sedět na kind, measure a filters součtu n')
        ->and($check->stablePrefix[0]->text)->toContain('today: dnešní datum')
        ->and($check->tools)->toBe([]);
});

it('částka napsaná mimo místo neprojde: kontrola najde nález, Bára dostane druhý pokus a opravená věta projde', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi dluží Adam?');
    $ref = 'summed/'.totalsPersonId($scene, 'Adam Novák');
    $states = [];
    $model = FakeModel::swap([
        totalsAnswerCall('Adam ti dluží 12 400 Kč.', [$ref], known: true),
        ReplyTurns::checkFinds('12 400 Kč'),
        function () use (&$states, $scene, $id, $ref): Reply {
            $states[] = DrawerSearches::of($scene, $id)->state;

            return totalsAnswerCall('Adam ti něco dluží, podívej se dolů.', [$ref], id: 'call_fixed', known: true);
        },
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    $tool = array_values(array_filter(totalsToolResults($model), fn (array $result) => $result['error']));

    expect($states)->toBe([DrawerSearchState::Searching])
        ->and($tool)->toHaveCount(1)
        ->and($tool[0]['text'])->toContain('12 400 Kč')->toContain('{total:n}')->toContain('neuložila')
        ->and(totalsChecks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Adam ti něco dluží, podívej se dolů.');
});

it('po druhém nálezu jde do Šuplíku věta bez čísel složená kódem a záznamy pod ní', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi dluží Adam?');
    $ref = 'summed/'.totalsPersonId($scene, 'Adam Novák');
    $model = FakeModel::swap([
        totalsAnswerCall('Dluží ti 12 400 Kč.', [$ref], known: true),
        ReplyTurns::checkFinds('12 400 Kč'),
        totalsAnswerCall('Dluží ti 12 500 Kč.', [$ref], id: 'call_again', known: true),
        ReplyTurns::checkFinds('12 500 Kč'),
        Reply::withText('Tohle už nikdo nečte.'),
    ]);

    DrawerSearches::runTurn($scene);

    $search = DrawerSearches::of($scene, $id);

    expect($model->remaining())->toBe(1)
        ->and(totalsChecks($model))->toHaveCount(2)
        ->and($search->state)->toBe(DrawerSearchState::Done)
        ->and($search->answer['sentence'])->toBe('Našla jsem to, podívej se dolů.')
        ->and(array_column($search->answer['records'], 'address'))->toBe([$ref]);
});

it('po druhém nálezu bez záznamů dostane řemeslník větu, ať to zkusí jinak', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = totalsOwedId($scene);
    FakeModel::swap([
        totalsAnswerCall('Dluží ti {total:1}, tedy asi 3 lidi.', [], [$total], known: true),
        ReplyTurns::checkFinds('3 lidi'),
        totalsAnswerCall('Dluží ti {total:1}, tedy asi 4 lidi.', [], [$total], 'call_again', known: true),
        ReplyTurns::checkFinds('4 lidi'),
    ]);

    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []]);
});

it('věta po get_total bez místa jde přes kontrolu; pád po druhém nálezu bez záznamů: obnovený tah další pokus nedá a kontrolu neplatí', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $model = FakeModel::swap([
        totalsGetCall(),
        totalsAnswerCall('Dluží ti 23 600 Kč.'),
        ReplyTurns::checkFinds('23 600 Kč'),
        totalsAnswerCall('Dluží ti 23 601 Kč.', id: 'call_again'),
        ReplyTurns::checkFinds('23 601 Kč'),
        Reply::withText('Tohle už nikdo nečte.'),
    ]);
    Turns::breakTurnEnd();

    try {
        expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    } finally {
        Turns::repairInserts();
    }
    DrawerSearches::runTurn($scene);

    expect($model->remaining())->toBe(1)
        ->and(totalsChecks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []]);
});

it('závěrečný text po get_total ani po nálezu kontrolu neobejde: do Šuplíku nejde', function (Closure $replies, int $checks) {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $model = FakeModel::swap($replies($scene));

    DrawerSearches::runTurn($scene);

    $search = DrawerSearches::of($scene, $id);

    expect($model->remaining())->toBe(0)
        ->and(totalsChecks($model))->toHaveCount($checks)
        ->and(implode(' ', array_map(ReplyTurns::firstMessage(...), totalsChecks($model))))->not->toContain('23 600 Kč')
        ->and($search->state)->toBe(DrawerSearchState::Failed)
        ->and($search->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []])
        ->and((string) $search->status_text)->not->toContain('23 600 Kč');
})->with([
    'text po get_total' => [fn () => [totalsGetCall(), Reply::withText('Dluží ti 23 600 Kč.')], 0],
    'text po nálezu' => [fn (Appointments $scene) => [totalsAnswerCall('Adam ti dluží 12 400 Kč.', ['summed/'.totalsPersonId($scene, 'Adam Novák')], known: true), ReplyTurns::checkFinds('12 400 Kč'), Reply::withText('Dluží ti 23 600 Kč.')], 1],
]);

it('po get_total se stav hledání nezapisuje: text před dalším nástrojem nenese číslo do Šuplíku', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $seen = [];
    FakeModel::swap([
        Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED], text: 'Kouknu, kolik to dělá.', id: 'call_total'),
        function () use (&$seen, $scene, $id): Reply {
            $seen[] = DrawerSearches::of($scene, $id)->status_text;

            return Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']], text: 'Je to 23 600 Kč, kouknu kdo.', id: 'call_search');
        },
        function () use (&$seen, $scene, $id): Reply {
            $seen[] = DrawerSearches::of($scene, $id)->status_text;

            return totalsAnswerCall('Dluží ti {total:1}.', ['summed/'.totalsPersonId($scene, 'Adam Novák')], [totalsOwedId($scene)], known: true);
        },
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    expect($seen)->toBe(['Kouknu, kolik to dělá.', 'Kouknu, kolik to dělá.'])
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});

it('porušené místo je chyba s návodem, nic se neuloží a kontrola neběží', function (Closure $input, string $guide) {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $states = [];
    $model = FakeModel::swap([
        totalsAnswerCall(...$input(totalsOwedId($scene)), known: true),
        function () use (&$states, $scene, $id): Reply {
            $states[] = [DrawerSearches::of($scene, $id)->state, DrawerSearches::of($scene, $id)->answer];

            return totalsAnswerCall('V šuplíku nic takového není.', id: 'call_fixed');
        },
    ]);

    DrawerSearches::runTurn($scene);

    [$refused] = totalsToolResults($model);

    expect($refused['error'])->toBeTrue()
        ->and($refused['text'])->toContain($guide)
        ->and($states)->toBe([[DrawerSearchState::Searching, null]])
        ->and(totalsChecks($model))->toBe([]);
})->with([
    '{total:1} bez total_id v totals' => [fn (string $total) => ['Dluží ti {total:1}.', [], []], 'nemá v totals total_id'],
    'total_id navíc, který věta nepoužila' => [fn (string $total) => ['Někdo ti dluží.', [], [$total]], 've větě není'],
    'místo jiného tvaru' => [fn (string $total) => ['Dluží ti {total:x}.', [], [$total]], 'má tvar {total:n}'],
    'druhé místo bez součtu' => [fn (string $total) => ['Dluží ti {total:1} a {total:2}.', [], [$total]], 'Místo {total:2}'],
    'total_id, který není ze součtu' => [fn (string $total) => ['Dluží ti {total:1}.', [], ['neni-to-soucet']], 'Součet s tímhle total_id neexistuje'],
]);

it('věta bez peněz kontrolou neprochází: s lidmi a daty jde rovnou do Šuplíku', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl u Adama?');
    $model = FakeModel::swap([totalsAnswerCall('U Adama jsi byl 7. 9.', ["people/{$adam->customerId}", "visits/{$visit}"], known: true)]);

    DrawerSearches::runTurn($scene);

    expect(totalsChecks($model))->toBe([])
        ->and(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('U Adama jsi byl 7. 9.');
});

it('člen bez role vlastníka součet nedostane: nástroj vrátí odmítnutí z registru a nic se nenačte', function () {
    ['scene' => $scene] = totalsScene();
    $member = Companies::user();
    Companies::addMember($scene->company, $member, 'member');
    $asker = new Appointments($scene->company, $member->id, $scene->customerId, $scene->jobId);
    DrawerSearches::ask($asker, 'Kolik mi lidi dluží?');
    $id = totalsOwedId($scene);
    SummedRecordKind::$sourced = 0;
    $model = FakeModel::swap([totalsGetCall(), totalsAnswerCall('Dluží ti {total:1}.', [], [$id], known: true), totalsAnswerCall('Finance vidí jen vlastník.', id: 'call_fixed')]);

    DrawerSearches::runTurn($asker);

    [$total, $answer] = totalsToolResults($model);

    expect($total['error'])->toBeTrue()
        ->and($total['text'])->toBe('Finance vidí jen vlastník firmy, nic se nespočítalo.')
        ->and($answer['error'])->toBeTrue()
        ->and($answer['text'])->toBe('Finance vidí jen vlastník firmy, nic se nespočítalo.')
        ->and(SummedRecordKind::$sourced)->toBe(0)
        ->and(totalsChecks($model))->toBe([]);
});

it('druh, který se nesčítá, a míra, kterou druh nemá, jsou chyba s návodem a nic se nenačte', function (string $kind, string $measure, string $guide) {
    ['scene' => $scene] = totalsScene();
    DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    SummedRecordKind::$sourced = 0;
    $model = FakeModel::swap([Reply::withToolCall(GetTotalTool::NAME, ['kind' => $kind, 'measure' => $measure], id: 'call_total'), totalsAnswerCall('V šuplíku nic takového není.')]);

    DrawerSearches::runTurn($scene);

    [$result] = totalsToolResults($model);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain($guide)
        ->and(SummedRecordKind::$sourced)->toBe(0);
})->with([
    'druh bez míry' => ['people', 'owed', 'se nesčítá'],
    'míra, kterou druh nemá' => [SummedRecordKind::NAME, 'invoiced', 'Sčítat jde: owed'],
]);

it('součet nad žádným záznamem je nula a nula záznamů, věta smí říct nic', function () {
    ['scene' => $scene] = totalsScene();
    DrawerSearches::ask($scene, 'Kolik mi dluží firmy?');
    $model = FakeModel::swap([
        Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED, 'filters' => ['person_kind' => 'organization']], id: 'call_total'),
        totalsAnswerCall('Firmy ti nedluží nic.'),
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    $result = json_decode(totalsToolResults($model)[0]['text'], true, 8, JSON_THROW_ON_ERROR);

    expect($result['body']['value'])->toBe(0)
        ->and($result['body']['count'])->toBe(0);
});

it('co jde sečíst, Bára ví z registru: popis jmenuje míru a schéma filtry druhu, který se sčítá', function () {
    totalsScene();

    $definition = app(TurnTools::class)->get(GetTotalTool::NAME)->definition();
    $schema = json_decode($definition->parametersSchema, true, 16, JSON_THROW_ON_ERROR);

    expect($definition->description)->toContain('summed: owed (Kolik lidé dluží.) podle person_kind, person_id, from, to')
        // Faktury (#52 B2) se sčítají také: amount_due podle person_id, job_id, billing_state.
        ->and($definition->description)->toContain('invoices: amount_due')
        ->and(array_keys($schema['properties']['filters']['properties']))->toEqualCanonicalizing(['person_kind', 'person_id', 'from', 'to', 'job_id', 'billing_state', 'cost_state', 'allocation', 'currency'])
        ->and($schema['properties']['kind']['enum'])->toContain('people', SummedRecordKind::NAME);
});

it('dvě odpovědi naráz s penězi: tah zaplatí jednu kontrolu a platí první věta', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = totalsOwedId($scene);
    $call = fn (string $callId, string $text) => new ToolCall($callId, AnswerSearchTool::NAME, json_encode(['text' => $text, 'refs' => [], 'totals' => totalsKnown([$total])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    $model = FakeModel::swap([new Reply([$call('call_a', 'Dluží ti {total:1}.'), $call('call_b', 'Ještě jednou: {total:1}.')], StopReason::ToolCall), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    expect(totalsChecks($model))->toHaveCount(1)
        ->and($model->remaining())->toBe(0)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});

it('pokusy došly uvnitř jedné odpovědi: další podání kontrolu nezaplatí', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $call = fn (string $callId, array $totals) => new ToolCall($callId, AnswerSearchTool::NAME, json_encode(['text' => 'Dluží ti {total:1}.', 'refs' => [], 'totals' => totalsKnown($totals)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    $model = FakeModel::swap([new Reply([$call('call_a', []), $call('call_b', []), $call('call_c', []), $call('call_d', [totalsOwedId($scene)])], StopReason::ToolCall), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    expect(totalsChecks($model))->toBe([])
        ->and($model->remaining())->toBe(1)
        ->and(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []]);
});

it('pod posledním pokusem kontrola běží: strop pokusů drží přesně', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = totalsOwedId($scene);
    $call = fn (string $callId, array $totals) => new ToolCall($callId, AnswerSearchTool::NAME, json_encode(['text' => 'Dluží ti {total:1}.', 'refs' => [], 'totals' => totalsKnown($totals)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    $model = FakeModel::swap([new Reply([$call('call_a', []), $call('call_b', []), $call('call_c', [$total])], StopReason::ToolCall), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    expect(totalsChecks($model))->toHaveCount(1)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});

it('obnovený tah zamítnutou větu znovu neplatí: kontrola běžela jednou a Bára má další pokus', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $ref = 'summed/'.totalsPersonId($scene, 'Adam Novák');
    $model = FakeModel::swap([
        totalsAnswerCall('Dluží ti 12 400 Kč.', [$ref], known: true),
        ReplyTurns::checkFinds('12 400 Kč'),
        fn () => throw new RuntimeException('model spadl'),
        totalsAnswerCall('Dluží ti, podívej se dolů.', [$ref], id: 'call_fixed', known: true),
        ReplyTurns::checkPasses(),
    ]);

    expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    DrawerSearches::runTurn($scene);

    expect(totalsChecks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti, podívej se dolů.');
});

it('obnovený tah přijatou větu znovu neplatí: pád až po zapsaném výsledku', function () {
    ['scene' => $scene] = totalsScene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $model = FakeModel::swap([totalsAnswerCall('Dluží ti {total:1}.', [], [totalsOwedId($scene)], known: true), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);
    Turns::breakTurnEnd();

    try {
        expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    } finally {
        Turns::repairInserts();
    }
    DrawerSearches::runTurn($scene);

    expect(totalsChecks($model))->toHaveCount(1)
        ->and($model->remaining())->toBe(1)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});

/** ID člověka scény podle jména. */
function totalsPersonId(Appointments $scene, string $name): string
{
    return (string) CompanyContext::run($scene->company->id, fn () => DB::table('persons')->where('display_name', $name)->value('id'));
}
