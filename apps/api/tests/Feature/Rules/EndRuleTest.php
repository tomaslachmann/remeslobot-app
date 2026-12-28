<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Company\Company;
use App\Domain\Rules\Actions\AdoptRuleTemplates;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Book\RuleBook;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\Autonomy\AutonomyRules;
use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Rules\RuleSource;
use App\Domain\Rules\RuleTargets;
use App\Domain\Rules\Templates\RuleTemplates;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Ukončení dohody bez náhrady (#1616). Zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda.
 * tzn muze to uziovatel zakazat“, „vse je dohoda my jen dodame defaulty“.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník ukončí dohodu o tónu | stav `ended`, verze skončí v okamžiku ukončení, nesmaže se; neplatí ani v Šuplíku, platí výchozí věta; `rule.ended` |
 * | ukončí výchozí dohodu o samostatnosti (termíny jedná sama) | povolení oblasti už nedá: Bára se zase ptá |
 * | ukončená vynucená dohoda, pak nová téhož druhu | nová projde (`EXCLUDE` ani `rule_conflict` nebrání) |
 * | nová dohoda bez oblasti odporuje starší dohodě oblasti | starší dohoda končí celá (`ended`, `rule.ended`); `EndRule` na ni `rule_already_ended` |
 * | dohodu ze šablony ukončí a šablonu potvrdí znovu | šablona ji znovu nepřidá, ostatní šablony oboru zůstanou |
 * | ukončí podruhé | `rule_already_ended`, nic |
 * | verze mezitím nahrazena | `rule_version_not_current` (konflikt verze), nic |
 * | ukončuje systém | `tradesman_only`, nic; třída rizika „vždy na potvrzení“ |
 * | firma B ukončuje dohodu firmy A | 404, nic |
 */

/** Ukončí dohodu verze `$versionId` za řemeslníka (nebo `$actor`). */
function endRuleRun(Company $company, string $versionId, ?Actor $actor = null): Result
{
    return CompanyActions::run($company, new EndRule($versionId), actor: $actor ?? Rules::tradesman($company));
}

/** Stav dohody, ke které patří verze `$versionId`. */
function endRuleState(Company $company, string $versionId): string
{
    return CompanyContext::run($company->id, fn () => (string) DB::table('rules')->where('id', Rules::version($company, $versionId)->rule_id)->value('state'));
}

it('ukončená dohoda o tónu přestane platit, verze zůstane s časem ukončení a zapíše se událost', function () {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-12-08 08:00');
    $id = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům vykám.'));
    $this->travelTo('2026-12-08 09:00');

    $result = endRuleRun($a, $id);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toMatchArray(['rule_version_id' => $id, 'version' => 2])
        ->and(endRuleState($a, $id))->toBe('ended')
        ->and(Rules::version($a, $id))
        ->valid_from->toStartWith('2026-12-08 08:00:00')
        ->valid_until->toStartWith('2026-12-08 09:00:00')
        ->and(Rules::count($a))->toBe(1)
        ->and(Rules::allInEffect($a, 'tone'))->toBe([[null, ToneKind::FALLBACK, RuleSource::Default->value]])
        ->and(CompanyContext::run($a->id, fn () => app(RuleBook::class)->count()))->toBe(0)
        ->and(CompanyActions::events($a, 'rule.ended'))->toEqual([[
            'type' => 'rule.ended',
            'aggregate_id' => $result->data['rule_id'],
            'payload' => ['rule_version_id' => $id, 'kind' => 'tone', 'scope_type' => 'company'],
        ]]);
});

it('po ukončení výchozí dohody o samostatnosti se Bára u termínů zase ptá', function () {
    $a = Companies::create('Hájek podlahy');
    $defaults = array_map(fn ($agreement) => Rules::id(CompanyActions::run($a, $agreement, actor: Rules::tradesman($a))), app(DefaultAgreements::class)->forNewCompany());
    $autonomy = array_values(array_filter($defaults, fn (string $id) => Rules::version($a, $id)->kind === AutonomyKind::NAME))[0];
    $granted = fn () => app(AreaPermissions::class)->granted(Actor::assistant($a->id), HoldAppointment::class, RiskPolicy::concerning(null));
    $before = $granted();

    $result = endRuleRun($a, $autonomy);

    expect($before)->toBeTrue()
        ->and($result->outcome)->toBe(Outcome::Ok)
        ->and(Rules::stored($a, $autonomy)['origin'])->toBe('default')
        ->and($granted())->toBeFalse()
        // Výchozí dohoda o částce a splatnosti faktury (#1930) platí dál, termíny jsou zase „zeptá se“.
        ->and(CompanyContext::run($a->id, fn () => app(AutonomyRules::class)->overviewWithVersions(app(RuleTargets::class)->company()))[0])->toBe(['area' => 'appointments', 'level' => AutonomyKind::ASK, 'allows' => false, 'version_id' => null]);
});

it('ukončená vynucená dohoda nebrání nové dohodě téhož druhu', function () {
    $a = Companies::create('Hájek podlahy');
    $old = Rules::id(Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]));
    endRuleRun($a, $old);

    $new = Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => false]);

    expect($new->outcome)->toBe(Outcome::Ok)
        ->and(Rules::inEffect($a, 'never_initiate')?->versionId)->toBe(Rules::id($new));
});

