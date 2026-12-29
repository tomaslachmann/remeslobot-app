<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\ReleasePaper;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\Rules;

/*
 * Akce nad záznamem jedné zakázky (termín, koncept dokladu, dokument) svou zakázku zná ze záznamu a dohodám ji říká jistě
 * (`HasTargets`, #2537): rozhoduje dohoda na ní, ne dohoda na jiné zakázce téhož zákazníka. Stejně jako podržení termínu
 * (`DeclaredTargetsCeilingTest`, `CompositionTest`).
 *
 * | Zákazník | Zakázka | Povolí dohoda akci |
 * |---|---|---|
 * | sama | – | ano |
 * | sama | zakázka záznamu: zeptej se | ne |
 * | sama | jiná otevřená zakázka zákazníka: zeptej se | ano |
 * | – | zakázka záznamu: sama | ano |
 * | sama | zakázka záznamu, už zavřená: zeptej se | ne |
 * | sama | zakázka záznamu: sama nepiš | ano (akce sama nic neposílá) |
 *
 * Samostatnost na zakázce řemeslník zatím dát neumí (`AutonomyKind::scopeTypes()`, poslední test), test ji proto zapisuje
 * rovnou do databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-03 10:00'));
    $this->scene = Appointments::scene();
    $this->other = Jobs::create($this->scene->company, $this->scene->customerId, 'Kuchyň');
});

dataset('akce nad záznamem', [
    'jiný čas termínu' => [ProposeAppointmentTime::class, 'appointments'],
    'potvrzení nabídnutého času' => [AcceptOfferedTime::class, 'appointments'],
    'uvolnění termínu' => [ReleaseAppointment::class, 'appointments'],
    'zrušení termínu' => [CancelForTradesman::class, 'appointments'],
    'vystavení dokladu' => [IssueDocument::class, 'money'],
    'odeslání dokumentu' => [ReleasePaper::class, 'papers'],
]);

/** Odeslání nového dokumentu zakázky `$job`, nebo bez ní člověka `$person`. */
function releaseOfPaper(Appointments $scene, ?string $job, ?string $person): ReleasePaper
{
    $paper = CompanyActions::run($scene->company, new CreatePaper($job, $person, 'Záruční list', [['type' => 'paragraph', 'slots' => ['text' => 'Záruka je 24 měsíců.']]], ['company']), actor: $scene->tradesman());

    return new ReleasePaper(CompanyActions::string($paper->data['paper_id'] ?? null, 'Dokument nevznikl.'), (string) Str::uuid7());
}

/** Akce `$type` nad novým záznamem zakázky scény. */
function actionOnRecord(Appointments $scene, string $type): Action
{
    if ($type === IssueDocument::class) {
        return IssueDocument::direct(DocumentDrafts::create($scene->company, job: $scene->jobId), 1, 1, 'otisk');
    }
    if ($type === ReleasePaper::class) {
        return releaseOfPaper($scene, $scene->jobId, null);
    }
    $appointment = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    return match ($type) {
        ProposeAppointmentTime::class => new ProposeAppointmentTime($appointment, [Appointments::slot('2026-11-12 09:00')]),
        AcceptOfferedTime::class => new AcceptOfferedTime($appointment, 1),
        ReleaseAppointment::class => new ReleaseAppointment($appointment),
        CancelForTradesman::class => new CancelForTradesman($appointment, 1),
    };
}

/** Platná dohoda o samostatnosti na rozsahu, podepsaná (povolení peněz platí jen podepsané, #1617); zapsaná rovnou do databáze. */
function scopeAgreement(Appointments $scene, string $scope, string $id, string $level, string $area): void
{
    $row = Rules::row($scene->company, Rules::identity($scene->company), AutonomyKind::NAME, 'Dohoda z přípravy testu.', '[2026-01-01 00:00+00,)', $scope, $id);
    Rules::run($scene->company, new InsertRow('rule_versions', [...$row, 'params' => json_encode(['level' => $level, 'topic' => $area]), 'signed_key_fingerprint' => str_repeat('a', 64)]));
}

/** Akce `$type` nad záznamem, který není nikde. */
function missingRecord(string $type): Action
{
    $id = (string) Str::uuid7();

    return match ($type) {
        ProposeAppointmentTime::class => new ProposeAppointmentTime($id, [Appointments::slot('2026-11-12 09:00')]),
        AcceptOfferedTime::class => new AcceptOfferedTime($id, 1),
        ReleaseAppointment::class => new ReleaseAppointment($id),
        CancelForTradesman::class => new CancelForTradesman($id, 1),
        IssueDocument::class => IssueDocument::direct($id, 1, 1, 'otisk'),
        ReleasePaper::class => new ReleasePaper($id, (string) Str::uuid7()),
    };
}

