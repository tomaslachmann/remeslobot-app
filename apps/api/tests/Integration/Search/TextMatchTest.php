<?php

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Jobs\Job;
use App\Domain\People\PersonSearch;
use App\Support\Search\TextMatch;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Hledání v textu v Postgresu (#841): bez modelu, nad fixturou českých jmen. Čísla níže jsou práh
 * `TextMatch::WORD_SIMILARITY_THRESHOLD` ověřený na fixtuře, ne odhad: každý dotaz musí najít svého
 * člověka mezi prvními pěti (recall@5) a nesmí vrátit nikoho ze seznamu falešných shod.
 */

uses(CleanDatabase::class);

const SEARCH_NAMES = [
    'Jan Dvořák', 'Jana Nováková', 'Petr Novák', 'Marie Novotná', 'Petr Novotný', 'Eva Svobodová', 'Petr Svoboda',
    'Pavel Horák', 'Karel Malý', 'Jan Procházka', 'Jan Kučera', 'Petr Černý', 'Jan Hájek', 'Hans Müller',
    'Piotr Kowalski', 'Minh Nguyễn', 'SVJ Sluneční 12', 'SVJ Lipová 3', 'Hájek instalatérství s.r.o.', 'Ing. Zdeněk Pokorný', 'Řehoř Šebesta',
];

/** @return array<string, array{string, string, list<string>}> dotaz, hledané jméno, jména, která se nesmí objevit */
dataset('search queries', [
    'bez diakritiky' => ['dvorak', 'Jan Dvořák', ['Pavel Horák', 'Petr Novák']],
    'malé č proti velkému Č' => ['černý', 'Petr Černý', ['Karel Malý']],
    'velké Ř proti malému ř' => ['ŘEHOŘ', 'Řehoř Šebesta', ['Jan Hájek']],
    'Novák nepřivede Novotného' => ['Novák', 'Petr Novák', ['Petr Novotný', 'Marie Novotná']],
    'Novotný nepřivede Nováka' => ['Novotný', 'Petr Novotný', ['Petr Novák', 'Jana Nováková']],
    'Jan Novakova nepřivede Novotné' => ['Jan Novakova', 'Jana Nováková', ['Marie Novotná', 'Petr Novotný']],
    'ženský tvar bez diakritiky' => ['novakova', 'Jana Nováková', ['Petr Svoboda', 'Jan Dvořák']],
    'překlep' => ['Svobda', 'Petr Svoboda', ['Jan Dvořák', 'Jan Hájek']],
    'mužský tvar' => ['Novotny', 'Petr Novotný', ['Petr Novák', 'Pavel Horák']],
    'ženský tvar' => ['Novotná', 'Marie Novotná', ['Petr Novák', 'Pavel Horák']],
    'druhý pád od modelu v 1. pádu' => ['Novotný', 'Petr Novotný', ['Jan Dvořák']],
    'zkrácené jméno' => ['Horak', 'Pavel Horák', ['Jan Hájek', 'Petr Černý']],
    'jméno až za příjmením' => ['Jan Novakova', 'Jana Nováková', ['Petr Svoboda']],
    'pořadí slov obráceně' => ['Dvorak Jan', 'Jan Dvořák', ['Pavel Horák']],
    'SVJ' => ['svj slunecni', 'SVJ Sluneční 12', ['SVJ Lipová 3']],
    'firma' => ['Hajek instalace', 'Hájek instalatérství s.r.o.', ['Petr Černý']],
    'tituly' => ['Pokorny', 'Ing. Zdeněk Pokorný', ['Jan Procházka']],
    'cizí jméno s přehláskou' => ['Muller', 'Hans Müller', ['Karel Malý']],
    'cizí jméno s překlepem' => ['Kowalsky', 'Piotr Kowalski', ['Jan Kučera']],
    'cizí jméno s háčky a čárkami' => ['Nguyen', 'Minh Nguyễn', ['Karel Malý']],
]);

it('hledání lidí najde jméno bez diakritiky, s překlepem i v jiném tvaru a nevrací falešné shody', function (string $query, string $expected, array $forbidden) {
    $company = Companies::create('Hájek podlahy');
    foreach (SEARCH_NAMES as $i => $name) {
        People::create($company, $name, '+4207770000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
    }

    $found = CompanyContext::run($company->id, fn () => array_map(
        fn ($person) => $person->display_name,
        app(PersonSearch::class)->byName($query, 5),
    ));

    expect($found)->toContain($expected)->and(array_intersect($found, $forbidden))->toBe([]);
})->with('search queries');

it('dotaz se ořízne na mez schématu, aby like a tsvector nedostaly neomezený vstup', function () {
    $bindings = TextMatch::apply(Job::query(), ['title'], str_repeat('a', 500))->getBindings();

    expect($bindings)->not->toBeEmpty()
        ->and(max(array_map(mb_strlen(...), $bindings)))->toBeLessThanOrEqual(TextMatch::MAX_LENGTH + 2);
});

it('podobnostní shoda není jistota: Svobda najde Svobodu jen jako kandidáta', function () {
    $company = Companies::create('Hájek podlahy');
    $id = People::create($company, 'Petr Svoboda', '+420777000001');

    [$certain, $candidates] = CompanyContext::run($company->id, fn () => PersonTargets::certain(new ToolCall('call_1', 'get_person_contact', '{"name":"Svobda"}'), 5));

    expect($certain)->toBeNull()
        ->and(array_map(fn ($person) => $person->id, $candidates))->toBe([$id]);
});

it('přesná část jména se najde jako dřív, při shodě podle jména', function () {
    $company = Companies::create('Hájek podlahy');
    People::create($company, 'Petr Novák', '+420777000001');
    People::create($company, 'Petr Svoboda', '+420777000002');
    People::create($company, 'Jan Novák', '+420777000003');

    $names = fn (string $query) => CompanyContext::run($company->id, fn () => array_map(
        fn ($person) => $person->display_name,
        app(PersonSearch::class)->byName($query, 5),
    ));

    expect($names('Novák'))->toBe(['Jan Novák', 'Petr Novák'])
        ->and($names('vák'))->toBe(['Jan Novák', 'Petr Novák'])
        ->and($names('zzz'))->toBe([])
        ->and($names('  '))->toBe([])
        ->and($names('100%'))->toBe([]);
});

it('víceslovný dotaz najde volný text, kde jsou obě slova v libovolném pořadí', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jana Nováková', '+420777000001');
    $titles = ['Kotel tekl v koupelně', 'Tekl i kohoutek, vyměnit kotel', 'Nový kotel do sklepa', 'Malování ložnice'];
    foreach ($titles as $title) {
        Jobs::create($company, $customer, $title);
    }

    $found = CompanyContext::run($company->id, fn () => Job::query()
        ->tap(fn ($query) => TextMatch::apply($query, ['title'], 'kotel tekl'))
        ->pluck('title')->sort()->values()->all());

    expect($found)->toBe(['Kotel tekl v koupelně', 'Tekl i kohoutek, vyměnit kotel']);
});

it('hledání nepřekročí firmu', function () {
    [$a, $b] = Companies::two();
    People::create($a, 'Jan Dvořák', '+420777000001');
    People::create($b, 'Jan Dvořák', '+420777000002');

    $count = CompanyContext::run($b->id, fn () => count(app(PersonSearch::class)->byName('dvorak', 5)));

    expect($count)->toBe(1);
});

it('indexy existují a f_unaccent je IMMUTABLE', function () {
    $indexes = array_column(DB::select("select indexname from pg_indexes where schemaname = 'public' and indexname like '%\\_trgm\\_idx'"), 'indexname');
    $volatility = DB::selectOne("select provolatile from pg_proc where proname = 'f_unaccent'")->provolatile;

    expect($indexes)->toEqualCanonicalizing([
        'jobs_job_site_address_trgm_idx', 'jobs_title_trgm_idx', 'memories_text_trgm_idx', 'papers_title_trgm_idx', 'persons_display_name_trgm_idx',
        'persons_short_name_trgm_idx', 'rule_versions_sentence_trgm_idx',
    ])->and($volatility)->toBe('i');
});

it('migrace jde pustit znovu nad naplněnou databází', function () {
    $company = Companies::create('Hájek podlahy');
    People::create($company, 'Jan Dvořák', '+420777000001');
    $owner = DB::connection(Connections::OWNER);
    $schema = fn () => [
        $owner->select("select table_name, column_name, data_type from information_schema.columns where table_schema = 'public' order by 1, 2"),
        $owner->select("select indexname from pg_indexes where schemaname = 'public' order by 1"),
    ];
    $before = $schema();

    // Paměť závisí na `f_unaccent`, takže se musí odebrat před ním a vrátit až po něm, i s pozdějšími
    // migracemi, které na ní staví; jinak by další testy dostaly paměť bez jejich sloupců.
    OwnerMigration::rollbackFrom('2026_12_05_000000_create_memories');

    try {
        OwnerMigration::down('2026_12_02_000000_add_text_search');
        OwnerMigration::up('2026_12_02_000000_add_text_search');
    } finally {
        OwnerMigration::restore();
    }

    $count = $owner->selectOne("select count(*) c from pg_indexes where indexname like '%\\_trgm\\_idx'")->c;
    expect($count)->toBe(7)->and($schema())->toEqual($before);
});
