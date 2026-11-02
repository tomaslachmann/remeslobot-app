<?php

use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Models\User;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Joby\SpocitejClenstvi;
use Tests\Support\TechnickeLogy;

uses(CistaDatabaze::class);

// Úklid před testem i po něm dělá trait CistaDatabaze sám (Laravel volá
// setUpCistaDatabaze a tearDownCistaDatabaze); tearDown se zaregistruje jen
// po úspěšném setUp, takže po selhání pojistky se nic nemaže.
beforeEach(fn () => SpocitejClenstvi::$vysledky = []);

it('po commitu nezůstane kontext firmy na spojení', function () {
    [$a] = Firmy::dve();
    Firmy::clen($a, User::factory()->create());

    expect(DB::transactionLevel())->toBe(0)
        ->and(DB::scalar("select current_setting('app.company_id', true)"))->toBeIn(['', null])
        ->and(DB::table('memberships')->count())->toBe(0);
});

it('úlohy dvou firem po sobě na stejném spojení se nevidí', function () {
    [$a, $b] = Firmy::dve();
    Firmy::clen($a, User::factory()->create());
    Firmy::clen($a, User::factory()->create());
    Firmy::clen($b, User::factory()->create());

    config(['queue.default' => 'sync']);
    dispatch(new SpocitejClenstvi($a->id));
    dispatch(new SpocitejClenstvi($b->id));
    dispatch(new SpocitejClenstvi($a->id));

    expect(SpocitejClenstvi::$vysledky)->toBe([
        [$a->id, ['eloquent' => 2, 'sql' => 2]],
        [$b->id, ['eloquent' => 1, 'sql' => 1]],
        [$a->id, ['eloquent' => 2, 'sql' => 2]],
    ])->and(CompanyContext::current())->toBeNull()
        ->and(DB::scalar("select current_setting('app.company_id', true)"))->toBeIn(['', null]);
});

it('Eloquent filtruje podle firmy sám, nezávisle na RLS (první vrstva)', function () {
    [$a] = Firmy::dve();

    $vKontextu = CompanyContext::run($a->id, fn () => Membership::query()->toBase());
    $bezKontextu = Membership::query()->toBase();

    expect($vKontextu->toSql())->toContain('"memberships"."company_id" = ?')
        ->and($vKontextu->getBindings())->toBe([$a->id])
        ->and($bezKontextu->toSql())->toContain('false');
});

it('model jiné firmy nejde v cizím kontextu změnit ani smazat', function () {
    [$a, $b] = Firmy::dve();
    Firmy::clen($a, User::factory()->create());
    $clenstvi = CompanyContext::run($a->id, fn () => Membership::query()->firstOrFail());

    expect(fn () => CompanyContext::run($b->id, fn () => $clenstvi->update(['role' => 'member'])))->toThrow(LogicException::class)
        ->and(fn () => CompanyContext::run($b->id, fn () => $clenstvi->delete()))->toThrow(LogicException::class)
        ->and(fn () => $clenstvi->update(['role' => 'member']))->toThrow(LogicException::class);
});

it('firmu nejde v cizím kontextu změnit ani smazat', function () {
    [$a, $b] = Firmy::dve();
    $firmaB = CompanyContext::run($b->id, fn () => Company::query()->findOrFail($b->id));

    expect(fn () => CompanyContext::run($a->id, fn () => $firmaB->update(['name' => 'Přepsáno'])))->toThrow(LogicException::class)
        ->and(fn () => CompanyContext::run($a->id, fn () => $firmaB->delete()))->toThrow(LogicException::class);
});

it('ID firmy v kontextu nezáleží na velikosti písmen', function () {
    [$a] = Firmy::dve();
    Firmy::clen($a, User::factory()->create());

    expect(CompanyContext::run(strtoupper($a->id), fn () => Membership::query()->count()))->toBe(1)
        ->and(CompanyContext::run(strtoupper($a->id), fn () => CompanyContext::current()))->toBe(strtolower($a->id))
        ->and(fn () => CompanyContext::run('neni-uuid', fn () => null))->toThrow(InvalidArgumentException::class);
});

it('model načtený bez company_id nejde změnit, chyba to řekne', function () {
    [$a] = Firmy::dve();
    Firmy::clen($a, User::factory()->create());

    expect(fn () => CompanyContext::run($a->id, fn () => Membership::query()->select(['id', 'role'])->firstOrFail()->update(['role' => 'member'])))
        ->toThrow(LogicException::class, 'bez company_id');
});

it('každý model nad tabulkou s company_id používá BelongsToCompany (kromě technických logů)', function () {
    // Technický log není doménový model (ADR 0035): firmu nebere z modelu, ale z kontextu
    // při zápisu, a měnit ho aplikace nesmí. Firmy odděluje jen RLS (CompanyTable::enableLogRls),
    // její tvar ověřuje test politik v OddeleniFiremTest.
    $soubory = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    $chybi = [];
    $vyjimky = [];

    foreach ($soubory as $soubor) {
        if ($soubor->getExtension() !== 'php') {
            continue;
        }
        $trida = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($soubor->getRealPath(), strlen(app_path()) + 1));

        if (! class_exists($trida) || ! is_subclass_of($trida, Model::class) || (new ReflectionClass($trida))->isAbstract()) {
            continue;
        }

        $tabulka = (new $trida)->getTable();
        if (in_array($tabulka, TechnickeLogy::TABULKY, true)) {
            $vyjimky[] = $tabulka;
        } elseif (Schema::hasColumn($tabulka, 'company_id') && ! in_array(BelongsToCompany::class, class_uses_recursive($trida), true)) {
            $chybi[] = $trida;
        }
    }

    expect($chybi)->toBe([])
        ->and($vyjimky)->toBe(TechnickeLogy::TABULKY, 'výjimka míří na tabulku, nad kterou už žádný model není');
});
