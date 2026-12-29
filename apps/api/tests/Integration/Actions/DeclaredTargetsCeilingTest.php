<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\BuildExport;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\ReleasePaper;
use App\Domain\Papers\Paper;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Jobs;
use Tests\Support\Rules;

uses(CleanDatabase::class);

/*
 * Akce, která své cíle říká sama (`HasTargets`), má o dohodách jedno rozhodnutí: strop verdiktu při spuštění
 * (`Actions::run()`) ho čte ze stejného popisu akce jako schválení karty dohodou (`RiskPolicy::decideAction()`).
 * Rozsah stropu (zákazník, zakázka) se dál hlídá zvlášť.
 */
beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/declared-targets-'.Str::uuid7()]);
    Queue::fake([BuildExport::class, RenderDocumentPdf::class]);
    $this->travelTo(Appointments::at('2026-11-03 10:00'));
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->run = function (object $action, string $personId): array {
        $actor = Actor::assistantFor($this->company->id, $this->scene->workerId)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, $personId, true));
        $result = CompanyActions::run($this->company, $action, actor: $actor);

        $granted = CompanyContext::run($this->company->id, fn (): bool => app(RiskPolicy::class)->decideAction(Actor::assistantFor($this->company->id, $this->scene->workerId), $action)->granted);

        return [$granted, $result->outcome, $result->data['code'] ?? null];
    };
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

it('podržení termínu pod stropem: rozhoduje jeho zakázka, „zeptej se“ na jiné zakázce zákazníka ho nedrží', function () {
    $other = Jobs::create($this->company, $this->scene->customerId, 'Kuchyň');
    Rules::agree($this->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);
    Rules::written($this->company, 'autonomy', 'job', $other, ['level' => 'ask', 'topic' => 'appointments']);
    $hold = fn (string $job, string $at): HoldAppointment => new HoldAppointment($job, $this->scene->workerId, AppointmentKind::Survey, [Appointments::slot($at)]);

    expect(($this->run)($hold($this->scene->jobId, '2026-11-11 09:00'), $this->scene->customerId))->toBe([true, Outcome::Ok, null])
        ->and(($this->run)($hold($other, '2026-11-12 09:00'), $this->scene->customerId))->toBe([false, Outcome::Rejected, VerdictCeiling::ABOVE_CEILING]);
});

it('balík pro účetní pod stropem: z akce odejde e-mail, takže ji drží i zákaz účetní sama psát', function () {
    $accountant = AccountantPacks::accountant($this->company);
    $export = AccountantPacks::ready($this->company);
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'accountant_pack']);

    expect(($this->run)(new SharePack($export, $accountant), $accountant))->toBe([true, Outcome::Ok, null]);

    Rules::agree($this->company, 'never_initiate', 'person', $accountant, Rules::COMPOSED, ['forbids' => true]);

    expect(($this->run)(new SharePack(AccountantPacks::ready($this->company, '2026-09-01'), $accountant), $accountant))->toBe([false, Outcome::Rejected, VerdictCeiling::ABOVE_CEILING]);
});

it('akce nad záznamem pod stropem: rozhoduje zakázka záznamu, ne jiná zakázka téhož zákazníka', function (string $area, Closure $action, Outcome $outcome, ?string $code) {
    $other = Jobs::create($this->company, $this->scene->customerId, 'Kuchyň');
    Rules::agree($this->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'act', 'area' => $area]);
    Rules::written($this->company, 'autonomy', 'job', $other, ['level' => 'ask', 'topic' => $area]);

    expect(($this->run)($action($this->scene, $this->scene->jobId, '2026-11-11 09:00'), $this->scene->customerId))->toBe([true, $outcome, $code])
        ->and(($this->run)($action($this->scene, $other, '2026-11-12 09:00'), $this->scene->customerId))->toBe([false, Outcome::Rejected, VerdictCeiling::ABOVE_CEILING]);
})->with([
    'jiný čas' => ['appointments', fn (Appointments $scene, string $job, string $at) => new ProposeAppointmentTime(offeredAppointment($scene, $job, $at), [Appointments::slot('2026-11-13 09:00')], 1), Outcome::Ok, null],
    'uvolnění' => ['appointments', fn (Appointments $scene, string $job, string $at) => new ReleaseAppointment(offeredAppointment($scene, $job, $at), 1), Outcome::Ok, null],
    'zrušení' => ['appointments', fn (Appointments $scene, string $job, string $at) => new CancelForTradesman(offeredAppointment($scene, $job, $at), 1), Outcome::Ok, null],
    // Strop akci pustí a odmítne ji až ona sama: za zákazníka smí potvrdit jen Bára v jeho rozhovoru, dokument nemá PDF
    // a firma účet pro fakturu.
    'potvrzení nabídnutého času' => ['appointments', fn (Appointments $scene, string $job, string $at) => new AcceptOfferedTime(offeredAppointment($scene, $job, $at), 1), Outcome::Rejected, AcceptOfferedTime::NOT_OFFERED],
    'odeslání dokumentu' => ['papers', function (Appointments $scene, string $job) {
        $paper = CompanyActions::string(CompanyActions::run($scene->company, new CreatePaper($job, null, 'Záruční list', [['type' => 'paragraph', 'slots' => ['text' => 'Záruka je 24 měsíců.']]], []), actor: $scene->tradesman())->data['paper_id'] ?? null, 'Dokument nevznikl.');

        return new ReleasePaper($paper, CompanyContext::run($scene->company->id, fn () => Paper::query()->findOrFail($paper)->latestVersion()->id));
    }, Outcome::Rejected, ReleasePaper::NOT_READY],
    'vystavení dokladu' => ['money', function (Appointments $scene, string $job) {
        DocumentDrafts::addLine($scene->company, $invoice = DocumentDrafts::create($scene->company, job: $job));

        return IssueDocument::direct($invoice, 1, 1, 'otisk');
    }, Outcome::Rejected, 'bank_account_required'],
]);

/** Čas `$at`, který řemeslník nabídl zákazníkovi zakázky `$job`; vrátí ID termínu. */
function offeredAppointment(Appointments $scene, string $job, string $at): string
{
    $hold = new HoldAppointment($job, $scene->workerId, AppointmentKind::Survey, [Appointments::slot($at)]);

    return CompanyActions::string(CompanyActions::run($scene->company, $hold, actor: $scene->tradesman())->data['appointment_id'] ?? null, 'Termín nevznikl.');
}
