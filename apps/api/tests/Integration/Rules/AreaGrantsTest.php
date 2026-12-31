<?php

use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\People\Person;
use App\Domain\Rules\AreaGrants;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Initiator;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rules;

// Povolení z karty návrhu (`AreaGrants`): co by zapsalo a co po něm platí. Celou cestu z karty hlídá `AllowFromCardApiTest`.
uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->novak = People::create($this->company, 'Jan Novák', '+420777123456');
    $this->grant = fn (string $area) => app(AreaGrants::class)->agreement($area, AreaGrants::CUSTOMER, Person::ref($this->novak), fake()->uuid());
});

it('povolení, které musí podepsat zařízení, karta nenabídne', function (string $area, bool $lets) {
    $act = new Act(Effect::Internal, Initiator::Assistant, $area, [], [new Target(Person::ref($this->novak), Relation::Subject)]);

    expect(CompanyContext::run($this->company->id, fn (): bool => app(AreaGrants::class)->lets(($this->grant)($area), [$act])))->toBe($lets);
})->with(['peníze' => ['money', false], 'termíny' => ['appointments', true]]);

it('nahrazená dohoda předá povolení, co u jejích střetů řemeslník řekl', function () {
    $ban = Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'quote_follow_ups']));
    $old = Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages'], settles: [$ban]));

    $grant = CompanyContext::run($this->company->id, fn () => ($this->grant)('messages'));

    expect([$grant->rule->supersedes, $grant->rule->settles, $grant->ended])->toBe([$old, [$ban], []]);
});

it('zprávy šablon mají oblast povolení i téma z registru; šablona bez vlastní oblasti bere povolení z tématu', function () {
    expect(app(MessageAreas::class)->ofTemplates())
        ->toContain(['area' => 'messages', 'topic' => 'money'])
        ->toContain(['area' => 'accountant_pack', 'topic' => 'accountant_pack']);
});
