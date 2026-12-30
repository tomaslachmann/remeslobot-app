<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Firmy, které existují dřív než činnost (#2538): migrace jim dopíše „Podklady pro účetní chystej každý měsíc.“, jako by ji
 * zapsala registrace.
 *
 * | Firma | Po migraci |
 * |---|---|
 * | s vlastníkem, bez dohody o balíku | výchozí dohoda „zapnuto“, potvrdil ji nejstarší vlastník |
 * | dohodu má vypnutou, nebo ji ukončila | beze změny |
 * | bez vlastníka | beze změny |
 * | migrace znovu | nic nepřibude |
 * | návrat | dohody o činnostech zmizí, ostatní zůstanou |
 */

uses(CleanDatabase::class);

const ACTIVITIES_MIGRATION = '2027_03_05_100000_optional_activities';

/** @return list<array{string, string|null, bool, string, string}> věta, původ, platí, kdo potvrdil, stav dohody */
function activityVersions(string $companyId): array
{
    return array_map(
        fn (object $row): array => [$row->canonical_sentence, $row->origin, $row->open, $row->confirmed_by, $row->state],
        DB::connection(Connections::OWNER)->select("select v.canonical_sentence, v.origin, upper_inf(v.valid_during) as open, v.confirmed_by, r.state from rule_versions v join rules r on r.id = v.rule_id where v.company_id = ? and v.kind = 'activity' order by v.created_at", [$companyId]),
    );
}

/** Migrace nad daty podruhé: omezení i úkol jsou stejné jako poprvé. */
function activitiesAgain(): void
{
    $owner = DB::connection(Connections::OWNER);
    OwnerMigration::up(ACTIVITIES_MIGRATION);
    expect($owner->scalar("select bool_and(relforcerowsecurity) from pg_class where relname in ('companies', 'memberships', 'rules', 'rule_versions')"))->toBeTrue();
}

it('stávající firma dostane činnost zapnutou, vypnutou ani ukončenou dohodu migrace neobnoví a podruhé nic nepřidá', function () {
    [$new, $off, $ended] = array_map(Companies::create(...), ['Hájek podlahy', 'Novák instalace', 'Dvořák stavby']);
    $nobody = Companies::create('Bez vlastníka');
    $owner = Proposals::tradesman($new);
    $this->travel(1)->minutes();
    array_map(Proposals::tradesman(...), [$new, $off, $ended]);
    $disabled = ['activity' => 'accountant_pack', 'enabled' => false];
    Rules::id(Rules::agree($off, 'activity', 'company', null, Rules::COMPOSED, $disabled));
    $id = Rules::id(Rules::agree($ended, 'activity', 'company', null, Rules::COMPOSED, $disabled));
    DB::connection(Connections::OWNER)->update("update rule_versions set valid_during = tstzrange(lower(valid_during), lower(valid_during) + interval '1 second') where id = ?", [$id]);
    $before = [activityVersions($off->id), activityVersions($ended->id)];

    activitiesAgain();
    activitiesAgain();

    expect(activityVersions($new->id))->toBe([['Podklady pro účetní chystej každý měsíc.', 'default', true, $owner, 'active']])
        ->and([activityVersions($off->id), activityVersions($ended->id)])->toBe($before)
        ->and(activityVersions($nobody->id))->toBe([]);
});

it('návrat smaže jen dohody o činnostech a nový běh je zase dopíše', function () {
    $company = Companies::create('Hájek podlahy');
    Proposals::tradesman($company);
    $tone = Rules::id(Rules::agree($company, 'tone', 'company', null, 'Zákazníkům tykám.'));
    activitiesAgain();

    OwnerMigration::down(ACTIVITIES_MIGRATION);
    $gone = activityVersions($company->id);
    OwnerMigration::up(ACTIVITIES_MIGRATION);

    expect($gone)->toBe([])
        ->and(activityVersions($company->id))->toHaveCount(1)
        ->and(Rules::version($company, $tone)->valid_until)->toBeNull()
        ->and((int) DB::connection(Connections::OWNER)->scalar('select count(*) from rules where company_id = ?', [$company->id]))->toBe(2);
});
