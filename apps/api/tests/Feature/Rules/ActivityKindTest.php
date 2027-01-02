<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SetTradesmanAddress;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\EndRule\EndRuleCommand;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\Activities\OptionalActivity;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\Activity\ActivityKind;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RulesServiceProvider;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Rules\TestActivity;

/*
 * Dohoda o činnosti `activity` (ADR 0051, #2538): jestli má Bára něco dělat sama od sebe. Činnost navíc dodává test
 * ({@see TestActivity}). Co s ní udělá měsíční balík, drží MonthlyPackAgreementsTest, týdenní shrnutí LearnedWeekTest.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | nová firma | každá činnost zapnutá výchozí dohodou |
 * | věta dohody | doslova schválené znění, zapnuto i vypnuto |
 * | bez dohody, nebo dohoda ukončená | vypnutá a karta ukončení to řekne |
 * | „nechystej“ a potom „chystej“ | nová dohoda nahradí starou o téže činnosti |
 * | dvě činnosti (scénář 49) | dohody platí vedle sebe, každá svou |
 * | jiný tvar, neznámá činnost, jiný rozsah než firma | odmítnutí |
 * | „posílej sama“ u vypnuté činnosti (scénář 36) | karta řekne, že to zatím nic nezmění |
 * | co ví model | jen věty o tom, co Bára sama nedělá |
 * | činností přibude | dohody se dál čtou jedním dotazem |
 * | jiná firma | dohodu nevidí |
 */

const PACK_ON = 'Podklady pro účetní chystej každý měsíc.';

const PACK_OFF = 'Podklady pro účetní nechystej.';

const WEEK_OFF = 'Týdenní shrnutí mi neposílej.';

function activityEnabled(Company $company, string $activity = 'accountant_pack'): bool
{
    return CompanyContext::run($company->id, fn () => app(Activities::class)->enabled($activity));
}

it('nová firma dostane každou činnost zapnutou výchozí dohodou', function () {
    $company = Companies::create('Hájek podlahy');
    $rules = array_values(array_filter(app(DefaultAgreements::class)->forNewCompany(), fn ($rule) => $rule->kind === 'activity'));

    $stored = array_map(fn ($rule): array => Rules::stored($company, Rules::id(CompanyActions::run($company, $rule, actor: Rules::tradesman($company)))), $rules);

    expect(array_map(fn (array $row): array => [$row['canonical_sentence'], $row['origin'], $row['scope_type'], json_decode($row['params'], true)], $stored))->toEqualCanonicalizing(array_map(
        fn (OptionalActivity $activity): array => [$activity->sentence(true), 'default', 'company', ['topic' => $activity->name(), 'enabled' => true]],
        app(OptionalActivities::class)->all(),
    ))->and([activityEnabled($company), activityEnabled($company, 'learned_week')])->toBe([true, true]);
});

it('dohoda o činnosti zní přesně tak, jak ji schválil řemeslník', function (string $activity, string $on, string $off) {
    $module = app(OptionalActivities::class)->get($activity);

    expect([$module->sentence(true), $module->sentence(false)])->toBe([$on, $off]);
})->with([
    'balík pro účetní' => ['accountant_pack', PACK_ON, PACK_OFF],
    'týdenní shrnutí' => ['learned_week', 'Každý pátek mi posílej týdenní shrnutí.', WEEK_OFF],
    'faktury po splatnosti' => ['overdue_invoices', 'Hlídej mi faktury po splatnosti.', 'Faktury po splatnosti mi nehlídej.'],
    'nepotvrzené termíny' => ['unconfirmed_appointments', 'Nepotvrzené termíny po uplynutí lhůty uvolňuj.', 'Nepotvrzené termíny sama neuvolňuj.'],
]);

