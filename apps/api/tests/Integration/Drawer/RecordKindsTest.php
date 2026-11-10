<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Drawer\DrawerServiceProvider;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Mention;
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
 * skutečnou tabulkou; registruje se jen tagem, jádro o něm neví. Hranici `excluded()` (lidé
 * beze jména a „Utajený“) sám nikde nevolá: že platí, je práce registru.
 */

uses(CleanDatabase::class);

/**
 * @implements RecordKind<Person>
 */
final class ProbeRecordKind implements RecordKind
{
    /** Kolikrát se četl celý záznam: odmítnutá adresa nesmí načíst nic. */
    public static int $reads = 0;

    /** Řadit výpis podle výrazu místo sloupce `created_at`: jméno, u Cyrila a Davida chybí. */
    public static bool $byName = false;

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
            ...FilterSchema::period('Vznik záznamu'),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return Person::query();
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        return $query->top($this->filtered($text->apply($records, ['display_name']), $query)->orderBy('display_name')->orderBy('id'), $this->row(...));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return self::$byName
            ? $query->page($this->filtered($records, $query), $this->row(...), 'sort_name', "case when persons.display_name in ('Cyril', 'David') then null else persons.display_name end")
            : $query->page($this->filtered($records, $query), $this->row(...));
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        self::$reads++;
        $person = $records->find($address->id);

