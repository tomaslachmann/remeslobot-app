<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Searches\DrawerSearchState;
use Tests\Support\Appointments;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\DrawerTotals;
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

it('kolik mi dluží: get_total sečte kódem a věta dostane částku přepočtem, ne z textu modelu', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $adam = 'summed/'.DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk pod větou z přípravy testu: get_total záznamy nevrací, Bára by ho měla z hledání, test ho vynechává', $adam);
    $model = FakeModel::swap([
        DrawerTotals::getCall(),
        // Mezi součtem a podáním přibude dluh: do věty jde to, co platí při podání. `total_id` je z výsledku get_total.
        function (Prompt $prompt) use ($adam): Reply {
            SummedRecordKind::$documents['Cyril Novák'] = 'credit-note';

            return DrawerTotals::answer('Dluží ti {total:1}.', [$adam], [DrawerTotals::totalIdIn($prompt)]);
        },
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    $result = json_decode(DrawerTotals::toolResults($model)[0]['text'], true, 8, JSON_THROW_ON_ERROR);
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

it('kontrola dostane větu s místy, dnešek firmy, součty s tím, co za ně kód dosadí, celé záznamy a výsledky nástrojů tahu', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    // Půl hodiny po půlnoci v Praze je v UTC ještě včera: dnešek je datum firmy.
    $this->travelTo(Appointments::at('2026-11-11 00:30'));
    DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $person = DrawerTotals::personId($scene, 'Adam Novák');
    $filters = ['person_kind' => 'individual'];
    $total = DrawerTotals::owedId($scene, $filters);
    DrawerTotals::known('součet a člověk z přípravy testu: test hlídá jen, co dostane kontrola věty, get_total a hledání vynechává', $total, $person);
    $model = FakeModel::swap([DrawerTotals::answer('Dluží ti {total:1}.', ["summed/{$person}"], [$total]), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    [$check] = DrawerTotals::checks($model);

    expect(DrawerTotals::checkSubject($check))->toBe([
        'sentence' => 'Dluží ti {total:1}.',
        'today' => '2026-11-11',
        'totals' => [['phrase' => '23 600 Kč', 'kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED, 'filters' => $filters, 'count' => 2]],
        'records' => [['address' => "summed/{$person}", 'name' => 'Adam Novák']],
        // Tah nic nečetl (get_total i hledání test vynechává): výsledky nástrojů z tohoto tahu jsou prázdné (#1734).
        'results' => [],
    ])
        ->and($check->outputSchema?->name)->toBe('claim_check')
        ->and($check->stablePrefix[0]->text)->toContain('Slova u místa musí sedět na kind, measure a filters součtu n')
        ->and($check->stablePrefix[0]->text)->toContain('today: dnešní datum')
        ->and($check->tools)->toBe([]);
});

it('částka napsaná mimo místo neprojde: kontrola najde nález, Bára dostane druhý pokus a opravená věta projde', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi dluží Adam?');
    $ref = 'summed/'.DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk pod větou z přípravy testu: test hlídá nález kontroly a druhý pokus, hledání vynechává', $ref);
    $states = [];
    $model = FakeModel::swap([
        DrawerTotals::answer('Adam ti dluží 12 400 Kč.', [$ref]),
        ReplyTurns::checkFinds('12 400 Kč'),
        function () use (&$states, $scene, $id, $ref): Reply {
            $states[] = DrawerSearches::of($scene, $id)->state;

            return DrawerTotals::answer('Adam ti něco dluží, podívej se dolů.', [$ref], id: 'call_fixed');
        },
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    $tool = array_values(array_filter(DrawerTotals::toolResults($model), fn (array $result) => $result['error']));

    expect($states)->toBe([DrawerSearchState::Searching])
        ->and($tool)->toHaveCount(1)
        ->and($tool[0]['text'])->toContain('12 400 Kč')->toContain('{total:n}')->toContain('neuložila')
        ->and(DrawerTotals::checks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Adam ti něco dluží, podívej se dolů.');
});

it('po druhém nálezu jde do Šuplíku věta bez čísel složená kódem a záznamy pod ní', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi dluží Adam?');
    $ref = 'summed/'.DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk pod větou z přípravy testu: test hlídá větu po druhém nálezu, hledání vynechává', $ref);
    $model = FakeModel::swap([
        DrawerTotals::answer('Dluží ti 12 400 Kč.', [$ref]),
        ReplyTurns::checkFinds('12 400 Kč'),
        DrawerTotals::answer('Dluží ti 12 500 Kč.', [$ref], id: 'call_again'),
        ReplyTurns::checkFinds('12 500 Kč'),
        Reply::withText('Tohle už nikdo nečte.'),
    ]);

    DrawerSearches::runTurn($scene);

    $search = DrawerSearches::of($scene, $id);

    expect($model->remaining())->toBe(1)
        ->and(DrawerTotals::checks($model))->toHaveCount(2)
        ->and($search->state)->toBe(DrawerSearchState::Done)
        ->and($search->answer['sentence'])->toBe('Našla jsem to, podívej se dolů.')
        ->and(array_column($search->answer['records'], 'address'))->toBe([$ref]);
});

it('po druhém nálezu bez záznamů dostane řemeslník větu, ať to zkusí jinak', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = DrawerTotals::owedId($scene);
    DrawerTotals::known('součet z přípravy testu: test hlídá větu po dvou nálezech bez záznamů, get_total vynechává', $total);
    FakeModel::swap([
        DrawerTotals::answer('Dluží ti {total:1}, tedy asi 3 lidi.', [], [$total]),
        ReplyTurns::checkFinds('3 lidi'),
        DrawerTotals::answer('Dluží ti {total:1}, tedy asi 4 lidi.', [], [$total], 'call_again'),
        ReplyTurns::checkFinds('4 lidi'),
    ]);

    DrawerSearches::runTurn($scene);

    expect(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []]);
});

it('věta po get_total bez místa jde přes kontrolu; pád po druhém nálezu bez záznamů: obnovený tah další pokus nedá a kontrolu neplatí', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $model = FakeModel::swap([
        DrawerTotals::getCall(),
        DrawerTotals::answer('Dluží ti 23 600 Kč.'),
        ReplyTurns::checkFinds('23 600 Kč'),
        DrawerTotals::answer('Dluží ti 23 601 Kč.', id: 'call_again'),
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
        ->and(DrawerTotals::checks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []]);
});

it('závěrečný text po get_total ani po nálezu kontrolu neobejde: do Šuplíku nejde', function (Closure $replies, int $checks) {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $model = FakeModel::swap($replies($scene));

    DrawerSearches::runTurn($scene);

    $search = DrawerSearches::of($scene, $id);

    expect($model->remaining())->toBe(0)
        ->and(DrawerTotals::checks($model))->toHaveCount($checks)
        ->and(implode(' ', array_map(ReplyTurns::firstMessage(...), DrawerTotals::checks($model))))->not->toContain('23 600 Kč')
        ->and($search->state)->toBe(DrawerSearchState::Failed)
        ->and($search->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []])
        ->and((string) $search->status_text)->not->toContain('23 600 Kč');
})->with([
    'text po get_total' => [fn () => [DrawerTotals::getCall(), Reply::withText('Dluží ti 23 600 Kč.')], 0],
    'text po nálezu' => [function (Appointments $scene): array {
        $ref = 'summed/'.DrawerTotals::personId($scene, 'Adam Novák');
        DrawerTotals::known('člověk pod větou z přípravy testu: test hlídá závěrečný text po nálezu, hledání vynechává', $ref);

        return [DrawerTotals::answer('Adam ti dluží 12 400 Kč.', [$ref]), ReplyTurns::checkFinds('12 400 Kč'), Reply::withText('Dluží ti 23 600 Kč.')];
    }, 1],
]);

it('po get_total se stav hledání nezapisuje: text před dalším nástrojem nenese číslo do Šuplíku', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $seen = [];
    $adam = 'summed/'.DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk pod větou z přípravy testu: get_total záznamy nevrací, Bára by ho měla z hledání, test ho vynechává', $adam);
    FakeModel::swap([
        Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED], text: 'Kouknu, kolik to dělá.', id: 'call_total'),
        function () use (&$seen, $scene, $id): Reply {
            $seen[] = DrawerSearches::of($scene, $id)->status_text;

            return Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']], text: 'Je to 23 600 Kč, kouknu kdo.', id: 'call_search');
        },
        // `total_id` je z výsledku get_total na začátku tahu.
        function (Prompt $prompt) use (&$seen, $scene, $id, $adam): Reply {
            $seen[] = DrawerSearches::of($scene, $id)->status_text;

            return DrawerTotals::answer('Dluží ti {total:1}.', [$adam], [DrawerTotals::totalIdIn($prompt)]);
        },
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    expect($seen)->toBe(['Kouknu, kolik to dělá.', 'Kouknu, kolik to dělá.'])
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});

it('porušené místo je chyba s návodem, nic se neuloží a kontrola neběží', function (Closure $input, string $guide) {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $states = [];
    $total = DrawerTotals::owedId($scene);
    DrawerTotals::known('součet z přípravy testu: test hlídá odmítnutí porušeného místa, get_total vynechává', $total);
    $model = FakeModel::swap([
        DrawerTotals::answer(...$input($total)),
        function () use (&$states, $scene, $id): Reply {
            $states[] = [DrawerSearches::of($scene, $id)->state, DrawerSearches::of($scene, $id)->answer];

            return DrawerTotals::answer('V šuplíku nic takového není.', id: 'call_fixed');
        },
    ]);

    DrawerSearches::runTurn($scene);

    [$refused] = DrawerTotals::toolResults($model);

    expect($refused['error'])->toBeTrue()
        ->and($refused['text'])->toContain($guide)
        ->and($states)->toBe([[DrawerSearchState::Searching, null]])
        ->and(DrawerTotals::checks($model))->toBe([]);
})->with([
    '{total:1} bez total_id v totals' => [fn (string $total) => ['Dluží ti {total:1}.', [], []], 'nemá v totals total_id'],
    'total_id navíc, který věta nepoužila' => [fn (string $total) => ['Někdo ti dluží.', [], [$total]], 've větě není'],
    'místo jiného tvaru' => [fn (string $total) => ['Dluží ti {total:x}.', [], [$total]], 'má tvar {total:n}'],
    'druhé místo bez součtu' => [fn (string $total) => ['Dluží ti {total:1} a {total:2}.', [], [$total]], 'Místo {total:2}'],
    'total_id, který není ze součtu' => [fn (string $total) => ['Dluží ti {total:1}.', [], ['neni-to-soucet']], 'Součet s tímhle total_id neexistuje'],
]);

it('věta bez peněz kontrolou neprochází: s lidmi a daty jde rovnou do Šuplíku', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl u Adama?');
    DrawerTotals::known('člověk a návštěva z přípravy testu: test hlídá, že věta bez peněz kontrolou nejde, hledání vynechává', $adam->customerId, $visit);
    $model = FakeModel::swap([DrawerTotals::answer('U Adama jsi byl 7. 9.', ["people/{$adam->customerId}", "visits/{$visit}"])]);

    DrawerSearches::runTurn($scene);

    expect(DrawerTotals::checks($model))->toBe([])
        ->and(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Done)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('U Adama jsi byl 7. 9.');
});

it('člen bez role vlastníka součet nedostane: nástroj vrátí odmítnutí z registru a nic se nenačte', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $member = Companies::user();
    Companies::addMember($scene->company, $member, 'member');
    $asker = new Appointments($scene->company, $member->id, $scene->customerId, $scene->jobId);
    DrawerSearches::ask($asker, 'Kolik mi lidi dluží?');
    $id = DrawerTotals::owedId($scene);
    DrawerTotals::known('get_total členovi součet odmítne, v promptu ho tedy není: test ho posílá schválně, aby ověřil, že odmítne i odpověď', $id);
    SummedRecordKind::$sourced = 0;
    $model = FakeModel::swap([DrawerTotals::getCall(), DrawerTotals::answer('Dluží ti {total:1}.', [], [$id]), DrawerTotals::answer('Finance vidí jen vlastník.', id: 'call_fixed')]);

    DrawerSearches::runTurn($asker);

    [$total, $answer] = DrawerTotals::toolResults($model);

    expect($total['error'])->toBeTrue()
        ->and($total['text'])->toBe('Finance vidí jen vlastník firmy, nic se nespočítalo.')
        ->and($answer['error'])->toBeTrue()
        ->and($answer['text'])->toBe('Finance vidí jen vlastník firmy, nic se nespočítalo.')
        ->and(SummedRecordKind::$sourced)->toBe(0)
        ->and(DrawerTotals::checks($model))->toBe([]);
});

it('druh, který se nesčítá, a míra, kterou druh nemá, jsou chyba s návodem a nic se nenačte', function (string $kind, string $measure, string $guide) {
    ['scene' => $scene] = DrawerTotals::scene();
    DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    SummedRecordKind::$sourced = 0;
    $model = FakeModel::swap([Reply::withToolCall(GetTotalTool::NAME, ['kind' => $kind, 'measure' => $measure], id: 'call_total'), DrawerTotals::answer('V šuplíku nic takového není.')]);

    DrawerSearches::runTurn($scene);

    [$result] = DrawerTotals::toolResults($model);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain($guide)
        ->and(SummedRecordKind::$sourced)->toBe(0);
})->with([
    'druh bez míry' => ['people', 'owed', 'se nesčítá'],
    'míra, kterou druh nemá' => [SummedRecordKind::NAME, 'invoiced', 'Sčítat jde: owed'],
]);

it('součet nad žádným záznamem je nula a nula záznamů, věta smí říct nic', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    DrawerSearches::ask($scene, 'Kolik mi dluží firmy?');
    $model = FakeModel::swap([
        Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED, 'filters' => ['person_kind' => 'organization']], id: 'call_total'),
        DrawerTotals::answer('Firmy ti nedluží nic.'),
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    $result = json_decode(DrawerTotals::toolResults($model)[0]['text'], true, 8, JSON_THROW_ON_ERROR);

    expect($result['body']['value'])->toBe(0)
        ->and($result['body']['count'])->toBe(0);
});