it('bez dohody je vypnutá, nová dohoda nahradí starou a jiná firma ji nevidí', function () {
    [$a, $b] = Companies::two();
    $before = activityEnabled($a);

    $on = Rules::activity($a, true);
    $enabled = activityEnabled($a);
    $off = Rules::activity($a, false);

    expect([$before, $enabled, activityEnabled($a), activityEnabled($b)])->toBe([false, true, false, false])
        ->and(Rules::version($a, $on)->valid_until)->not->toBeNull()
        ->and(Rules::version($a, $off)->supersedes_id)->toBe($on)
        ->and(Rules::version($a, $off)->canonical_sentence)->toBe(PACK_OFF);
});

it('49: dohody o dvou činnostech platí vedle sebe, o téže jen poslední', function () {
    app()->tag([TestActivity::class], RulesServiceProvider::ACTIVITIES);
    app()->forgetInstance(OptionalActivities::class);
    app()->forgetInstance(RuleKinds::class);
    $company = Companies::create('Hájek podlahy');

    $pack = Rules::activity($company, true);
    Rules::activity($company, true, TestActivity::NAME);
    Rules::activity($company, false, TestActivity::NAME);

    expect([activityEnabled($company), activityEnabled($company, TestActivity::NAME)])->toBe([true, false])
        ->and(Rules::version($company, $pack)->valid_until)->toBeNull()
        ->and(app(ActivityKind::class)->relation(['activity' => 'accountant_pack', 'enabled' => false], ['topic' => 'accountant_pack', 'enabled' => true]))->toBe(AgreementRelation::Replaces)
        ->and(app(ActivityKind::class)->relation(['activity' => 'accountant_pack', 'enabled' => false], ['topic' => TestActivity::NAME, 'enabled' => true]))->toBeNull();
});

it('jiný tvar, neznámou činnost ani jiný rozsah nepustí', function (array $params, string $scope, string $code) {
    $company = Companies::create('Hájek podlahy');

    $result = Rules::agree($company, 'activity', $scope, $scope === 'role' ? 'customer' : null, Rules::COMPOSED, $params);

    expect([$result->ok(), $result->data['code'] ?? null])->toBe([false, $code]);
})->with([
    'nic' => [[], 'company', 'invalid_rule_params'],
    'neznámá činnost' => [['activity' => 'horoscope', 'enabled' => true], 'company', 'invalid_rule_params'],
    'text místo ano/ne' => [['activity' => 'accountant_pack', 'enabled' => 'ano'], 'company', 'invalid_rule_params'],
    'klíč navíc' => [['activity' => 'accountant_pack', 'enabled' => true, 'day' => 1], 'company', 'invalid_rule_params'],
    'jen pro zákazníky' => [['activity' => 'accountant_pack', 'enabled' => true], 'role', 'scope_not_allowed'],
]);

it('36: karta „posílej sama“ u vypnuté činnosti řekne, že balík sama od sebe chystat nebude', function (?bool $enabled, string $level, ?string $area, ?string $warning, string $scope = 'company') {
    $company = Companies::create('Hájek podlahy');
    Rules::otherActivities($company, 'accountant_pack');
    $enabled === null || Rules::activity($company, $enabled);
    $input = ['kind' => 'autonomy', 'scope_type' => $scope, ...($scope === 'role' ? ['scope_id' => 'customer'] : []), 'params' => ['level' => $level, ...($area === null ? [] : ['area' => $area])], 'origin' => 'sentence', 'sentence' => Rules::COMPOSED];

    $text = CompanyContext::run($company->id, fn () => app(AgreeRuleCommand::class)->text($input));

    // Na domluvu se Bára odvolá, jen když opravdu platí (zakladatel 31. 12. 2026, rozhodnutí 90).
    $note = str_contains((string) $text, 'Podklady pro účetní') ? strstr((string) $text, ' Podklady pro účetní ale') : null;
    expect($text)->toBeString()->and($note)->toBe($warning === null ? null : " {$warning}");
})->with([
    'bez dohody, posílej sama' => [null, 'act', 'accountant_pack', 'Podklady pro účetní ale dál chystat nebudu.'],
    'bez dohody, ve všem sama' => [null, 'act', null, 'Podklady pro účetní ale dál chystat nebudu.'],
    'vypnutá, posílej sama' => [false, 'act', 'accountant_pack', 'Podklady pro účetní ale dál chystat nebudu. Máme domluveno, že je nepřipravuju.'],
    'vypnutá, ve všem sama' => [false, 'act', null, 'Podklady pro účetní ale dál chystat nebudu. Máme domluveno, že je nepřipravuju.'],
    'vypnutá, ve všem se ptej' => [false, 'ask', null, null],
    'vypnutá, zákazníkům ve všem sama' => [false, 'act', null, null, 'role'],
    'zapnutá, ve všem sama' => [true, 'act', null, null],
    'vypnutá, zeptej se' => [false, 'ask', 'accountant_pack', null],
    'vypnutá, sama v jiné oblasti' => [false, 'act', 'appointments', null],
    'zapnutá, posílej sama' => [true, 'act', 'accountant_pack', null],
]);

