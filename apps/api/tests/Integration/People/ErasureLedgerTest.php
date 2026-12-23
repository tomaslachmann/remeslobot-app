<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\ErasureSteps;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Database\DatabaseBackup;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PersonalData;

/*
 * Šev 1 (#297): výmaz přežije obnovu databáze ze zálohy. Záloha a obnova jsou skutečné, celá databáze i s ledgerem
 * a logem událostí ({@see DatabaseBackup}); kopie ledgeru leží mimo ni.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | výmaz | řádek ledgeru na vymazaného i každého sloučeného, jen ID a čas; odmítnutý výmaz žádný |
 * | obnova ze zálohy starší než výmaz | `erasures:repeat` výmaz zopakuje se všemi kroky domén, i u sloučeného |
 * | vystavený doklad vymazaného | po zopakování beze změny |
 * | po obnově nikdo opakování nepustil | `erasures:copy` skončí chybou a jednou za hodinu to ohlásí, jen s ID; nic nemaže |
 * | jiný člověk, jiná firma | beze změny |
 * | druhé spuštění, člověk ani firma v záloze nejsou | nic se nestane, úspěch |
 * | výmaz jednoho selže | nahlásí se jen ID, ostatní se vymažou, příkaz skončí chybou |
 * | kopie chybí, nebo je v ní cizí soubor | příkaz skončí chybou, nic se nevymaže |
 * | aplikace mění nebo maže ledger, čte ledger jiné firmy | nejde |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/erasure-ledger-'.Str::uuid7()]);
    [$this->company, $this->other] = Companies::two();
    $this->erase = function (string $personId, ?Company $company = null): void {
        $result = CompanyActions::run($company ?? $this->company, new ErasePerson($personId));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
    $this->ledger = fn (Company $company): array => CompanyContext::run($company->id, fn () => DB::table('erasure_ledger')->pluck('person_id')->all());
    $this->rows = fn (Company $company): array => CompanyContext::run($company->id, fn () => array_map(
        fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(),
        ['persons' => 'persons', 'identifiers' => 'person_identifiers', 'jobs' => 'jobs', 'notebook' => 'notebook_entries'],
    ));
    $this->name = fn (string $personId, ?Company $company = null): ?string => People::load($company ?? $this->company, $personId)['person']->display_name;
});

afterEach(function () {
    DatabaseBackup::drop();
    File::deleteDirectory(config('files.root'));
});

it('výmaz zapíše vymazaného i sloučené, jen ID a čas, a kopie mimo databázi taky', function () {
    $merged = People::create($this->company, 'J. Horáková', '+420777000222');
    $person = People::create($this->company, 'Jana Horáková', '+420777000111');
    People::merge($this->company, $merged, $person);
    $theirs = People::create($this->other, 'Petr Malý', '+420777000333');

    ($this->erase)($person);
    ($this->erase)($theirs, $this->other);
    $this->artisan('erasures:copy')->assertSuccessful();
    $this->artisan('erasures:copy')->expectsOutputToContain('Nově zkopírované záznamy o výmazu: 0.')->assertSuccessful();

    $rows = array_map(fn (object $row) => (array) $row, DB::connection(Connections::RETENTION)->table('erasure_ledger')->get()->all());
    expect(array_unique(array_map(fn (array $row) => implode(',', array_keys($row)), $rows)))->toBe(['company_id,person_id,erased_at'])
        ->and(($this->ledger)($this->company))->toEqualCanonicalizing([$merged, $person])
        ->and(($this->ledger)($this->other))->toBe([$theirs]);
    $files = collect(File::allFiles(config('files.root').'/erasure-ledger'))->mapWithKeys(fn (SplFileInfo $file) => [$file->getRelativePathname() => array_keys(json_decode((string) file_get_contents($file->getPathname()), true))]);
    expect($files->all())->toEqual([
        "{$this->company->id}/{$merged}.json" => ['erased_at'],
        "{$this->company->id}/{$person}.json" => ['erased_at'],
        "{$this->other->id}/{$theirs}.json" => ['erased_at'],
    ]);
});

it('po obnově ze zálohy se výmaz zopakuje se všemi kroky, i u toho, kdo se sloučil až po záloze; doklad zůstane', function () {
    expect(Issuing::issue($this->company, [Issuing::freeRow()])->ok())->toBeTrue();
    $person = CompanyContext::run($this->company->id, fn () => Person::query()->sole()->id);
    $merged = People::create($this->company, 'J. Novák', '+420777000222');
    $job = Jobs::create($this->company, $merged, 'Kuchyň Novák');
    $member = Companies::user();
    Companies::addMember($this->company, $member);
    $note = new AddNotebookEntry('Nákup', 'dřez k Novákovi', null, null, $job, 'conversation');
    expect(CompanyActions::run($this->company, $note, actor: Actor::tradesman($this->company->id, (string) $member->id))->ok())->toBeTrue();
    $neighbour = People::create($this->company, 'Petr Soused', '+420777000333');
    $theirs = People::create($this->other, 'Jan Novák', '+420777000222');
    $documents = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('documents')->get()->map(fn (object $row) => (array) $row)->all());
    $before = $documents();
    $otherBefore = ($this->rows)($this->other);
    DatabaseBackup::take();

    People::merge($this->company, $merged, $person);
    ($this->erase)($person);
    $this->artisan('erasures:copy')->assertSuccessful();
    DatabaseBackup::restore();

    // Obnova vrátila údaje i ledger do stavu před výmazem.
    expect(($this->name)($person))->toBe('Jan Novák')
        ->and(($this->name)($merged))->toBe('J. Novák')
        ->and(($this->ledger)($this->company))->toBe([]);

    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 2, selhalo: 0.')->assertSuccessful();

    $rows = ($this->rows)($this->company);
    expect(PersonalData::found($rows, ['Jan Novák', 'J. Novák', 'Novákovi', '+420777000222']))->toBe([])
        ->and($rows['notebook'])->toBe([])
        ->and(($this->ledger)($this->company))->toEqualCanonicalizing([$person, $merged])
        ->and(($this->name)($neighbour))->toBe('Petr Soused')
        ->and(($this->name)($theirs, $this->other))->toBe('Jan Novák')
        ->and(($this->rows)($this->other))->toEqual($otherBefore)
        ->and($documents())->toEqual($before)
        ->and(PersonalData::found($before, ['Jan Novák']))->toContain('Jan Novák');

    $events = People::events($this->company, '');
    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 0, selhalo: 0.')->assertSuccessful();
    expect(People::events($this->company, ''))->toBe($events);
});

it('zapomenuté opakování po obnově ohlásí kopírování, nic nesmaže a po opakování mlčí', function () {
    $person = People::create($this->company, 'Jana Horáková', '+420777000111');
    People::create($this->company, 'Petr Soused', '+420777000222');
    DatabaseBackup::take();
    ($this->erase)($person);
    $this->artisan('erasures:copy')->assertSuccessful();
    DatabaseBackup::restore();
    Log::spy();

    foreach (range(1, 2) as $minute) {
        $this->artisan('erasures:copy')->expectsOutputToContain('Pusť erasures:repeat.')->assertFailed();
    }

    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => $context === ['person_ids' => [$person]] && PersonalData::found($message, ['Jana Horáková', '+420777000111']) === []);
    expect(($this->name)($person))->toBe('Jana Horáková');
    $this->artisan('erasures:repeat')->assertSuccessful();
    $this->artisan('erasures:copy')->assertSuccessful();
});

it('kdo byl sloučený už v záloze, vymaže se s výsledným jednou', function () {
    $merged = People::create($this->company, 'J. Horáková', '+420777000222');
    $person = People::create($this->company, 'Jana Horáková', '+420777000111');
    People::merge($this->company, $merged, $person);
    DatabaseBackup::take();
    ($this->erase)($person);
    $this->artisan('erasures:copy')->assertSuccessful();
    DatabaseBackup::restore();

    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 1, selhalo: 0.')->assertSuccessful();

    expect(($this->name)($person))->toBeNull()->and(($this->name)($merged))->toBeNull();
});

it('člověka ani firmu, které záloha nezná, přeskočí', function () {
    DatabaseBackup::take();
    ($this->erase)(People::create($this->company, 'Jana Horáková', '+420777000111'));
    $new = Companies::create('Nová firma');
    ($this->erase)(People::create($new, 'Petr Malý', '+420777000222'), $new);
    $this->artisan('erasures:copy')->assertSuccessful();
    DatabaseBackup::restore();

    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 0, selhalo: 0.')->assertSuccessful();
    // Přeskočený člověk není zapomenuté opakování.
    $this->artisan('erasures:copy')->assertSuccessful();
});

it('selhání u jednoho člověka se nahlásí bez osobních údajů a ostatní se vymažou', function () {
    $refused = People::create($this->company, 'Jana Horáková', '+420777000111');
    $second = People::create($this->company, 'Petr Malý', '+420777000222');
    $third = People::create($this->other, 'Eva Tichá', '+420777000333');
    DatabaseBackup::take();
    ($this->erase)($refused);
    ($this->erase)($second);
    ($this->erase)($third, $this->other);
    $this->artisan('erasures:copy')->assertSuccessful();
    DatabaseBackup::restore();
    app()->instance(ErasureSteps::class, new ErasureSteps([new class($refused) implements ErasureStep
    {
        public function __construct(private string $refused) {}

        public function name(): string
        {
            return 'refusing';
        }

        public function erase(ActionContext $context, Person $person, array $personIds): void
        {
            $person->id === $this->refused && throw new Rejection('erasure_refused', 'Krok výmazu odmítl.');
        }
    }]));
    Exceptions::fake();

    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 2, selhalo: 1.')->assertFailed();

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $error) => str_contains($error->getMessage(), $refused) && PersonalData::found($error->getMessage(), ['Jana Horáková', '+420777000111']) === []);
    expect(($this->name)($refused))->toBe('Jana Horáková')
        ->and(($this->name)($second))->toBeNull()
        ->and(($this->name)($third, $this->other))->toBeNull()
        ->and(($this->ledger)($this->company))->toBe([$second]);
});

it('bez kopie ledgeru, nebo s cizím souborem v ní opakování skončí chybou a nic nevymaže', function (Closure $damage, string $message) {
    $person = People::create($this->company, 'Jana Horáková', '+420777000111');
    DatabaseBackup::take();
    ($this->erase)($person);
    $this->artisan('erasures:copy')->assertSuccessful();
    DatabaseBackup::restore();
    $damage(config('files.root').'/erasure-ledger');

    expect(fn () => $this->artisan('erasures:repeat')->run())->toThrow(RuntimeException::class, $message)
        ->and(($this->name)($person))->toBe('Jana Horáková');
})->with([
    'chybí' => [fn (string $root) => File::deleteDirectory($root), 'chybí, výmazy nejde zopakovat'],
    'cizí soubor' => [fn (string $root) => File::put("{$root}/seznam.txt", 'x'), 'cizí soubor'],
]);

it('prázdná kopie není chybějící: bez výmazů opakování projde', function () {
    $this->artisan('erasures:copy')->assertSuccessful();

    $this->artisan('erasures:repeat')->expectsOutputToContain('Zopakované výmazy: 0, selhalo: 0.')->assertSuccessful();
});

it('odmítnutý výmaz do ledgeru nic nezapíše a zapsaný řádek aplikace nezmění ani nesmaže', function () {
    $merged = People::create($this->company, 'J. H.', '+420777000222');
    $person = People::create($this->company, 'Jana Horáková', '+420777000111');
    People::merge($this->company, $merged, $person);

    expect(CompanyActions::run($this->company, new ErasePerson($merged))->ok())->toBeFalse()
        ->and(CompanyActions::run($this->company, new ErasePerson($person), actor: Actor::assistant($this->company->id))->ok())->toBeFalse()
        ->and(($this->ledger)($this->company))->toBe([]);

    ($this->erase)($person);
    foreach (['update erasure_ledger set erased_at = now()', 'delete from erasure_ledger'] as $sql) {
        expect(fn () => CompanyActions::run($this->company, new RunStatement($sql)))->toThrow(QueryException::class, 'permission denied');
    }
    expect(fn () => DB::connection(Connections::RETENTION)->table('erasure_ledger')->delete())->toThrow(QueryException::class, 'permission denied')
        ->and(($this->ledger)($this->other))->toBe([])
        ->and(($this->ledger)($this->company))->toHaveCount(2);
});

it('kopie běží každou minutu sama, opakování výmazů nikdy', function () {
    $commands = collect(app(Schedule::class)->events())->mapWithKeys(fn (Event $event) => [(string) $event->command => $event->expression]);

    expect($commands->first(fn (string $expression, string $command) => str_contains($command, 'erasures:copy')))->toBe('* * * * *')
        ->and($commands->keys()->filter(fn (string $command) => str_contains($command, 'erasures:repeat'))->all())->toBe([]);
});