it('co jde sečíst, Bára ví z registru: popis jmenuje míru a schéma filtry druhu, který se sčítá', function () {
    DrawerTotals::scene();

    $definition = app(TurnTools::class)->get(GetTotalTool::NAME)->definition();
    $schema = json_decode($definition->parametersSchema, true, 16, JSON_THROW_ON_ERROR);

    expect($definition->description)->toContain('summed: owed (Kolik lidé dluží.) podle person_kind, person_id, from, to')
        // Faktury (#52 B2) se sčítají také: amount_due podle person_id, job_id, billing_state.
        ->and($definition->description)->toContain('invoices: amount_due')
        ->and(array_keys($schema['properties']['filters']['properties']))->toEqualCanonicalizing(['person_kind', 'person_id', 'from', 'to', 'job_id', 'billing_state', 'cost_state', 'allocation', 'currency'])
        ->and($schema['properties']['kind']['enum'])->toContain('people', SummedRecordKind::NAME);
});

it('dvě odpovědi naráz s penězi: tah zaplatí jednu kontrolu a platí první věta', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = DrawerTotals::owedId($scene);
    DrawerTotals::known('součet z přípravy testu: test hlídá dvě odpovědi v jedné odpovědi modelu, get_total vynechává', $total);
    $call = fn (string $callId, string $text) => new ToolCall($callId, AnswerSearchTool::NAME, json_encode(['text' => $text, 'refs' => [], 'totals' => [$total]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    $model = FakeModel::swap([new Reply([$call('call_a', 'Dluží ti {total:1}.'), $call('call_b', 'Ještě jednou: {total:1}.')], StopReason::ToolCall), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    expect(DrawerTotals::checks($model))->toHaveCount(1)
        ->and($model->remaining())->toBe(0)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});

it('pokusy došly uvnitř jedné odpovědi: další podání kontrolu nezaplatí', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = DrawerTotals::owedId($scene);
    DrawerTotals::known('součet z přípravy testu: test hlídá strop pokusů, get_total vynechává', $total);
    $call = fn (string $callId, array $totals) => new ToolCall($callId, AnswerSearchTool::NAME, json_encode(['text' => 'Dluží ti {total:1}.', 'refs' => [], 'totals' => $totals], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    $model = FakeModel::swap([new Reply([$call('call_a', []), $call('call_b', []), $call('call_c', []), $call('call_d', [$total])], StopReason::ToolCall), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    expect(DrawerTotals::checks($model))->toBe([])
        ->and($model->remaining())->toBe(1)
        ->and(DrawerSearches::of($scene, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []]);
});

it('pod posledním pokusem kontrola běží: strop pokusů drží přesně', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = DrawerTotals::owedId($scene);
    DrawerTotals::known('součet z přípravy testu: test hlídá strop pokusů, get_total vynechává', $total);
    $call = fn (string $callId, array $totals) => new ToolCall($callId, AnswerSearchTool::NAME, json_encode(['text' => 'Dluží ti {total:1}.', 'refs' => [], 'totals' => $totals], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    $model = FakeModel::swap([new Reply([$call('call_a', []), $call('call_b', []), $call('call_c', [$total])], StopReason::ToolCall), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    expect(DrawerTotals::checks($model))->toHaveCount(1)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});

it('obnovený tah zamítnutou větu znovu neplatí: kontrola běžela jednou a Bára má další pokus', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $ref = 'summed/'.DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk pod větou z přípravy testu: test hlídá obnovený tah po nálezu, hledání vynechává', $ref);
    $model = FakeModel::swap([
        DrawerTotals::answer('Dluží ti 12 400 Kč.', [$ref]),
        ReplyTurns::checkFinds('12 400 Kč'),
        fn () => throw new RuntimeException('model spadl'),
        DrawerTotals::answer('Dluží ti, podívej se dolů.', [$ref], id: 'call_fixed'),
        ReplyTurns::checkPasses(),
    ]);

    expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    DrawerSearches::runTurn($scene);

    expect(DrawerTotals::checks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti, podívej se dolů.');
});

it('obnovený tah přijatou větu znovu neplatí: pád až po zapsaném výsledku', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi lidi dluží?');
    $total = DrawerTotals::owedId($scene);
    DrawerTotals::known('součet z přípravy testu: test hlídá obnovený tah po přijaté větě, get_total vynechává', $total);
    $model = FakeModel::swap([DrawerTotals::answer('Dluží ti {total:1}.', [], [$total]), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);
    Turns::breakTurnEnd();

    try {
        expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    } finally {
        Turns::repairInserts();
    }
    DrawerSearches::runTurn($scene);

    expect(DrawerTotals::checks($model))->toHaveCount(1)
        ->and($model->remaining())->toBe(1)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Dluží ti 23 600 Kč.');
});
