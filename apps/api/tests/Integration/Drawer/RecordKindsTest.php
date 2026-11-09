<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Drawer\DrawerServiceProvider;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;

/*
 * Registr druhů záznamů a jejich typy (#842) nad testovacím druhem: skutečné druhy přijdou
 * v #862 a obecné čtení v #843. Testovací druh čte lidi, aby hledání a stránkování běžely nad
 * skutečnou tabulkou; registruje se jen tagem, jádro o něm neví.
 */

uses(CleanDatabase::class);

final class ProbeRecordKind implements RecordKind
{
    /** Kolikrát se četl celý záznam: odmítnutá adresa nesmí načíst nic. */
    public static int $reads = 0;

    public function name(): string
    {
        return 'probe';
    }

    public function section(): string
    {
        return 'people';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            'person_kind' => FilterSchema::oneOf(['individual', 'organization'], 'Osoba, nebo firma.'),
            'person_id' => FilterSchema::reference('Člověk.'),
            'created_from' => FilterSchema::date('Vznik od.'),
        ]);
    }

    public function search(TextQuery $query, Actor $actor, int $limit): array
    {
        return array_values($query->apply($this->excluded(Person::query(), $actor), ['display_name'])
            ->orderBy('id')->limit($limit)->get()->map($this->row(...))->all());
    }

    /**
     * @throws Rejection
     */
    public function list(RecordQuery $query, Actor $actor): RecordPage
    {
        $people = $this->excluded(Person::query(), $actor);
        if ($query->filter('person_kind') !== null) {
            $people->where('kind', $query->filter('person_kind'));
        }

        return $query->page($people, 'created_at', $this->row(...));
    }

    public function read(RecordAddress $address, Actor $actor): ?array
    {
        self::$reads++;
        $person = $this->excluded(Person::query(), $actor)->find($address->id);

        return $person === null ? null : ['address' => $address->toString(), 'name' => $person->display_name];
    }

    public function measures(): array
    {
        return [];
    }

    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query->whereNotNull('display_name');
    }

    private function row(Person $person): RecordRow
    {
        return new RecordRow(new RecordAddress($this->name(), $person->id), (string) $person->display_name, date: $person->created_at?->toImmutable());
    }
}

/** Registr tak, jak ho dostane obecné čtení, s testovacím druhem přidaným jen registrací. */
function recordKindsWithProbe(): RecordKinds
{
    app()->tag([ProbeRecordKind::class], DrawerServiceProvider::RECORD_KINDS);
    app()->forgetInstance(RecordKinds::class);
    ProbeRecordKind::$reads = 0;

    return app(RecordKinds::class);
}

/**
 * @param  list<string|null>  $names
 */
function companyWithPeople(array $names): Company
{
    $company = Companies::create('Hájek podlahy');
    foreach ($names as $i => $name) {
        People::create($company, $name, '+4207770000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
    }

    return $company;
}

it('registr aplikace se sestaví a nový druh stačí zaregistrovat', function () {
    $before = app(RecordKinds::class)->names();
    $kinds = recordKindsWithProbe();

    expect($kinds->names())->toBe([...$before, 'probe'])
        ->and($kinds->get('probe')->filters()->fields())->toBe(['person_kind', 'person_id', 'created_from'])
        ->and($kinds->get('probe')->filters()->toJson())->toContain('"additionalProperties":false', '"person_id":{"type":"string","format":"uuid"');
});

it('řádek hledání nese adresu, kterou registr zpět přečte', function () {
    $company = companyWithPeople(['Jan Dvořák', 'Petr Novák']);
    $actor = Actor::system($company->id);
    $kinds = recordKindsWithProbe();

    [$rows, $read] = CompanyContext::run($company->id, function () use ($kinds, $actor) {
        $rows = $kinds->get('probe')->search(new TextQuery('  dvorak '), $actor, 5);

        return [$rows, $kinds->read($rows[0]->toArray()['address'], $actor)];
    });

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->kind)->toBe('probe')
        ->and($rows[0]->toArray())->toMatchArray(['kind' => 'probe', 'title' => 'Jan Dvořák', 'subtitle' => null])
        ->and($rows[0]->toArray()['address'])->toBe('probe/'.$rows[0]->address->id)
        ->and($read)->toBe(['address' => $rows[0]->address->toString(), 'name' => 'Jan Dvořák']);
});

it('adresa druhu, který registr nezná, je odmítnutí s povolenými druhy a nic nenačte', function () {
    $company = companyWithPeople(['Jan Dvořák']);
    $kinds = recordKindsWithProbe();
    $read = fn (string $address) => fn () => CompanyContext::run($company->id, fn () => $kinds->read($address, Actor::system($company->id)));

    $rejection = null;
    try {
        $read('invoices/'.Str::uuid7())();
    } catch (Rejection $e) {
        $rejection = $e;
    }

    expect($rejection?->reasonCode)->toBe('unknown_record_kind')
        ->and($rejection?->getMessage())->toContain('invoices', 'Povolené druhy: '.implode(', ', $kinds->names()).'.')
        ->and($rejection?->data)->toBe(['kinds' => $kinds->names()]);

    foreach (['probe', 'probe/123', 'Probe/'.Str::uuid7(), 'probe/'.Str::uuid7().'/x'] as $malformed) {
        expect($read($malformed))->toThrow(Rejection::class, 'druh/uuid');
    }

    expect(ProbeRecordKind::$reads)->toBe(0);
});

