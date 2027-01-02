<?php

use App\Domain\Actions\Targets\Certainty;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\People\Person;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Crossing;
use App\Domain\Rules\Authorization\Crossings;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Initiator;
use App\Domain\Rules\Authorization\Topic;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RulesServiceProvider;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rules;
use Tests\Support\Rules\SiteScopeType;

/*
 * Nový druh entity je modul a registrace (#2537): stavbu aplikace nezná, test ji zaregistruje jako typ rozsahu a dohoda
 * na ní rozhodne o úkonu. `Act`, `Authorization`, soudci ani ostatní typy rozsahu se kvůli ní nemění.
 */
beforeEach(function () {
    app()->tag([SiteScopeType::class], RulesServiceProvider::SCOPES);
    app()->forgetInstance(ScopeTypes::class);
    $this->company = Companies::create('Hájek podlahy');
    $this->novak = People::create($this->company, 'Jan Novák', '+420601000001');
    SiteScopeType::$sites = ['chata' => ['owner' => $this->novak, 'grantable' => true], 'dum' => ['owner' => $this->novak, 'grantable' => true]];
    $this->about = fn (string $site): Act => new Act(Effect::Internal, Initiator::Assistant, 'appointments', [], [new Target(SiteScopeType::ref($site), Relation::Subject)]);
});

afterEach(fn () => SiteScopeType::$sites = []);

it('dohoda na nové entitě rozhodne o úkonu, který se jí týká, a jiné entity téhož druhu se netýká', function () {
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);
    Rules::written($this->company, 'autonomy', SiteScopeType::NAME, 'chata', ['level' => 'ask', 'topic' => 'appointments']);

    $cottage = Rules::decide($this->company, ($this->about)('chata'));

    expect($cottage->execution)->toBe(Execution::RequireApproval)
        ->and($cottage->reason(Execution::RequireApproval)?->rule->scopeType)->toBe(SiteScopeType::NAME)
        // Stavba patří k zákazníkovi: na druhé stavbě platí jeho povolení.
        ->and(Rules::decide($this->company, ($this->about)('dum'))->execution)->toBe(Execution::Allow);
});

it('nová entita se účastní i jako možný cíl: zákaz na ní drží zprávu zákazníkovi, u které se neví, čeho se týká', function () {
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    Rules::written($this->company, 'never_initiate', SiteScopeType::NAME, 'chata', ['forbids' => true]);
    $message = fn (Certainty $certainty): Act => new Act(Effect::Outward, Initiator::Assistant, 'messages', [], [new Target(Person::ref($this->novak), Relation::Recipient, $certainty)]);

    $unknown = Rules::decide($this->company, $message(Certainty::Within));

    expect([$unknown->execution, $unknown->denial()?->rule->scopeType, $unknown->denial()?->target->possible])->toBe([Execution::Deny, SiteScopeType::NAME, true])
        ->and(Rules::decide($this->company, $message(Certainty::Exact))->execution)->toBe(Execution::Allow);
});

it('entita, pro kterou její modul povolení nedovolí nebo kterou nezná, povolení nedostane ani z obecnější dohody', function (string $site) {
    SiteScopeType::$sites['cizi'] = ['owner' => $this->novak, 'grantable' => false];
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);
    Rules::agree($this->company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => 'log', 'about' => 'appointments']);

    $decision = Rules::decide($this->company, ($this->about)($site));

    expect(Rules::decide($this->company, ($this->about)('chata'))->allowed())->toBeTrue()
        ->and([$decision->execution, $decision->inform->value, $decision->reasons])->toBe([Execution::RequireApproval, 'alert', []]);
})->with(['modul povolení nedovolí' => ['cizi'], 'modul entitu nezná' => ['neznama']]);

it('střet s dohodou na nové entitě řekne i karta nové dohody a „jednej sama“ ho vyřeší', function () {
    $ban = Rules::written($this->company, 'never_initiate', SiteScopeType::NAME, 'chata', ['forbids' => true]);
    $agreement = fn (array $settles = []): AgreeRule => new AgreeRule('autonomy', 'person', $this->novak, Rules::COMPOSED, 'sentence', ['level' => 'act', 'area' => 'appointments'], settles: $settles);

    expect(CompanyContext::run($this->company->id, fn (): array => array_map(fn (Crossing $crossing): ?string => $crossing->holds->versionId, app(Crossings::class)->of(app(RulesInEffect::class)->assuming($agreement())))))->toBe([$ban]);

    Rules::id(CompanyActions::run($this->company, $agreement([$ban]), actor: Rules::tradesman($this->company)));
    $message = new Act(Effect::Outward, Initiator::Assistant, 'appointments', [new Topic('appointments', trusted: true)], [new Target(SiteScopeType::ref('chata'), Relation::Subject)]);

    expect(Rules::decide($this->company, $message)->execution)->toBe(Execution::Allow);
});