it('odporující dohoda končí celá stejně jako ukončení řemeslníkem', function () {
    $a = Companies::create('Hájek podlahy');
    $old = Rules::id(Rules::agree($a, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => AutonomyKind::ACT, 'area' => 'appointments']));

    $new = Rules::agree($a, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => AutonomyKind::ASK]);

    expect($new->outcome)->toBe(Outcome::Ok)
        ->and(endRuleState($a, $old))->toBe('ended')
        ->and(array_column(CompanyActions::events($a, 'rule.ended'), 'payload'))->toEqual([['rule_version_id' => $old, 'kind' => AutonomyKind::NAME, 'scope_type' => 'company']])
        ->and(endRuleRun($a, $old)->rejectionCode(''))->toBe('rule_already_ended');
});

it('dohodu ze šablony další potvrzení šablony znovu nepřidá', function () {
    $a = Companies::create('Hájek podlahy');
    $adopted = CompanyActions::run($a, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($a))->data['rule_version_ids'] ?? [];
    endRuleRun($a, $adopted[0]);

    $again = CompanyActions::run($a, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($a));

    expect($again->outcome)->toBe(Outcome::Ok)
        ->and($again->data['rule_version_ids'] ?? null)->toBe([])
        ->and(array_column(Rules::allInEffect($a, 'free'), 1))
        ->toEqualCanonicalizing(array_slice(array_column(app(RuleTemplates::class)->ofTrade('flooring'), 'sentence'), 1));
});

it('opakované ukončení a mezitím nahrazená verze nic nezmění', function () {
    $a = Companies::create('Hájek podlahy');
    $ended = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům vykám.'));
    endRuleRun($a, $ended);
    $novak = People::create($a, 'Jan Novák', '777123456');
    $old = Rules::id(Rules::agree($a, 'tone', 'person', $novak, 'Novákovi tykám.'));
    $new = Rules::id(Rules::agree($a, 'tone', 'person', $novak, 'Novákovi vykám.', supersedes: $old));
    $events = count(CompanyActions::events($a, 'rule.'));

    $again = endRuleRun($a, $ended);
    $stale = endRuleRun($a, $old);

    expect($again->rejectionCode(''))->toBe('rule_already_ended')
        ->and($stale->rejectionCode(''))->toBe('rule_version_not_current')
        ->and(endRuleState($a, $old))->toBe('active')
        ->and(Rules::version($a, $new)->valid_until)->toBeNull()
        ->and(CompanyActions::events($a, 'rule.'))->toHaveCount($events);
});

it('dohodu ukončuje jen řemeslník; změna vlastních pravidel je vždy na potvrzení', function () {
    $a = Companies::create('Hájek podlahy');
    $id = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům vykám.'));

    $system = endRuleRun($a, $id, Actor::system($a->id));

    expect($system->rejectionCode(''))->toBe('tradesman_only')
        ->and(endRuleState($a, $id))->toBe('active')
        ->and(is_subclass_of(EndRule::class, AlwaysConfirm::class))->toBeTrue();
});

it('firma B neukončí dohodu firmy A: 404', function () {
    [$a, $b] = Companies::two();
    $id = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům vykám.'));

    expect(fn () => endRuleRun($b, $id))->toThrow(ModelNotFoundException::class)
        ->and(endRuleState($a, $id))->toBe('active')
        ->and(Rules::version($a, $id)->valid_until)->toBeNull();
});