it('36: karta „ve všem jednej sama“ se odvolá na domluvu, jen když činnost vypíná platná dohoda', function (string $activity, string $start, ?bool $enabled, ?string $area, string $end) {
    $company = Companies::create('Hájek podlahy');
    Rules::otherActivities($company, $activity);
    $enabled === null || Rules::activity($company, $enabled, $activity);
    $input = ['kind' => 'autonomy', 'scope_type' => 'company', 'params' => ['level' => 'act', ...($area === null ? [] : ['area' => $area])], 'origin' => 'sentence', 'sentence' => Rules::COMPOSED];

    $text = (string) CompanyContext::run($company->id, fn () => app(AgreeRuleCommand::class)->text($input));

    expect((string) strstr($text, $start))->toBe($end);
})->with([
    'shrnutí vypnuté dohodou' => ['learned_week', ' Týdenní shrnutí ale', false, null, ' Týdenní shrnutí ale dál posílat nebudu, jak jsme se domluvili.'],
    'shrnutí bez dohody' => ['learned_week', ' Týdenní shrnutí ale', null, null, ' Týdenní shrnutí ale dál posílat nebudu.'],
    'shrnutí zapnuté' => ['learned_week', ' Týdenní shrnutí ale', true, null, ''],
    'shrnutí vypnuté, sama jen v jedné oblasti' => ['learned_week', ' Týdenní shrnutí ale', false, 'accountant_pack', ''],
    'faktury vypnuté dohodou' => ['overdue_invoices', ' Faktury po splatnosti ale', false, null, ' Faktury po splatnosti ale dál hlídat nebudu, jak jsme se domluvili.'],
    'faktury bez dohody' => ['overdue_invoices', ' Faktury po splatnosti ale', null, null, ' Faktury po splatnosti ale dál hlídat nebudu.'],
    'faktury zapnuté' => ['overdue_invoices', ' Faktury po splatnosti ale', true, null, ''],
    'faktury vypnuté, sama jen o penězích' => ['overdue_invoices', ' Faktury po splatnosti ale', false, 'money', ''],
    'termíny vypnuté dohodou' => ['unconfirmed_appointments', ' Nepotvrzené termíny ale', false, null, ' Nepotvrzené termíny ale dál uvolňovat nebudu, jak jsme se domluvili.'],
    'termíny bez dohody' => ['unconfirmed_appointments', ' Nepotvrzené termíny ale', null, null, ' Nepotvrzené termíny ale dál uvolňovat nebudu.'],
    'termíny zapnuté' => ['unconfirmed_appointments', ' Nepotvrzené termíny ale', true, null, ''],
    'termíny vypnuté, sama jen o termínech' => ['unconfirmed_appointments', ' Nepotvrzené termíny ale', false, 'appointments', ' Nepotvrzené termíny ale dál uvolňovat nebudu, jak jsme se domluvili.'],
    'termíny vypnuté, sama jen o penězích' => ['unconfirmed_appointments', ' Nepotvrzené termíny ale', false, 'money', ''],
]);

