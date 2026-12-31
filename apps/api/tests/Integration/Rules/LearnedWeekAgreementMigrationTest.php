<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Firmy, které existují dřív než vypínání týdenního shrnutí (#2540, scénáře 39 a 40). Migraci píše pomocník společný pro
 * další činnosti, dohod o ostatních činnostech se nedotkne.
 *
 * | Firma | Po migraci |
 * |---|---|
 * | s vlastníkem, bez dohody o shrnutí (i když má dohodu o balíku) | „Každý pátek mi posílej týdenní shrnutí.“, potvrdil ji nejstarší vlastník |
 * | dohodu má vypnutou, nebo ji ukončila | beze změny |
 * | bez vlastníka | beze změny |
 * | migrace znovu | nic nepřibude |
 * | návrat | zmizí jen dohody o shrnutí |
 */

uses(CleanDatabase::class);

const LEARNED_WEEK_MIGRATION = '2027_03_07_100000_learned_week_as_optional_activity';

/** @return list<array{string, string, bool, string}> věta, původ, platí, kdo potvrdil; od nejstarší */
function learnedWeekVersions(string $companyId, string $activity = 'learned_week'): array
{
    return array_map(
        fn (object $row): array => [$row->canonical_sentence, $row->origin, $row->open, $row->confirmed_by],
        DB::connection(Connections::OWNER)->select("select canonical_sentence, origin, upper_inf(valid_during) as open, confirmed_by from rule_versions where company_id = ? and kind = 'activity' and params->>'topic' = ? order by created_at", [$companyId, $activity]),
    );
}

it('39, 40: stávající firma dostane shrnutí zapnuté, vypnutou ani ukončenou dohodu migrace neobnoví a podruhé nic nepřidá', function () {
    [$new, $off, $ended, $nobody] = array_map(Companies::create(...), ['Hájek podlahy', 'Novák instalace', 'Dvořák stavby', 'Bez vlastníka']);
    $owner = Proposals::tradesman($new);
    $this->travel(1)->minutes();
    array_map(Proposals::tradesman(...), [$new, $off, $ended]);
    Rules::activity($new, false);
    Rules::activity($off, false, 'learned_week');
    $id = Rules::activity($ended, false, 'learned_week');
    DB::connection(Connections::OWNER)->update("update rule_versions set valid_during = tstzrange(lower(valid_during), lower(valid_during) + interval '1 second') where id = ?", [$id]);
    $state = fn (): array => [learnedWeekVersions($new->id, 'accountant_pack'), learnedWeekVersions($off->id), learnedWeekVersions($ended->id)];
    $before = $state();

    OwnerMigration::up(LEARNED_WEEK_MIGRATION);
    OwnerMigration::up(LEARNED_WEEK_MIGRATION);

    expect(learnedWeekVersions($new->id))->toBe([['Každý pátek mi posílej týdenní shrnutí.', 'default', true, $owner]])
        ->and($state())->toBe($before)
        ->and(learnedWeekVersions($nobody->id))->toBe([])
        ->and(DB::connection(Connections::OWNER)->scalar("select bool_and(relforcerowsecurity) from pg_class where relname in ('companies', 'memberships', 'rules', 'rule_versions')"))->toBeTrue();
});

it('návrat smaže jen dohody o týdenním shrnutí, i nahrazené, a nový běh je zase dopíše', function () {
    $company = Companies::create('Hájek podlahy');
    Proposals::tradesman($company);
    Rules::activity($company, true);
    Rules::activity($company, true, 'learned_week');
    $this->travel(1)->minutes();
    Rules::activity($company, false, 'learned_week');

    OwnerMigration::down(LEARNED_WEEK_MIGRATION);
    $gone = learnedWeekVersions($company->id);
    $rules = (int) DB::connection(Connections::OWNER)->scalar('select count(*) from rules where company_id = ?', [$company->id]);
    OwnerMigration::up(LEARNED_WEEK_MIGRATION);

    expect([$gone, $rules])->toBe([[], 1])
        ->and(learnedWeekVersions($company->id, 'accountant_pack'))->toHaveCount(1)
        ->and(learnedWeekVersions($company->id))->toHaveCount(1);
});