it('akci nad záznamem zakázky povolí nebo podrží dohoda na zakázce toho záznamu', function (string $type, string $area, bool $personActs, ?string $level, bool $own, bool $closed, bool $granted) {
    $company = $this->scene->company;
    $action = actionOnRecord($this->scene, $type);
    $job = $own ? $this->scene->jobId : $this->other;
    if ($personActs) {
        Rules::agree($company, AutonomyKind::NAME, 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'act', 'area' => $area]);
    }
    if ($level === 'never') {
        Rules::agree($company, 'never_initiate', 'job', $job, Rules::COMPOSED, ['forbids' => true]);
    } elseif ($level !== null) {
        scopeAgreement($this->scene, 'job', $job, $level, $area);
    }
    if ($closed) {
        Appointments::ok(CompanyActions::run($company, new OverrideJobStatus($job, JobStatus::Lost, Jobs::load($company, $job)->version, CloseReason::CustomerRejected)));
    }

    expect(CompanyContext::run($company->id, fn (): bool => app(RiskPolicy::class)->decideAction($this->scene->assistantFor(), $action)->granted))->toBe($granted);
})->with('akce nad záznamem')->with([
    'zákazník „sama“' => [true, null, true, false, true],
    'zakázka záznamu „zeptej se“' => [true, 'ask', true, false, false],
    'jiná zakázka „zeptej se“' => [true, 'ask', false, false, true],
    'jen zakázka záznamu „sama“' => [false, 'act', true, false, true],
    'zavřená zakázka záznamu „zeptej se“' => [true, 'ask', true, true, false],
    'zakázka záznamu „sama nepiš“' => [true, 'never', true, false, true],
])->group('agreements-kept');

it('záznam bez zakázky: rozhoduje jeho člověk, dohoda na zakázce téhož zákazníka ani na jiném člověku ne', function (string $type, string $area, string $who, string $scope, string $level, bool $granted) {
    $company = $this->scene->company;
    $action = $type === IssueDocument::class
        ? IssueDocument::direct(CompanyActions::string(CompanyActions::run($company, CreateDocumentDraft::forPerson($this->scene->customerId, InvoiceType::NAME))->data['document_id'] ?? null, 'Koncept nevznikl.'), 1, 1, 'otisk')
        : releaseOfPaper($this->scene, null, $this->scene->customerId);
    $id = $scope === 'job' ? $this->scene->jobId : ($who === 'on' ? $this->scene->customerId : $this->scene->otherCustomer()->customerId);
    if ($level === 'ask') {
        Rules::agree($company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => $area]);
    }
    scopeAgreement($this->scene, $scope, $id, $level, $area);

    expect(CompanyContext::run($company->id, fn (): bool => app(RiskPolicy::class)->decideAction($this->scene->assistantFor(), $action)->granted))->toBe($granted);
})->with([
    'vystavení dokladu' => [IssueDocument::class, 'money'],
    'odeslání dokumentu' => [ReleasePaper::class, 'papers'],
])->with([
    'on „sama“' => ['on', 'person', 'act', true],
    'firma „sama“, on „zeptej se“' => ['on', 'person', 'ask', false],
    'jiný člověk „sama“' => ['jiný', 'person', 'act', false],
    'firma „sama“, jiný člověk „zeptej se“' => ['jiný', 'person', 'ask', true],
    'jen jeho zakázka „sama“' => ['on', 'job', 'act', false],
    'firma „sama“, jeho zakázka „zeptej se“' => ['on', 'job', 'ask', true],
])->group('agreements-kept');

it('akce nad záznamem, který ve firmě není, o dohodách nerozhodne: 404 jako akce sama', function (string $type, string $area, bool $foreign) {
    $action = $foreign ? actionOnRecord(Appointments::scene(), $type) : missingRecord($type);

    expect(fn () => CompanyContext::run($this->scene->company->id, fn () => app(RiskPolicy::class)->decideAction($this->scene->assistantFor(), $action)))->toThrow(ModelNotFoundException::class);
})->with('akce nad záznamem')->with(['záznam jiné firmy' => [true], 'záznam neexistuje' => [false]])->group('agreements-kept');

it('dohodu o samostatnosti na zakázce řemeslník uzavřít nemůže, takže řádky s ní jsou dnes nedosažitelné', function (string $type, string $area, string $level) {
    $agreed = Rules::agree($this->scene->company, AutonomyKind::NAME, 'job', $this->scene->jobId, Rules::COMPOSED, ['level' => $level, 'area' => $area]);

    expect([$agreed->outcome, $agreed->data['code'] ?? null])->toBe([Outcome::Rejected, 'scope_not_allowed']);
})->with('akce nad záznamem')->with(['ask', 'act'])->group('agreements-kept');
