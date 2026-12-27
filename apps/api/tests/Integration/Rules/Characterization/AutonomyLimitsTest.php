<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Document;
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
 * | samostatnost na rozsahu zakázky („u téhle zakázky se ptej“) | zápis ji přijme a brána se u zákazníka té zakázky zeptá (do etapy 2 zápis odmítl `scope_not_allowed`) | `autonomy` platí i na zakázce (§2.3, scénář 15; HOTOVO) | 2 (#2537) |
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

// Od etapy 2 (#2537): samostatnost jde domluvit i na zakázce a „zeptej se“ na ní přebije povolení firmy jen u úkonu o ní.
it('scénář 15: dohodu o samostatnosti zápis přijme i na rozsahu zakázky a brána se pak u zákazníka té zakázky zeptá', function () {
    $company = $this->scene->company;
    Rules::id(Rules::agree($company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
    $other = People::create($company, 'Petr Dvořák', '+420777000222');
    $assistant = Actor::assistantFor($company->id, $this->scene->workerId);
    $before = app(RiskPolicy::class)->decide($assistant, HoldAppointment::class, $this->scene->customerId)->verdict;

    $onJob = CompanyActions::run($company, new AgreeRule(AutonomyKind::NAME, 'job', $this->scene->jobId, '', 'sentence', ['level' => 'ask', 'area' => 'appointments']), actor: Rules::tradesman($company));

    expect($onJob->outcome)->toBe(Outcome::Ok)
        ->and($before)->toBe(Verdict::ExecuteAndNotify)
        // Brána zakázku nezná: úkon se může týkat i té s „zeptej se“.
        ->and(app(RiskPolicy::class)->decide($assistant, HoldAppointment::class, $this->scene->customerId)->verdict)->toBe(Verdict::Propose)
        ->and(app(RiskPolicy::class)->decide($assistant, HoldAppointment::class, $other)->verdict)->toBe(Verdict::ExecuteAndNotify);
})->group('agreements-kept');

// Od etapy 2 (#2537): podpis podmiňuje jen povolení. „Zeptej se“ na zakázce podpis nemá a úkon s podpisem podrží stejně.
it('scénář 15 u úkonu s podpisem: „zeptej se“ o penězích na zakázce podrží vystavení dokladu, které firma podepsaně povolila', function () {
    $company = $this->scene->company;
    Rules::id(Rules::agree($company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'money']));
    $other = People::create($company, 'Petr Dvořák', '+420777000222');
    $assistant = Actor::assistantFor($company->id, $this->scene->workerId);
    $before = app(RiskPolicy::class)->decide($assistant, IssueDocument::class, $this->scene->customerId)->verdict;

    $onJob = CompanyActions::run($company, new AgreeRule(AutonomyKind::NAME, 'job', $this->scene->jobId, '', 'sentence', ['level' => 'ask', 'area' => 'money']), actor: Rules::tradesman($company));

    expect($onJob->outcome)->toBe(Outcome::Ok)
        ->and($before)->toBe(Verdict::ExecuteAndNotify)
        ->and(app(RiskPolicy::class)->decide($assistant, IssueDocument::class, $this->scene->customerId)->verdict)->toBe(Verdict::Propose)
        ->and(app(RiskPolicy::class)->decide($assistant, IssueDocument::class, $other)->verdict)->toBe(Verdict::ExecuteAndNotify);
})->group('agreements-kept');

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
    $gate = app(RiskPolicy::class)->decide($assistant, IssueDocument::class, $novak);

    $result = app(Actions::class)->run(GateCeiling::under($assistant, IssueDocument::class, $novak), Issuing::action($company, $invoice));

    expect($gate->verdict)->toBe($verdict)
        ->and([$result->outcome, $result->data['code'] ?? null])->toBe($outcome)
        ->and(DocumentDrafts::load($company, $invoice)->state)->toBe($state)
        // Úkon bez podpisu (podržení termínu) táž dohoda povolí i nepodepsaná.
        ->and(app(RiskPolicy::class)->decide($assistant, HoldAppointment::class, $novak)->verdict)->toBe(Verdict::ExecuteAndNotify);
})->with([
    'povolení bez podpisu' => [false, Verdict::Propose, [Outcome::Rejected, 'above_ceiling'], Document::DRAFT],
    'podepsané povolení' => [true, Verdict::ExecuteAndNotify, [Outcome::Ok, null], Document::ISSUED],
])->group('agreements-kept');
