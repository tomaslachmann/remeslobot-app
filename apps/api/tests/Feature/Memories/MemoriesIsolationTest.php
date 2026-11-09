<?php

use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\Memories\MemorySubject;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CheckConstraints;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Izolace firem u paměti (#284, ADR 0038): RLS, složené cizí klíče a akce, které cizí ID nevidí
 * (404). K tomu pojistky databáze: výčty v souladu s kódem, subjekt a text.
 */

it('firma B nevidí paměti firmy A', function () {
    [$a, $b] = Companies::two();
    $id = Memories::id(Memories::remember($a, 'Zvonit dvakrát.'));

    expect(Memories::count($a))->toBe(1)
        ->and(Memories::count($b))->toBe(0)
        ->and(Memories::stored($b, $id))->toBe([]);
});

it('firma B nezapíše paměť k člověku ani zakázce firmy A: 404', function (string $subjectType) {
    [$a, $b] = Companies::two();
    $novak = People::create($a, 'Jan Novák', '777123456');
    $subjectId = $subjectType === 'person' ? $novak : Jobs::create($a, $novak);

    expect(fn () => Memories::remember($b, 'Zvonit dvakrát.', $subjectType, $subjectId))->toThrow(ModelNotFoundException::class)
        ->and(Memories::count($b))->toBe(0);
})->with(['person', 'job']);

it('firma B neopraví ani nezapomene paměť firmy A: 404 a paměť zůstane', function () {
    [$a, $b] = Companies::two();
    $id = Memories::id(Memories::remember($a, 'Zvonit dvakrát.'));

    expect(fn () => Memories::remember($b, 'Zvonit třikrát.', supersedes: $id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => Memories::forget($b, $id))->toThrow(ModelNotFoundException::class)
        ->and(Memories::stored($a, $id))->toMatchArray(['text' => 'Zvonit dvakrát.', 'forgotten_at' => null])
        ->and(Memories::writeInput($a, $id))->toMatchArray(['text' => 'Zvonit dvakrát.'])
        ->and(Memories::count($b))->toBe(0);
});

it('paměť drží člověka, zakázku, člena, opravenou paměť i záznam příkazu jen téže firmy', function (string $column) {
    [$a, $b] = Companies::two();
    $novak = People::create($a, 'Jan Novák', '777123456');
    $memory = Memories::id(Memories::remember($a, 'Zvonit dvakrát.'));
    $foreign = [
        'person_id' => ['subject_type' => 'person', 'person_id' => $novak],
        'job_id' => ['subject_type' => 'job', 'job_id' => Jobs::create($a, $novak)],
        'user_id' => ['subject_type' => 'tradesman', 'user_id' => Proposals::tradesman($a)],
        'supersedes_id' => ['supersedes_id' => $memory],
        'invocation_id' => ['invocation_id' => Memories::stored($a, $memory)['invocation_id']],
    ];

    expect(fn () => CompanyActions::run($b, new InsertRow('memories', Memories::row($b, $foreign[$column]))))->toThrow(QueryException::class, 'foreign key')
        ->and(Memories::count($b))->toBe(0);
})->with(['person_id', 'job_id', 'user_id', 'supersedes_id', 'invocation_id']);

it('paměť jde zapsat jen v akci firmy, ne přímo ani za jinou firmu', function () {
    [$a, $b] = Companies::two();

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('memories')->insert(Memories::row($a))))->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => CompanyActions::run($b, new InsertRow('memories', Memories::row($a))))->toThrow(QueryException::class, 'row-level security')
        ->and(Memories::count($a))->toBe(0);
});

it('výčty paměti v databázi odpovídají kódu', function () {
    expect(CheckConstraints::values('memories_subject_type_check'))->toEqualCanonicalizing(array_column(MemorySubject::cases(), 'value'))
        ->and(CheckConstraints::values('memories_kind_check'))->toEqualCanonicalizing(array_column(MemoryKind::cases(), 'value'))
        ->and(CheckConstraints::values('memories_origin_check'))->toEqualCanonicalizing(array_column(MemoryOrigin::cases(), 'value'));
});

it('databáze odmítne subjekt, který nesedí k druhu, a drženou paměť bez textu', function (array $columns, string $constraint) {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $franta = Proposals::tradesman($a);
    $subjects = ['novák' => $novak, 'franta' => $franta, 'koupelna' => Jobs::create($a, $novak)];
    $columns = array_map(fn (mixed $value) => is_string($value) ? ($subjects[$value] ?? $value) : $value, $columns);

    expect(fn () => CompanyActions::run($a, new InsertRow('memories', Memories::row($a, $columns))))->toThrow(QueryException::class, $constraint)
        ->and(Memories::count($a))->toBe(0);
})->with([
    'člověk u paměti bez vazby' => [['person_id' => 'novák'], 'memories_subject_check'],
    'paměť o člověku bez člověka' => [['subject_type' => 'person'], 'memories_subject_check'],
    'člověk u paměti o zakázce' => [['subject_type' => 'job', 'person_id' => 'novák'], 'memories_subject_check'],
    'zakázka u paměti bez vazby' => [['job_id' => 'koupelna'], 'memories_subject_check'],
    'paměť o zakázce bez zakázky' => [['subject_type' => 'job'], 'memories_subject_check'],
    'člen u paměti bez vazby' => [['user_id' => 'franta'], 'memories_subject_check'],
    'paměť o řemeslníkovi bez člena' => [['subject_type' => 'tradesman'], 'memories_subject_check'],
    'držená paměť bez textu' => [['text' => null], 'memories_text_check'],
    'držená paměť s prázdným textem' => [['text' => '  '], 'memories_text_check'],
]);

it('paměť opraví nejvýš jedna nová paměť', function () {
    $a = Companies::create('Hájek podlahy');
    $old = Memories::id(Memories::remember($a, 'Zvonit dvakrát.'));
    CompanyActions::run($a, new InsertRow('memories', Memories::row($a, ['supersedes_id' => $old])));

    expect(fn () => CompanyActions::run($a, new InsertRow('memories', Memories::row($a, ['supersedes_id' => $old]))))->toThrow(QueryException::class, 'memories_company_id_supersedes_id_unique')
        ->and(Memories::count($a))->toBe(2);
});

it('kostra zapomenuté paměti textu nepotřebuje', function () {
    $a = Companies::create('Hájek podlahy');

    CompanyActions::run($a, new InsertRow('memories', Memories::row($a, ['text' => null, 'forgotten_at' => now()])));

    expect(Memories::count($a))->toBe(1);
});
