<?php

use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\DefinerOnlyTables;
use Tests\Support\Queue\CountMemberships;
use Tests\Support\TechnicalLogs;

uses(CleanDatabase::class);

// Úklid před testem i po něm dělá trait CleanDatabase sám (Laravel volá
// setUpCleanDatabase a tearDownCleanDatabase); tearDown se zaregistruje jen
// po úspěšném setUp, takže po selhání pojistky se nic nemaže.
beforeEach(fn () => CountMemberships::$results = []);

it('po commitu nezůstane kontext firmy na spojení', function () {
    [$a] = Companies::two();
    Companies::addMember($a, Companies::user());

    expect(DB::transactionLevel())->toBe(0)
        ->and(DB::scalar("select current_setting('app.company_id', true)"))->toBeIn(['', null])
        ->and(DB::table('memberships')->count())->toBe(0);
});

it('úlohy dvou firem po sobě na stejném spojení se nevidí', function () {
    [$a, $b] = Companies::two();
    Companies::addMember($a, Companies::user());
    Companies::addMember($a, Companies::user());
    Companies::addMember($b, Companies::user());

    config(['queue.default' => 'sync']);
    dispatch(new CountMemberships($a->id));
    dispatch(new CountMemberships($b->id));
    dispatch(new CountMemberships($a->id));

    expect(CountMemberships::$results)->toBe([
        [$a->id, ['eloquent' => 2, 'sql' => 2]],
        [$b->id, ['eloquent' => 1, 'sql' => 1]],
        [$a->id, ['eloquent' => 2, 'sql' => 2]],
    ])->and(CompanyContext::current())->toBeNull()
        ->and(DB::scalar("select current_setting('app.company_id', true)"))->toBeIn(['', null]);
});

it('Eloquent filtruje podle firmy sám, nezávisle na RLS (první vrstva)', function () {
    [$a] = Companies::two();

    $inContext = CompanyContext::run($a->id, fn () => Membership::query()->toBase());
    $withoutContext = Membership::query()->toBase();

    expect($inContext->toSql())->toContain('"memberships"."company_id" = ?')
        ->and($inContext->getBindings())->toBe([$a->id])
        ->and($withoutContext->toSql())->toContain('false');
});

it('model jiné firmy nejde v cizím kontextu změnit ani smazat', function () {
    [$a, $b] = Companies::two();
    Companies::addMember($a, Companies::user());
    $membership = CompanyContext::run($a->id, fn () => Membership::query()->firstOrFail());

    expect(fn () => CompanyContext::run($b->id, fn () => $membership->update(['role' => 'member'])))->toThrow(LogicException::class)
        ->and(fn () => CompanyContext::run($b->id, fn () => $membership->delete()))->toThrow(LogicException::class)
        ->and(fn () => $membership->update(['role' => 'member']))->toThrow(LogicException::class);
});

it('firmu nejde v cizím kontextu změnit ani smazat', function () {
    [$a, $b] = Companies::two();
    $companyB = CompanyContext::run($b->id, fn () => Company::query()->findOrFail($b->id));

    expect(fn () => CompanyContext::run($a->id, fn () => $companyB->update(['name' => 'Přepsáno'])))->toThrow(LogicException::class)
        ->and(fn () => CompanyContext::run($a->id, fn () => $companyB->delete()))->toThrow(LogicException::class);
});

it('ID firmy v kontextu nezáleží na velikosti písmen', function () {
    [$a] = Companies::two();
    Companies::addMember($a, Companies::user());

    expect(CompanyContext::run(strtoupper($a->id), fn () => Membership::query()->count()))->toBe(1)
        ->and(CompanyContext::run(strtoupper($a->id), fn () => CompanyContext::current()))->toBe(strtolower($a->id))
        ->and(fn () => CompanyContext::run('neni-uuid', fn () => null))->toThrow(InvalidArgumentException::class);
});

it('model načtený bez company_id nejde změnit, chyba to řekne', function () {
    [$a] = Companies::two();
    Companies::addMember($a, Companies::user());

    expect(fn () => CompanyContext::run($a->id, fn () => Membership::query()->select(['id', 'role'])->firstOrFail()->update(['role' => 'member'])))
        ->toThrow(LogicException::class, 'bez company_id');
});

it('každý model nad tabulkou s company_id používá BelongsToCompany (kromě technických logů)', function () {
    // Technický log není doménový model (ADR 0035): firmu nebere z modelu, ale z kontextu
    // při zápisu, a měnit ho aplikace nesmí. Firmy odděluje jen RLS (CompanyTable::enableLogRls),
    // její tvar ověřuje test politik v CompanyIsolationTest.
    // Model nad tabulkou, kterou aplikace nevidí (jen funkce SECURITY DEFINER), slouží jen retenčnímu mazání
    // pod retenční rolí: kontext firmy nemá a mít nemůže ({@see DefinerOnlyTables}).
    $missing = [];
    $exceptions = [];
    $definerOnly = [];

    foreach (PhpFiles::classesUnder('app') as $class) {
        if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        $table = (new $class)->getTable();
        if (in_array($table, TechnicalLogs::TABLES, true)) {
            $exceptions[] = $table;
        } elseif (array_key_exists($table, DefinerOnlyTables::TABLES)) {
            $definerOnly[] = $table;
        } elseif (Schema::hasColumn($table, 'company_id') && ! in_array(BelongsToCompany::class, class_uses_recursive($class), true)) {
            $missing[] = $class;
        }
    }

    expect($missing)->toBe([])
        ->and($exceptions)->toBe(TechnicalLogs::TABLES, 'výjimka míří na tabulku, nad kterou už žádný model není')
        ->and($definerOnly)->toBe(array_keys(DefinerOnlyTables::TABLES), 'výjimka míří na tabulku, nad kterou už žádný model není');
});
