<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SetTradesmanAddress;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\EndRule\EndRuleCommand;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\Activity\ActivityKind;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RulesServiceProvider;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Rules\TestActivity;

/*
 * Dohoda o činnosti `activity` (ADR 0051, #2538): jestli má Bára něco dělat sama od sebe. Druhou činnost dodává test
 * ({@see TestActivity}). Co s ní udělá měsíční balík, drží MonthlyPackAgreementsTest.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | nová firma | každá činnost zapnutá výchozí dohodou |
 * | bez dohody, nebo dohoda ukončená | vypnutá a karta ukončení to řekne |
 * | „nechystej“ a potom „chystej“ | nová dohoda nahradí starou o téže činnosti |
 * | dvě činnosti (scénář 49) | dohody platí vedle sebe, každá svou |
 * | jiný tvar, neznámá činnost, jiný rozsah než firma | odmítnutí |
 * | „posílej sama“ u vypnuté činnosti (scénář 36) | karta řekne, že to zatím nic nezmění |
 * | co ví model | jen věty o tom, co Bára sama nedělá |
 * | jiná firma | dohodu nevidí |
 */

const PACK_ON = 'Podklady pro účetní chystej každý měsíc.';

const PACK_OFF = 'Podklady pro účetní nechystej.';

function activityEnabled(Company $company, string $activity = 'accountant_pack'): bool
{
    return CompanyContext::run($company->id, fn () => app(Activities::class)->enabled($activity));
}

it('nová firma dostane činnost zapnutou výchozí dohodou', function () {
    $company = Companies::create('Hájek podlahy');
    $rules = array_values(array_filter(app(DefaultAgreements::class)->forNewCompany(), fn ($rule) => $rule->kind === 'activity'));

    $id = Rules::id(CompanyActions::run($company, $rules[0], actor: Rules::tradesman($company)));

    expect($rules)->toHaveCount(1)
        ->and(activityEnabled($company))->toBeTrue()
        ->and(Rules::stored($company, $id))->toMatchArray(['origin' => 'default', 'scope_type' => 'company', 'canonical_sentence' => PACK_ON])
        ->and(json_decode(Rules::stored($company, $id)['params'], true))->toEqual(['topic' => 'accountant_pack', 'enabled' => true]);
});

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

it('karta ukončení dohody řekne, že balík dál nebude', function () {
    $company = Companies::create('Hájek podlahy');
    $id = Rules::activity($company, true);

    $text = CompanyContext::run($company->id, fn () => app(EndRuleCommand::class)->text(['rule_version_id' => $id]));

    expect($text)->toStartWith('Přestanu se řídit: „'.PACK_ON.'“')->toEndWith(' Pak platí: „'.PACK_OFF.'“');
});

it('karta zrušení „nechystej“ řekne, že se tím nic nezapne; vyká, komu Bára vyká', function (TradesmanAddress $address, string $expected) {
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $id = Rules::activity($company, false);
    expect(CompanyActions::run($company, new SetTradesmanAddress($address), actor: Actor::tradesman($company->id, $owner))->ok())->toBeTrue();

    expect(CompanyContext::run($company->id, fn () => app(EndRuleCommand::class)->text(['rule_version_id' => $id])))->toBe($expected);
})->with([
    'tykání' => [TradesmanAddress::Informal, 'Dohodu zruším. Podklady začnu automaticky chystat, až mi řekneš.'],
    'vykání' => [TradesmanAddress::Formal, 'Dohodu zruším. Podklady začnu automaticky chystat, až mi řeknete.'],
]);

it('model ví jen o tom, co Bára sama nedělá', function () {
    $company = Companies::create('Hájek podlahy');
    $seen = fn (): array => CompanyContext::run($company->id, fn () => app(Activities::class)->forModel());

    Rules::activity($company, true);
    $on = $seen();
    Rules::activity($company, false);

    expect([$on, $seen()])->toBe([[], ['never_on_your_own' => [PACK_OFF]]]);
});
