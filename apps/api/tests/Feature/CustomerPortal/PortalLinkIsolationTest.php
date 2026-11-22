<?php

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Actions\RevokePortalLink;
use App\Domain\CustomerPortal\Internal\Actions\IssuePortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Izolace firem pro odkazy do portálu (#34, ADR 0038): firma A proti ID firmy B dostane 404, RLS je
 * zapnutá a vynucená, cizí klíče jsou složené a firmu k tokenu najde jen úzká funkce.
 */

/** @return array{job: string, person: string, link: string, token: string} */
function isolatedPortalLink(Company $company): array
{
    $person = People::create($company, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($company, $person);
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $person);

    return ['job' => $job, 'person' => $person, 'token' => $token, 'link' => (string) app(PortalLinks::class)->open($token)?->id];
}

it('cizí zakázce, člověku ani odkazu firma nic nevydá ani neodvolá: 404', function (Closure $action) {
    [$a, $b] = Companies::two();
    $own = isolatedPortalLink($a);
    $foreign = isolatedPortalLink($b);

    expect(fn () => CompanyActions::run($a, $action($own, $foreign)))->toThrow(ModelNotFoundException::class)
        ->and(app(PortalLinks::class)->open($foreign['token'])?->id)->toBe($foreign['link'])
        ->and(CompanyActions::count($a, 'portal_links'))->toBe(1)
        ->and(CompanyActions::count($b, 'portal_links'))->toBe(1);
})->with([
    'vydání k cizí zakázce' => [fn (array $own, array $foreign) => new IssuePortalLink((string) Str::uuid7(), $foreign['job'], $own['person'], hash('sha256', 'a'))],
    'vydání cizímu člověku' => [fn (array $own, array $foreign) => new IssuePortalLink((string) Str::uuid7(), $own['job'], $foreign['person'], hash('sha256', 'b'))],
    'odvolání cizího odkazu' => [fn (array $own, array $foreign) => new RevokePortalLink($foreign['link'])],
]);

it('RLS skryje odkazy cizí firmě i dotazu bez kontextu', function () {
    [$a, $b] = Companies::two();
    isolatedPortalLink($a);
    $rls = DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'portal_links'");

    expect(CompanyActions::count($a, 'portal_links'))->toBe(1)
        ->and(CompanyActions::count($b, 'portal_links'))->toBe(0)
        ->and(DB::table('portal_links')->count())->toBe(0)
        ->and($rls->relrowsecurity)->toBeTrue()->and($rls->relforcerowsecurity)->toBeTrue();
});

it('složený klíč odmítne odkaz na zakázku nebo člověka cizí firmy', function (string $foreignColumn) {
    [$a, $b] = Companies::two();
    $own = isolatedPortalLink($a);
    $foreign = isolatedPortalLink($b);
    $row = ['job' => $own['job'], 'person' => $own['person'], $foreignColumn => $foreign[$foreignColumn]];

    expect(fn () => CompanyActions::run($a, new RunStatement(
        'insert into portal_links (id, company_id, job_id, person_id, token_hash, created_at, updated_at) values (?, ?, ?, ?, ?, now(), now())',
        [(string) Str::uuid7(), $a->id, $row['job'], $row['person'], hash('sha256', 'c')],
    )))->toThrow(QueryException::class, 'foreign key');
})->with(['job', 'person']);

it('mimo Actions::run odkaz nejde odvolat, vložit ani smazat', function (string $statement) {
    $company = Companies::create('Hájek');
    isolatedPortalLink($company);

    expect(fn () => CompanyContext::run($company->id, fn () => DB::statement($statement)))->toThrow(QueryException::class);
})->with([
    'update portal_links set revoked_at = null',
    "insert into portal_links select gen_random_uuid(), company_id, job_id, person_id, repeat('a', 64), null, now(), now() from portal_links",
    'delete from portal_links',
]);

it('stejný otisk nemůžou mít dva odkazy, ani v různých firmách', function () {
    [$a, $b] = Companies::two();
    $own = isolatedPortalLink($a);
    $foreign = isolatedPortalLink($b);
    $hash = CompanyContext::run($b->id, fn () => DB::table('portal_links')->value('token_hash'));

    expect(fn () => CompanyActions::run($a, new IssuePortalLink((string) Str::uuid7(), $own['job'], $own['person'], $hash)))
        ->toThrow(QueryException::class, 'portal_links_token_hash_unique')
        ->and(app(PortalLinks::class)->open($foreign['token'])?->company_id)->toBe($b->id);
});

it('funkce pro token vrátí jen ID firmy a jen aplikaci', function () {
    $function = DB::selectOne("select pg_get_function_result(p.oid) as result, p.prosecdef, p.proconfig::text as config from pg_proc p where proname = 'find_company_id_by_portal_token'");

    expect($function->result)->toBe('uuid')->and($function->prosecdef)->toBeTrue()->and($function->config)->toBe('{"search_path=pg_catalog, pg_temp"}')
        ->and(DB::scalar("select has_function_privilege('public', 'public.find_company_id_by_portal_token(text)', 'EXECUTE')"))->toBeFalse();
});