it('čtení záznamu, který ve firmě není nebo ho druh vyřazuje, vrátí null', function () {
    $company = companyWithPeople(['Jan Dvořák', null]);
    $kinds = recordKindsWithProbe();
    $unnamed = CompanyContext::run($company->id, fn () => Person::query()->whereNull('display_name')->firstOrFail()->id);

    $read = fn (string $id) => CompanyContext::run($company->id, fn () => $kinds->read("probe/{$id}", Actor::system($company->id)));

    expect($read((string) Str::uuid7()))->toBeNull()
        ->and($read($unnamed))->toBeNull()
        ->and(ProbeRecordKind::$reads)->toBe(2);
});

it('výpis s filtrem mimo schéma druhu je odmítnutí, které říká povolená pole', function (array $filters) {
    /** @var array<string, mixed> $filters */
    $kind = recordKindsWithProbe()->get('probe');

    $rejection = null;
    try {
        RecordQuery::of($kind, $filters);
    } catch (Rejection $e) {
        $rejection = $e;
    }

    expect($rejection?->reasonCode)->toBe('invalid_record_filter')
        ->and($rejection?->getMessage())->toContain('probe', 'Povolená pole: person_kind, person_id, created_from.')
        ->and($rejection?->data)->toBe(['kind' => 'probe', 'fields' => ['person_kind', 'person_id', 'created_from']]);
})->with([
    'pole, které druh nemá' => [['status' => 'open']],
    'hodnota mimo výčet' => [['person_kind' => 'robot']],
    'odkaz, který není uuid' => [['person_id' => 'Novák']],
    'den, který není datum' => [['created_from' => 'loni']],
    'jiný typ' => [['person_kind' => 5]],
]);

it('výpis filtruje podle schématu a limit drží v mezích', function () {
    $company = companyWithPeople(['Jan Dvořák', 'Petr Novák']);
    $kind = recordKindsWithProbe()->get('probe');
    $list = function (array $filters) use ($company, $kind): RecordPage {
        /** @var array<string, mixed> $filters */
        return CompanyContext::run($company->id, fn () => $kind->list(RecordQuery::of($kind, $filters), Actor::system($company->id)));
    };

    expect($list(['person_kind' => 'individual'])->count)->toBe(2)
        ->and($list(['person_kind' => 'organization'])->toArray())->toBe(['items' => [], 'count' => 0, 'next_cursor' => null])
        ->and($list(['person_id' => (string) Str::uuid7(), 'created_from' => '2026-11-09'])->count)->toBe(2)
        ->and(RecordQuery::of($kind)->limit)->toBe(RecordQuery::DEFAULT_LIMIT)
        ->and(RecordQuery::of($kind, limit: 0)->limit)->toBe(1)
        ->and(RecordQuery::of($kind, limit: 1000)->limit)->toBe(RecordQuery::MAX_LIMIT);
});

it('kurzor a limit stránkují deterministicky: stejné pořadí, žádné duplicity ani mezery', function (bool $newestFirst) {
    // Lidé vzniknou ve stejné vteřině, takže pořadí drží až klíč.
    $company = companyWithPeople(['Adam', 'Bedřich', 'Cyril', 'David', 'Emil']);
    $kind = recordKindsWithProbe()->get('probe');
    $actor = Actor::system($company->id);

    $walk = function () use ($company, $kind, $actor, $newestFirst): array {
        $titles = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = CompanyContext::run($company->id, fn () => $kind->list(RecordQuery::of($kind, newestFirst: $newestFirst, limit: 2, cursor: $cursor), $actor));
            expect($page->count)->toBe(5)->and(count($page->items))->toBeLessThanOrEqual(2);
            $titles = [...$titles, ...array_map(fn (RecordRow $row) => $row->title, $page->items)];
            $cursor = $page->nextCursor;
        } while ($cursor !== null && ++$pages < 10);

        return $titles;
    };

    $first = $walk();
    $whole = CompanyContext::run($company->id, fn () => $kind->list(RecordQuery::of($kind, newestFirst: $newestFirst, limit: 5), $actor));
    $sorted = $first;
    sort($sorted);

    expect($sorted)->toBe(['Adam', 'Bedřich', 'Cyril', 'David', 'Emil'])
        ->and($walk())->toBe($first)
        ->and(array_map(fn (RecordRow $row) => $row->title, $whole->items))->toBe($first)
        ->and($whole->nextCursor)->toBeNull();
})->with(['od nejnovějšího' => [true], 'od nejstaršího' => [false]]);

it('kurzor, který není z předchozí stránky, je odmítnutí', function (string $cursor) {
    $company = companyWithPeople(['Adam']);
    $kind = recordKindsWithProbe()->get('probe');

    expect(fn () => CompanyContext::run($company->id, fn () => $kind->list(RecordQuery::of($kind, cursor: $cursor), Actor::system($company->id))))
        ->toThrow(Rejection::class, 'Kurzor není z předchozí stránky');
})->with(['nesmysl' => ['???'], 'jiný tvar' => [base64_encode('{"a":1}')], 'prázdný' => ['']]);

it('adresa záznamu drží tvar druh/uuid', function () {
    $id = (string) Str::uuid7();

    expect(RecordAddress::parse(' probe/'.strtoupper($id).' ')->toString())->toBe("probe/{$id}")
        ->and(fn () => new RecordAddress('Probe', $id))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RecordAddress('probe', 'x'))->toThrow(InvalidArgumentException::class);
});
