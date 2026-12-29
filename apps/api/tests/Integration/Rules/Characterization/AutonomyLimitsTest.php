<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Document;
use App\Domain\People\Person;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533; scénáře 15 a 37 přílohy ADR 0051): hranice dohody o samostatnosti.
 * Podepsanou dohodu a kartu s podpisem drží `SignedAutonomyTest`, úkony bez oblasti a zákazníka mimo firmu
 * `AutonomyAgreementsTest`.
 *
 * | Situace | Dnes | Cíl | Etapa |
 * |---|---|---|---|
 * | samostatnost na rozsahu zakázky („u téhle zakázky se ptej“) | zápis odmítne `scope_not_allowed` | `autonomy` platí i na zakázce (§2.3, scénář 15) | 2 (#2537) |
 * | povolení peněz uložené bez podpisu, Bára za řemeslníka vystavuje fakturu (scénář 37) | brána navrhne, akce bez podpisu neproběhne a faktura zůstane konceptem; s podepsaným povolením se vystaví | stejně: `require_approval` s podpisem (DRŽÍ) | 2 (#2537) |
 *
 * Aktér bez firmy tu test nemá: bez firmy je jen uživatel (`Actor::user`) a třída rizika „ptej se, dokud není povoleno“
 * se u něj na povolení neptá, takže pojistka v `AutonomyRules` není veřejným vstupem dosažitelná.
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

// DRŽÍ i po etapě 2 (#2537): podpis nahradí jen dohoda, kterou řemeslník podepsal.
it('scénář 37: fakturu Bára za řemeslníka vystaví bez podpisu jen podle podepsaného povolení; s nepodepsaným brána jen navrhne a faktura zůstane konceptem', function (bool $signed, Verdict $verdict, array $outcome, string $state) {
    $company = $this->scene->company;
    if ($signed) {
        Rules::id(Rules::agree($company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'act']));
    } else {
        Rules::run($company, new InsertRow('rule_versions', [...Rules::row($company, Rules::identity($company), AutonomyKind::NAME, 'Ve všem jednej sama.', '[2026-11-01 00:00+00,)'), 'params' => json_encode(['level' => 'act'])]));
    }
    $novak = People::create($company, 'Jan Novák', '+420777000111');
    $invoice = DocumentDrafts::create($company, job: Jobs::create($company, $novak));
    DocumentDrafts::addLine($company, $invoice);
    $assistant = Actor::assistantFor($company->id, $this->scene->workerId);
    $gate = app(RiskPolicy::class)->decideFor($assistant, IssueDocument::class, [new Target(Person::ref($novak), Relation::Subject)]);

    $result = app(Actions::class)->run(GateCeiling::under($assistant, IssueDocument::class, $novak), Issuing::action($company, $invoice));

    expect($gate->verdict)->toBe($verdict)
        ->and([$result->outcome, $result->data['code'] ?? null])->toBe($outcome)
        ->and(DocumentDrafts::load($company, $invoice)->state)->toBe($state)
        // Úkon bez podpisu (podržení termínu) táž dohoda povolí i nepodepsaná.
        ->and(app(RiskPolicy::class)->decideFor($assistant, HoldAppointment::class, [new Target(Person::ref($novak), Relation::Subject)])->verdict)->toBe(Verdict::ExecuteAndNotify);
})->with([
    'povolení bez podpisu' => [false, Verdict::Propose, [Outcome::Rejected, 'above_ceiling'], Document::DRAFT],
    'podepsané povolení' => [true, Verdict::ExecuteAndNotify, [Outcome::Ok, null], Document::ISSUED],
])->group('agreements-kept');
