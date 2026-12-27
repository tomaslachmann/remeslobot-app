<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533; scénáře 15 a 37 přílohy ADR 0051): hranice dohody o samostatnosti.
 * Podepsanou dohodu a kartu s podpisem drží `SignedAutonomyTest`, úkony bez oblasti a zákazníka mimo firmu
 * `AutonomyAgreementsTest`.
 *
 * | Situace | Dnes | Cíl | Etapa |
 * |---|---|---|---|
 * | samostatnost na rozsahu zakázky („u téhle zakázky se ptej“) | zápis odmítne `scope_not_allowed` | `autonomy` platí i na zakázce (§2.3, scénář 15) | 2 (#2537) |
 * | aktér bez firmy (uživatel mimo firmu) při dohodě „ve všem jednej sama“ | povolení oblasti nedostane | stejně | 2 (#2537) |
 * | povolení peněz uložené bez podpisu, vystavení faktury (scénář 37) | návrh, který čeká na podpis; úkon bez podpisu táž dohoda povolí | stejně: `require_approval` s podpisem | 2 (#2537) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
});

// DNES, změní etapa 2 (#2537): samostatnost na zakázce dnes uložit nejde, omezení skončí jako volná věta nebo šířeji.
it('dohodu o samostatnosti na rozsahu zakázky zápis odmítne; na člověku ji přijme', function () {
    $company = $this->scene->company;
    $params = ['level' => 'ask', 'area' => 'appointments'];

    $onJob = CompanyActions::run($company, new AgreeRule(AutonomyKind::NAME, 'job', $this->scene->jobId, '', 'sentence', $params), actor: Rules::tradesman($company));
    $onPerson = CompanyActions::run($company, new AgreeRule(AutonomyKind::NAME, 'person', $this->scene->customerId, '', 'sentence', $params), actor: Rules::tradesman($company));

    expect([$onJob->outcome, $onJob->data['code'] ?? null])->toBe([Outcome::Rejected, 'scope_not_allowed'])
        ->and($onPerson->outcome)->toBe(Outcome::Ok);
})->group('agreements-today');

// DNES, změní etapa 2 (#2537): podpis dnes hlídá čtení dohody (`signed`), ne jen její zápis.
it('scénář 37: povolení „ve všem“ uložené bez podpisu fakturu nevystaví, Bára se zeptá; termín podle něj podrží sama', function () {
    $company = $this->scene->company;
    $row = [...Rules::row($company, Rules::identity($company), AutonomyKind::NAME, 'Ve všem jednej sama a dej vědět.', '[2026-11-01 00:00+00,)'), 'params' => json_encode(['level' => 'do_and_tell'])];
    Rules::run($company, new InsertRow('rule_versions', $row));
    $assistant = Actor::assistantFor($company->id, $this->scene->workerId);

    expect(Rules::stored($company, $row['id'])['signed_key_fingerprint'])->toBeNull()
        ->and(app(RiskPolicy::class)->decide($assistant, IssueDocument::class, $this->scene->customerId)->verdict)->toBe(Verdict::Propose)
        ->and(app(RiskPolicy::class)->decide($assistant, HoldAppointment::class, $this->scene->customerId)->verdict)->toBe(Verdict::ExecuteAndNotify);
})->group('agreements-today');

// DNES, změní etapa 2 (#2537): kdykoli se nedá přečíst, komu úkon patří, povolení se nedá.
it('aktér bez firmy povolení oblasti nedostane ani při dohodě „ve všem jednej sama“; parťák firmy ano', function () {
    Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'alone']));
    $permissions = app(AreaPermissions::class);

    expect($permissions->granted(Actor::user($this->scene->workerId), HoldAppointment::class, $this->scene->customerId))->toBeFalse()
        ->and($permissions->granted(Actor::assistant($this->scene->company->id), HoldAppointment::class, $this->scene->customerId))->toBeTrue();
})->group('agreements-today');