it('karta ukončení dohody řekne, že balík dál nebude', function () {
    $company = Companies::create('Hájek podlahy');
    $id = Rules::activity($company, true);

    $text = CompanyContext::run($company->id, fn () => app(EndRuleCommand::class)->text(['rule_version_id' => $id]));

    expect($text)->toStartWith('Přestanu se řídit: „'.PACK_ON.'“')->toEndWith(' Pak platí: „'.PACK_OFF.'“');
});

it('karta zrušení „nechystej“ řekne, že se tím nic nezapne; vyká, komu Bára vyká', function (string $activity, TradesmanAddress $address, string $expected) {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $id = Rules::activity($company, false, $activity);
    expect(CompanyActions::run($company, new SetTradesmanAddress($address), actor: Actor::tradesman($company->id, $owner))->ok())->toBeTrue();

    expect(CompanyContext::run($company->id, fn () => app(EndRuleCommand::class)->text(['rule_version_id' => $id])))->toBe($expected);
})->with([
    'tykání' => ['accountant_pack', TradesmanAddress::Informal, 'Dohodu zruším. Podklady začnu automaticky chystat, až mi řekneš.'],
    'vykání' => ['accountant_pack', TradesmanAddress::Formal, 'Dohodu zruším. Podklady začnu automaticky chystat, až mi řeknete.'],
    'shrnutí, tykání' => ['learned_week', TradesmanAddress::Informal, 'Dohodu zruším. Týdenní shrnutí začnu posílat, až mi řekneš.'],
    'shrnutí, vykání' => ['learned_week', TradesmanAddress::Formal, 'Dohodu zruším. Týdenní shrnutí začnu posílat, až mi řeknete.'],
    'faktury, tykání' => ['overdue_invoices', TradesmanAddress::Informal, 'Dohodu zruším. Faktury po splatnosti začnu hlídat, až mi řekneš.'],
    'faktury, vykání' => ['overdue_invoices', TradesmanAddress::Formal, 'Dohodu zruším. Faktury po splatnosti začnu hlídat, až mi řeknete.'],
    'termíny, tykání' => ['unconfirmed_appointments', TradesmanAddress::Informal, 'Dohodu zruším. Nepotvrzené termíny začnu uvolňovat, až mi řekneš.'],
    'termíny, vykání' => ['unconfirmed_appointments', TradesmanAddress::Formal, 'Dohodu zruším. Nepotvrzené termíny začnu uvolňovat, až mi řeknete.'],
]);

it('model ví jen o tom, co Bára sama nedělá', function () {
    $company = Companies::create('Hájek podlahy');
    $seen = fn (): array => CompanyContext::run($company->id, fn () => app(Activities::class)->forModel());

    Rules::activities($company);
    $on = $seen();
    Rules::activity($company, false);
    $packOff = $seen();
    Rules::activity($company, false, 'learned_week');

    expect([$on, $packOff])->toBe([[], ['never_on_your_own' => [PACK_OFF]]])
        ->and($seen()['never_on_your_own'])->toEqualCanonicalizing([PACK_OFF, WEEK_OFF]);
});

it('co má firma vypnuté, stojí jeden dotaz na dohody, ať je činností kolik chce', function () {
    app()->tag([TestActivity::class], RulesServiceProvider::ACTIVITIES);
    app()->forgetInstance(OptionalActivities::class);
    app()->forgetInstance(RuleKinds::class);
    $company = Companies::create('Hájek podlahy');
    Rules::activities($company, 'learned_week', TestActivity::NAME);

    [$off, $queries] = CompanyContext::run($company->id, function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $off = app(Activities::class)->staysOff();
        DB::disableQueryLog();

        return [$off, array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'rule_versions'))];
    });

    expect($off)->toEqualCanonicalizing(['Týdenní shrnutí ale dál posílat nebudu, jak jsme se domluvili.', 'Tohle sama dělat nebudu.'])->and($queries)->toHaveCount(1);
});