        return $person === null ? null : ['address' => $address->toString(), 'name' => $person->display_name];
    }

    public function rowAt(Builder $records, RecordAddress $address): ?RecordRow
    {
        $person = $records->find($address->id);

        return $person === null ? null : $this->row($person);
    }

    public function measures(): array
    {
        return [];
    }

    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query->whereNotNull('display_name')->where('display_name', '!=', 'Utajený');
    }

    /**
     * @param  Builder<Person>  $records
     * @return Builder<Person>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        return $query->filter('person_kind') === null ? $records : $records->where('kind', $query->filter('person_kind'));
    }

    private function row(Person $person): RecordRow
    {
        return new RecordRow(new RecordAddress($this->name(), $person->id), (string) $person->display_name, new Mention((string) $person->display_name), date: $person->created_at?->toImmutable());
    }
}

/** Registr tak, jak ho dostane obecné čtení, s testovacím druhem přidaným jen registrací. */
function recordKindsWithProbe(): RecordKinds
{
    app()->tag([ProbeRecordKind::class], DrawerServiceProvider::RECORD_KINDS);
    app()->forgetInstance(RecordKinds::class);
    ProbeRecordKind::$reads = 0;
    ProbeRecordKind::$byName = false;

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

/**
 * Jména ze všech stránek výpisu po dvou, jak jdou za sebou.
 *
 * @param  array<string, mixed>  $filters
 * @return list<string>
 */
function walkProbePages(RecordKinds $kinds, Company $company, bool $newestFirst, array $filters = []): array
{
    $titles = [];
    $cursor = null;
    $pages = 0;
    do {
        $page = CompanyContext::run($company->id, fn () => $kinds->list($kinds->query('probe', $filters, $newestFirst, 2, $cursor), Actor::system($company->id)));
        expect(count($page->items))->toBeLessThanOrEqual(2);
        $titles = [...$titles, ...array_map(fn (RecordRow $row) => $row->title, $page->items)];
        $cursor = $page->nextCursor;
    } while ($cursor !== null && ++$pages < 10);

    return $titles;
}

function base64Url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

it('registr aplikace se sestaví a nový druh stačí zaregistrovat', function () {
    $before = app(RecordKinds::class)->names();
    $kinds = recordKindsWithProbe();

    expect($kinds->names())->toBe([...$before, 'probe'])
        ->and($kinds->get('probe')->filters()->fields())->toBe(['person_kind', 'person_id', 'from', 'to'])
        ->and($kinds->get('probe')->filters()->toJson())->toContain('"additionalProperties":false', '"person_id":{"type":"string","format":"uuid"');
});

it('řádek hledání nese adresu, kterou registr zpět přečte', function () {
    $company = companyWithPeople(['Jan Dvořák', 'Petr Novák']);
    $actor = Actor::system($company->id);
    $kinds = recordKindsWithProbe();

    [$found, $read] = CompanyContext::run($company->id, function () use ($kinds, $actor) {
        $found = $kinds->search(new TextQuery('  dvorak '), $kinds->query('probe', limit: 5), $actor);

        return [$found, $kinds->read($found->items[0]->toArray()['address'], $actor)];
    });
    $row = $found->items[0];

    expect($found->count)->toBe(1)
        ->and($row->kind)->toBe('probe')
        ->and($row->toArray())->toMatchArray(['kind' => 'probe', 'title' => 'Jan Dvořák', 'subtitle' => null])
        ->and($row->toArray()['address'])->toBe('probe/'.$row->address->id)
        ->and($read)->toBe(['address' => $row->address->toString(), 'name' => 'Jan Dvořák']);
});

it('hledání bere filtry, vrátí nejvýš limit řádků a počet všech shod', function () {
    $company = companyWithPeople(['Jan Novák', 'Petr Novák', 'Adam Novák', 'Jan Dvořák']);
    $kinds = recordKindsWithProbe();
    $search = fn (array $filters, int $limit) => CompanyContext::run($company->id, fn () => $kinds->search(new TextQuery('novak'), $kinds->query('probe', $filters, limit: $limit), Actor::system($company->id)));

    $cut = $search([], 2);

    expect(array_map(fn (RecordRow $row) => $row->title, $cut->items))->toBe(['Adam Novák', 'Jan Novák'])
        ->and($cut->count)->toBe(3)
        ->and($cut->nextCursor)->toBeNull()
        ->and($search(['person_kind' => 'individual'], 5)->count)->toBe(3)
        ->and($search(['person_kind' => 'organization'], 5)->toArray())->toBe(['items' => [], 'count' => 0, 'next_cursor' => null]);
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

    expect(fn () => $kinds->query('invoices'))->toThrow(Rejection::class, 'Povolené druhy: ')
        ->and(ProbeRecordKind::$reads)->toBe(0);
});

it('registr bez druhů neslibuje povolené druhy', function () {
    expect(fn () => (new RecordKinds([]))->query('invoices'))->toThrow(Rejection::class, 'Žádné druhy záznamů zatím nejsou.');
});

it('pevnou hranici druhu přidá registr: vyřazený záznam se nenajde, nevypíše ani nepřečte', function () {
    // Člověka beze jména text nenajde nikdy, proto je tu i vyřazený se jménem.
    $company = companyWithPeople(['Jan Dvořák', null, 'Utajený']);
    $kinds = recordKindsWithProbe();
    $actor = Actor::system($company->id);
    $unnamed = CompanyContext::run($company->id, fn () => Person::query()->whereNull('display_name')->firstOrFail()->id);

    [$found, $listed, $missing, $excluded] = CompanyContext::run($company->id, fn () => [
        $kinds->search(new TextQuery('utajeny'), $kinds->query('probe'), $actor),
        $kinds->list($kinds->query('probe'), $actor),
        $kinds->read('probe/'.Str::uuid7(), $actor),
        $kinds->read("probe/{$unnamed}", $actor),
    ]);

    expect($found->toArray())->toBe(['items' => [], 'count' => 0, 'next_cursor' => null])
        ->and($listed->count)->toBe(1)
        ->and(array_map(fn (RecordRow $row) => $row->title, $listed->items))->toBe(['Jan Dvořák'])
        ->and($missing)->toBeNull()
        ->and($excluded)->toBeNull()
        ->and(ProbeRecordKind::$reads)->toBe(2);
});

it('řádek podle adresy je řádek z výpisu; vyřazený ani neexistující záznam řádek nemá a špatná adresa je odmítnutí', function () {
    $company = companyWithPeople(['Jan Dvořák', 'Utajený']);
    $kinds = recordKindsWithProbe();
    $actor = Actor::system($company->id);
    $hidden = CompanyContext::run($company->id, fn () => Person::query()->where('display_name', 'Utajený')->firstOrFail()->id);
    $row = fn (string $address) => CompanyContext::run($company->id, fn () => $kinds->row($address, $actor));
    $listed = CompanyContext::run($company->id, fn () => $kinds->list($kinds->query('probe'), $actor))->items[0];

    expect($row($listed->address->toString()))->toEqual($listed)
        ->and($row($listed->address->toString())?->mention->in())->toBe('Jan Dvořák')
        ->and($row("probe/{$hidden}"))->toBeNull()
        ->and($row('probe/'.Str::uuid7()))->toBeNull()
        ->and(fn () => $row('invoices/'.Str::uuid7()))->toThrow(Rejection::class, 'Povolené druhy: ')
        ->and(fn () => $row('probe/123'))->toThrow(Rejection::class, 'druh/uuid');
});

it('záznamy jdou číst jen v kontextu firmy aktéra', function () {
    [$a, $b] = Companies::two();
    $id = People::create($a, 'Jan Dvořák', '+420777000001');
    $kinds = recordKindsWithProbe();

    expect(fn () => CompanyContext::run($b->id, fn () => $kinds->read("probe/{$id}", Actor::system($a->id))))->toThrow(LogicException::class, 'firmy aktéra')
        ->and(fn () => CompanyContext::run($b->id, fn () => $kinds->list($kinds->query('probe'), Actor::system($a->id))))->toThrow(LogicException::class, 'firmy aktéra')
        ->and(fn () => CompanyContext::run($b->id, fn () => $kinds->search(new TextQuery('dvorak'), $kinds->query('probe'), Actor::system($a->id))))->toThrow(LogicException::class, 'firmy aktéra')
        ->and(fn () => CompanyContext::run($b->id, fn () => $kinds->row("probe/{$id}", Actor::system($a->id))))->toThrow(LogicException::class, 'firmy aktéra')
        ->and(fn () => $kinds->read("probe/{$id}", Actor::system($a->id)))->toThrow(LogicException::class)
        ->and(ProbeRecordKind::$reads)->toBe(0);
});

it('výpis s filtrem mimo schéma druhu je odmítnutí, které říká povolená pole', function (array $filters) {
    $kinds = recordKindsWithProbe();

    $rejection = null;
    try {
        $kinds->query('probe', $filters);
    } catch (Rejection $e) {
        $rejection = $e;
    }

    expect($rejection?->reasonCode)->toBe('invalid_record_filter')
        ->and($rejection?->getMessage())->toContain('probe', 'Povolená pole: person_kind, person_id, from, to.')
        ->and($rejection?->data)->toBe(['kind' => 'probe', 'fields' => ['person_kind', 'person_id', 'from', 'to']]);
})->with([
    'pole, které druh nemá' => [['status' => 'open']],
    'hodnota mimo výčet' => [['person_kind' => 'robot']],
    'odkaz, který není uuid' => [['person_id' => 'Novák']],
    'den, který není datum' => [['from' => 'loni']],
    'jiný typ' => [['person_kind' => 5]],
]);

it('výpis filtruje podle schématu a limit drží v mezích', function () {
    $company = companyWithPeople(['Jan Dvořák', 'Petr Novák']);
    $kinds = recordKindsWithProbe();
    $list = fn (array $filters) => CompanyContext::run($company->id, fn () => $kinds->list($kinds->query('probe', $filters), Actor::system($company->id)));

    expect($list(['person_kind' => 'individual'])->count)->toBe(2)
        ->and($list(['person_kind' => 'organization'])->toArray())->toBe(['items' => [], 'count' => 0, 'next_cursor' => null])
        ->and($list(['person_id' => (string) Str::uuid7(), 'from' => '2026-11-09', 'to' => '2026-11-10'])->count)->toBe(2)
        ->and($kinds->query('probe')->limit)->toBe(RecordQuery::DEFAULT_LIMIT)
        ->and($kinds->query('probe', limit: 0)->limit)->toBe(1)
        ->and($kinds->query('probe', limit: 1000)->limit)->toBe(RecordQuery::MAX_LIMIT);
});

it('kurzor a limit stránkují deterministicky: stejné pořadí, žádné duplicity ani mezery', function () {
    // Lidé vzniknou ve stejné vteřině, takže pořadí drží až klíč.
    $company = companyWithPeople(['Adam', 'Bedřich', 'Cyril', 'David', 'Emil']);
    $kinds = recordKindsWithProbe();

    $newest = walkProbePages($kinds, $company, true);
    $oldest = walkProbePages($kinds, $company, false);
    $whole = CompanyContext::run($company->id, fn () => $kinds->list($kinds->query('probe', limit: 5), Actor::system($company->id)));
    $sorted = $newest;
    sort($sorted);

    expect($sorted)->toBe(['Adam', 'Bedřich', 'Cyril', 'David', 'Emil'])
        ->and(walkProbePages($kinds, $company, true))->toBe($newest)
        ->and($newest)->toBe(array_reverse($oldest))
        ->and(array_map(fn (RecordRow $row) => $row->title, $whole->items))->toBe($newest)
        ->and($whole->count)->toBe(5)
        ->and($whole->nextCursor)->toBeNull();
});

it('stránkuje i podle výrazu z kódu druhu a záznamy bez hodnoty nevynechá', function () {
    $company = companyWithPeople(['Adam', 'Bedřich', 'Cyril', 'David', 'Emil']);
    $kinds = recordKindsWithProbe();
    ProbeRecordKind::$byName = true;

    $newest = walkProbePages($kinds, $company, true);
    $oldest = walkProbePages($kinds, $company, false);
    $unnamed = array_slice($oldest, 3);
    sort($unnamed);

    // Postgres řadí null jako největší hodnotu: vzestupně jsou Cyril a David poslední.
    expect(array_slice($oldest, 0, 3))->toBe(['Adam', 'Bedřich', 'Emil'])
        ->and($unnamed)->toBe(['Cyril', 'David'])
        ->and($newest)->toBe(array_reverse($oldest));
});

it('kurzor, který není z předchozí stránky tohoto dotazu, je odmítnutí', function () {
    $company = companyWithPeople(['Adam', 'Bedřich', 'Cyril']);
    $kinds = recordKindsWithProbe();
    $actor = Actor::system($company->id);
    $list = fn (?string $cursor, array $filters = [], bool $newestFirst = true) => CompanyContext::run($company->id, fn () => $kinds->list($kinds->query('probe', $filters, $newestFirst, 1, $cursor), $actor));

    $cursor = $list(null)->nextCursor;
    [$payload, $signature] = explode('.', (string) $cursor);
    $foreign = base64Url((string) json_encode(['2026-11-09 10:00:00+00', (string) Str::uuid7()]));
    $notUuid = base64Url((string) json_encode(["2026-11-09' or true --", 'x']));

    // Počet je i na další stránce za celý dotaz, ne za zbytek za kurzorem.
    expect($cursor)->not->toBeNull()
        ->and($list($cursor)->items)->toHaveCount(1)
        ->and($list($cursor)->count)->toBe(3);

    $rejected = [
        'nesmysl' => fn () => $list('???'),
        'prázdný' => fn () => $list(''),
        'jen obsah bez podpisu' => fn () => $list($payload),
        'cizí obsah pod původním podpisem' => fn () => $list("{$foreign}.{$signature}"),
        'cizí obsah podepsaný cizím klíčem' => fn () => $list($foreign.'.'.base64Url(hash_hmac('sha256', $foreign, 'cizí klíč', true))),
        'obsah, který není čas a uuid' => fn () => $list("{$notUuid}.{$signature}"),
        'kurzor z dotazu s jiným filtrem' => fn () => $list($cursor, ['person_kind' => 'individual']),
        'kurzor z dotazu s opačným směrem' => fn () => $list($cursor, [], false),
    ];

    foreach ($rejected as $case => $call) {
        expect($call)->toThrow(Rejection::class, 'Kurzor není z předchozí stránky tohoto dotazu', $case);
    }

    // Kurzor jednoho druhu neplatí pro stejný dotaz na jiný druh.
    expect(fn () => RecordQuery::of('other', new FilterSchema, limit: 1, cursor: $cursor)->position('created_at'))->toThrow(Rejection::class, 'Kurzor není z předchozí stránky tohoto dotazu')
        ->and(RecordQuery::of('probe', new FilterSchema, limit: 1, cursor: $cursor)->position('created_at'))->toBeArray();

    ProbeRecordKind::$byName = true;
    expect(fn () => $list($cursor))->toThrow(Rejection::class, 'Kurzor není z předchozí stránky tohoto dotazu');
});

it('kurzor jde složit jen za řádkem s klíčem UUID', function () {
    $query = recordKindsWithProbe()->query('probe');

    expect(fn () => $query->cursorAfter('2026-11-09 10:00:00+00', 'x', 'created_at'))->toThrow(LogicException::class, 'klíčem UUID')
        ->and($query->cursorAfter(null, (string) Str::uuid7(), 'created_at'))->toContain('.');
});

it('adresa záznamu drží tvar druh/uuid', function () {
    $id = (string) Str::uuid7();

    expect(RecordAddress::parse(' probe/'.strtoupper($id).' ')->toString())->toBe("probe/{$id}")
        ->and(fn () => new RecordAddress('Probe', $id))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RecordAddress('probe', 'x'))->toThrow(InvalidArgumentException::class);
});
