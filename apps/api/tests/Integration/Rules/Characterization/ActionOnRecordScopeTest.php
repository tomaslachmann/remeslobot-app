<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\ReleasePaper;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2537): akce nad záznamem jedné zakázky (termín, koncept dokladu, dokument) o dohodách
 * dnes rozhoduje jako „něco u zákazníka, a čeho přesně, se neví“, i když zakázku záznamu zná. Podržení termínu, které
 * svou zakázku říká jistě (`HasTargets`), se v označených řádcích chová jinak (`DeclaredTargetsCeilingTest`,
 * `CompositionTest`).
 *
 * | Zákazník | Zakázka | Povolí dohoda akci dnes | S jistou zakázkou záznamu |
 * |---|---|---|---|
 * | sama | – | ano | stejně |
 * | sama | zakázka záznamu: zeptej se | ne | stejně |
 * | sama | jiná otevřená zakázka zákazníka: zeptej se | ne | ano |
 * | – | zakázka záznamu: sama | ne | ano |
 * | sama | zakázka záznamu, už zavřená: zeptej se | ano | ne |
 * | sama | zakázka záznamu: sama nepiš | ano (akce sama nic neposílá) | stejně |
 *
 * Samostatnost na zakázce řemeslník zatím dát neumí (`AutonomyKind::scopeTypes()`), test ji zapisuje rovnou do databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-03 10:00'));
    $this->scene = Appointments::scene();
    $this->other = Jobs::create($this->scene->company, $this->scene->customerId, 'Kuchyň');
});

/** Akce `$type` nad novým záznamem zakázky scény. */
function actionOnRecord(Appointments $scene, string $type): Action
{
    if ($type === IssueDocument::class) {
        return IssueDocument::direct(DocumentDrafts::create($scene->company, job: $scene->jobId), 1, 1, 'otisk');
    }
    if ($type === ReleasePaper::class) {
        $paper = CompanyActions::run($scene->company, new CreatePaper($scene->jobId, null, 'Záruční list', [['type' => 'paragraph', 'slots' => ['text' => 'Záruka je 24 měsíců.']]], ['company']), actor: $scene->tradesman());

        return new ReleasePaper(CompanyActions::string($paper->data['paper_id'] ?? null, 'Dokument nevznikl.'), (string) Str::uuid7());
    }
    $appointment = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    return match ($type) {
        ProposeAppointmentTime::class => new ProposeAppointmentTime($appointment, [Appointments::slot('2026-11-12 09:00')]),
        AcceptOfferedTime::class => new AcceptOfferedTime($appointment, 1),
        ReleaseAppointment::class => new ReleaseAppointment($appointment),
        CancelForTradesman::class => new CancelForTradesman($appointment, 1),
    };
}

it('akci nad záznamem zakázky dnes povolí nebo podrží dohoda takhle', function (string $type, string $area, bool $personActs, ?string $level, bool $own, bool $closed, bool $granted) {
    $company = $this->scene->company;
    $action = actionOnRecord($this->scene, $type);
    $job = $own ? $this->scene->jobId : $this->other;
    if ($personActs) {
        Rules::agree($company, AutonomyKind::NAME, 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'act', 'area' => $area]);
    }
    if ($level === 'never') {
        Rules::agree($company, 'never_initiate', 'job', $job, Rules::COMPOSED, ['forbids' => true]);
    } elseif ($level !== null) {
        // Povolení peněz platí jen podepsané (#1617).
        $row = Rules::row($company, Rules::identity($company), AutonomyKind::NAME, 'Dohoda z přípravy testu.', '[2026-01-01 00:00+00,)', 'job', $job);
        Rules::run($company, new InsertRow('rule_versions', [...$row, 'params' => json_encode(['level' => $level, 'topic' => $area]), 'signed_key_fingerprint' => str_repeat('a', 64)]));
    }
    if ($closed) {
        Appointments::ok(CompanyActions::run($company, new OverrideJobStatus($job, JobStatus::Lost, Jobs::load($company, $job)->version, CloseReason::CustomerRejected)));
    }

    expect(CompanyContext::run($company->id, fn (): bool => app(RiskPolicy::class)->decideAction($this->scene->assistantFor(), $action)->granted))->toBe($granted);
})->with([
    'jiný čas termínu' => [ProposeAppointmentTime::class, 'appointments'],
    'potvrzení nabídnutého času' => [AcceptOfferedTime::class, 'appointments'],
    'uvolnění termínu' => [ReleaseAppointment::class, 'appointments'],
    'zrušení termínu' => [CancelForTradesman::class, 'appointments'],
    'vystavení dokladu' => [IssueDocument::class, 'money'],
    'odeslání dokumentu' => [ReleasePaper::class, 'papers'],
])->with([
    'zákazník „sama“' => [true, null, true, false, true],
    'zakázka záznamu „zeptej se“' => [true, 'ask', true, false, false],
    'jiná zakázka „zeptej se“' => [true, 'ask', false, false, false],
    'jen zakázka záznamu „sama“' => [false, 'act', true, false, false],
    'zavřená zakázka záznamu „zeptej se“' => [true, 'ask', true, true, true],
    'zakázka záznamu „sama nepiš“' => [true, 'never', true, false, true],
])->group('agreements-today');
