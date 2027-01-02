<?php

use App\Domain\Rules\Activities\OptionalActivities;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Firmy, které existují dřív než vypínání činnosti (#2540, scénáře 39 a 40). Migrace píše společný pomocník; další činnost
 * je další řádek {@see ACTIVITY_MIGRATIONS}. Dohod o ostatních činnostech se nedotkne.
 *
 * | Firma | Po migraci |
 * |---|---|
 * | s vlastníkem, bez dohody o činnosti (i když má dohodu o balíku) | věta „zapnuto“, stejná jako v registru; potvrdil ji nejstarší vlastník |
 * | dohodu má vypnutou, nebo ji ukončila | beze změny |
 * | bez vlastníka | beze změny |
 * | migrace znovu | nic nepřibude |
 * | návrat | zmizí jen dohody o té činnosti |
 */

uses(CleanDatabase::class);

/** Činnost → [migrace, věta, kterou zapíše]. */
const ACTIVITY_MIGRATIONS = [
    'learned_week' => ['2027_03_07_100000_learned_week_as_optional_activity', 'Každý pátek mi posílej týdenní shrnutí.'],
    'overdue_invoices' => ['2027_03_08_100000_overdue_invoices_as_optional_activity', 'Hlídej mi faktury po splatnosti.'],
    'unconfirmed_appointments' => ['2027_03_09_100000_unconfirmed_appointments_as_optional_activity', 'Nepotvrzené termíny po uplynutí lhůty uvolňuj.'],
];

/** @return list<array{string, string, bool, string}> věta, původ, platí, kdo potvrdil; od nejstarší */
function activityVersions(string $companyId, string $activity): array
{
    return array_map(
        fn (object $row): array => [$row->canonical_sentence, $row->origin, $row->open, $row->confirmed_by],
        DB::connection(Connections::OWNER)->select("select canonical_sentence, origin, upper_inf(valid_during) as open, confirmed_by from rule_versions where company_id = ? and kind = 'activity' and params->>'topic' = ? order by created_at", [$companyId, $activity]),
    );
}

it('39, 40: stávající firma dostane činnost zapnutou, vypnutou ani ukončenou dohodu migrace neobnoví a podruhé nic nepřidá', function (string $activity) {
    [$migration, $sentence] = ACTIVITY_MIGRATIONS[$activity];
    [$new, $off, $ended, $nobody] = array_map(Companies::create(...), ['Hájek podlahy', 'Novák instalace', 'Dvořák stavby', 'Bez vlastníka']);
    $owner = Proposals::tradesman($new);
    $this->travel(1)->minutes();
    array_map(Proposals::tradesman(...), [$new, $off, $ended]);
    Rules::activity($new, false);
    Rules::activity($off, false, $activity);
    $id = Rules::activity($ended, false, $activity);
    DB::connection(Connections::OWNER)->update("update rule_versions set valid_during = tstzrange(lower(valid_during), lower(valid_during) + interval '1 second') where id = ?", [$id]);
    $state = fn (): array => [activityVersions($new->id, 'accountant_pack'), activityVersions($off->id, $activity), activityVersions($ended->id, $activity)];
    $before = $state();

    OwnerMigration::up($migration);
    OwnerMigration::up($migration);

    expect(activityVersions($new->id, $activity))->toBe([[$sentence, 'default', true, $owner]])
        ->and(app(OptionalActivities::class)->get($activity)->sentence(true))->toBe($sentence)
        ->and($state())->toBe($before)
        ->and(activityVersions($nobody->id, $activity))->toBe([]);
})->with(array_keys(ACTIVITY_MIGRATIONS));

it('návrat smaže jen dohody o své činnosti, i nahrazené, a nový běh je zase dopíše', function (string $activity) {
    [$migration] = ACTIVITY_MIGRATIONS[$activity];
    $company = Companies::create('Hájek podlahy');
    Proposals::tradesman($company);
    Rules::activity($company, true);
    Rules::activity($company, true, $activity);
    $this->travel(1)->minutes();
    Rules::activity($company, false, $activity);

    OwnerMigration::down($migration);
    $gone = activityVersions($company->id, $activity);
    $rules = (int) DB::connection(Connections::OWNER)->scalar('select count(*) from rules where company_id = ?', [$company->id]);
    OwnerMigration::up($migration);

    expect([$gone, $rules])->toBe([[], 1])
        ->and(activityVersions($company->id, 'accountant_pack'))->toHaveCount(1)
        ->and(activityVersions($company->id, $activity))->toHaveCount(1);
})->with(array_keys(ACTIVITY_MIGRATIONS));
