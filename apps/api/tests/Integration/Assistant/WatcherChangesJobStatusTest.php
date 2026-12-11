<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\ChangeJobStatus\JobStatusChange;
use App\Domain\Assistant\Tools\ChangeJobStatus\Watcher\ChangeJobStatusOnAnswerTool;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Proposal;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Stav zakázky z odpovědi řemeslníka na otázku myšlení (#1914, díl T2 návrhu; zakladatel 11. 12. 2026: „Rovnou, s krokem
 * v deníku (Doporučeno)“ a „ty asi nechapes ze watcher je "vedomi" bary co pracuje kdyz ona spi - je to porad bara“).
 * Šev 3: fake model, skutečný myslící tah z podnětů, skutečný nástroj `change_job_status_on_answer`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Hlídač se zeptá nad zakázkou nebo místností zákazníka, řemeslník odpoví „padlo“, myšlení zavolá nástroj s odkazem na odpověď | stav ztraceno jménem řemeslníka, krok v deníku za něj, zákazníkovi nic, druhá karta nevznikne |
 * | „padlo“ (ztraceno, zrušeno) u zakázky bez otevřeného dokladu | podnět ze změny stavu se nad uzavřenou zakázkou zahodí, další myslící tah nevznikne |
 * | „hotovo“ (i jiný stav než padlo bez dokladu) | podnět ze změny stavu probudí další myslící tah jako změna z rozhovoru (známá vlastnost); ten už odpověď nemá, takže stav znovu nezmění a krok navíc nevznikne |
 * | „padlo“ u zakázky s čekajícím termínem | stav změněný, termín trvá, výsledek řekne dát vědět řemeslníkovi (varianta Hlídače) |
 * | „vrať ji“ u zakázky vzniklé uzavřené | stav beze změny, výsledek řekne dát vědět řemeslníkovi (varianta Hlídače) |
 * | otázka bez odpovědi | odmítnuto třídou rizika, stav i deník beze změny |
 * | odpověď nad jinou zakázkou téhož zákazníka | odmítnuto |
 * | odpověď, jejíž podnět vzal dřívější tah | odmítnuto |
 *
 * Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

const JOB_STATUS_ANSWER_FORBIDDEN = 'Zákazník tohle změnit nesmí';

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class]);
    Proposals::registerTestModules();
    $this->company = Companies::create('Hájek podlahy');
    $this->room = ReplyTurns::room($this->company);
    $this->person = (string) Rooms::room($this->company, $this->room)->person_id;
    $this->job = Jobs::create($this->company, $this->person);
    $this->tradesman = Proposals::tradesman($this->company);
    BlindFake::knows($this->job, 'zakázku zákazníka místnosti test založil sám; složka ji ukáže, ale test ji nečte');
});

/** Otázka Hlídače „Jak to dopadlo?“ nad subjektem; vrátí ID karty. */
function jobStatusQuestion(Company $company, string $subjectId, string $subjectType): string
{
    $turn = Turns::finished($company, AssistantMode::Watcher, $subjectId, $subjectType);
    $card = Proposals::id(Proposals::send($company, Proposals::make('question', ['kind' => 'text', 'text' => 'Jak to dopadlo u Nováků?', 'options' => ['čekáme', 'padlo']], $subjectId, subjectType: $subjectType, turnId: $turn)));
    BlindFake::knows($card, 'karta, na kterou model v testu odkazuje, je vstup tahu jen přes podnět');
    Turns::drainEvents();

    return $card;
}

function jobStatusAnswer(Company $company, string $tradesman, string $card): void
{
    expect(Proposals::answer($company, $tradesman, $card, ['option' => 'padlo'])->ok())->toBeTrue();
    Turns::drainEvents();
}

/** Myslící tah nad subjektem; odpovědi modelu v pořadí volání. @param list<Reply> $replies */
function jobStatusThought(Company $company, string $subjectId, string $subjectType, array $replies): FakeModel
{
    $model = FakeModel::swap($replies);
    app(AssistantTurns::class)->run($company->id, $subjectType, $subjectId, AssistantMode::Watcher);

    return $model;
}

/** @param array<string, mixed> $input */
function jobStatusCall(string $job, string $card, array $input = []): Reply
{
    return Reply::withToolCall(ChangeJobStatusOnAnswerTool::NAME, ['card_id' => $card, 'job_id' => "jobs/{$job}", 'status' => 'lost', 'close_reason' => 'customer_rejected', 'note' => null, ...$input], id: 'call_job_status');
}

/** Podnět nad subjektem z události, která s odpovědí na kartu nesouvisí (třeba zákazník napsal „zakázka padla“). */
function jobStatusOtherCue(Company $company, string $subjectId, string $subjectType): void
{
    CompanyActions::run($company, new RecordCue($subjectType, $subjectId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
}

/** Za koho jsou zapsané kroky „udělal“ za změnu stavu zakázky (`actor_kind:actor_id` příkazu kroku). @return list<string> */
function jobStatusStepActors(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantStep::query()->where('result->change', 'job_status_changed')->get()
        ->map(fn (AssistantStep $step) => DB::table('action_invocations')->where('id', $step->action_invocation_id)->get(['actor_kind', 'actor_id'])->map(fn ($row) => "{$row->actor_kind}:{$row->actor_id}")->first())->values()->all());
}

function jobStatusCards(Company $company): int
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->count());
}

it('„padlo“ na otázku myšlení: stav je ztraceno jménem řemeslníka, krok v deníku za něj, zákazníkovi nic, druhá karta nevznikne', function (string $subjectType) {
    $subjectId = $subjectType === 'job' ? $this->job : $this->room;
    $card = jobStatusQuestion($this->company, $subjectId, $subjectType);
    jobStatusAnswer($this->company, $this->tradesman, $card);

    $model = jobStatusThought($this->company, $subjectId, $subjectType, [jobStatusCall($this->job, $card), ReplyTurns::silent()]);
    $job = Jobs::load($this->company, $this->job);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(ChangeJobStatusOnAnswerTool::CHANGED, 'enquiry', 'lost'), false])
        ->and($job->status)->toBe(JobStatus::Lost)
        ->and($job->close_reason)->toBe(CloseReason::CustomerRejected)
        ->and($job->status_overridden)->toBeTrue()
        ->and(jobStatusStepActors($this->company))->toBe(["assistant:{$this->tradesman}"])
        ->and(Turns::outbound($this->company, $this->room))->toBe([])
        ->and(jobStatusCards($this->company))->toBe(1);
})->with(['job', 'room']);

it('otázka bez odpovědi: myšlení stav nezmění, odmítne to třída rizika', function () {
    $card = jobStatusQuestion($this->company, $this->job, 'job');
    jobStatusOtherCue($this->company, $this->job, 'job');

    $model = jobStatusThought($this->company, $this->job, 'job', [jobStatusCall($this->job, $card), ReplyTurns::silent()]);

    [$text, $error] = ReplyTurns::results($model)[0];
    expect($error)->toBeTrue()
        ->and($text)->toContain(JOB_STATUS_ANSWER_FORBIDDEN)
        ->and(Jobs::load($this->company, $this->job)->status)->toBe(JobStatus::Enquiry)
        ->and(jobStatusStepActors($this->company))->toBe([]);
});

it('odpověď nad jinou zakázkou téhož zákazníka: stav téhle zakázky se nezmění', function () {
    $other = Jobs::create($this->company, $this->person, 'Kuchyň Nováková');
    $card = jobStatusQuestion($this->company, $other, 'job');
    jobStatusAnswer($this->company, $this->tradesman, $card);

    $model = jobStatusThought($this->company, $other, 'job', [jobStatusCall($this->job, $card), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toContain(JOB_STATUS_ANSWER_FORBIDDEN)
        ->and(Jobs::load($this->company, $this->job)->status)->toBe(JobStatus::Enquiry)
        ->and(Jobs::load($this->company, $other)->status)->toBe(JobStatus::Enquiry)
        ->and(jobStatusStepActors($this->company))->toBe([]);
});

it('odpověď, jejíž podnět vzal dřívější tah: další myšlení z jiného podnětu stav nezmění', function () {
    $card = jobStatusQuestion($this->company, $this->room, 'room');
    jobStatusAnswer($this->company, $this->tradesman, $card);
    jobStatusThought($this->company, $this->room, 'room', [ReplyTurns::silent()]);
    jobStatusOtherCue($this->company, $this->room, 'room');

    $model = jobStatusThought($this->company, $this->room, 'room', [jobStatusCall($this->job, $card), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toContain(JOB_STATUS_ANSWER_FORBIDDEN)
        ->and(Jobs::load($this->company, $this->job)->status)->toBe(JobStatus::Enquiry)
        ->and(jobStatusStepActors($this->company))->toBe([]);
});

it('„padlo“ bez otevřeného dokladu další myslící tah nebudí: podnět ze změny stavu se nad uzavřenou zakázkou zahodí', function () {
    $card = jobStatusQuestion($this->company, $this->job, 'job');
    jobStatusAnswer($this->company, $this->tradesman, $card);
    jobStatusThought($this->company, $this->job, 'job', [jobStatusCall($this->job, $card), ReplyTurns::silent()]);
    $woken = Queue::pushed(RunAssistantTurn::class)->count();

    Turns::drainEvents();
    $changed = (string) CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('type', 'job.status_changed')->value('id'));
    $cue = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('source_ref', $changed)->sole());

    expect($cue->status)->toBe(CueStatus::Dropped)
        ->and($cue->drop_reason)->toBe(CueDropReason::SubjectClosed)
        ->and(Queue::pushed(RunAssistantTurn::class)->count())->toBe($woken);
});

it('„hotovo“ další myslící tah probudí jako změna z rozhovoru, ten už odpověď nemá: stav znovu nezmění a krok navíc nevznikne', function () {
    $card = jobStatusQuestion($this->company, $this->job, 'job');
    jobStatusAnswer($this->company, $this->tradesman, $card);
    $done = ['status' => 'completed', 'close_reason' => null];
    jobStatusThought($this->company, $this->job, 'job', [jobStatusCall($this->job, $card, $done), ReplyTurns::silent()]);
    $woken = Queue::pushed(RunAssistantTurn::class)->count();

    Turns::drainEvents();
    $changed = (string) CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('type', 'job.status_changed')->value('id'));
    $cue = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('source_ref', $changed)->sole());
    $wokenAgain = Queue::pushed(RunAssistantTurn::class)->count();

    $model = jobStatusThought($this->company, $this->job, 'job', [jobStatusCall($this->job, $card, $done), ReplyTurns::silent()]);

    expect($cue->status)->toBe(CueStatus::Pending)
        ->and($wokenAgain)->toBeGreaterThan($woken)
        ->and(ReplyTurns::results($model)[0][0])->toContain(JOB_STATUS_ANSWER_FORBIDDEN)
        ->and(Jobs::load($this->company, $this->job)->status)->toBe(JobStatus::Completed)
        ->and(jobStatusStepActors($this->company))->toBe(["assistant:{$this->tradesman}"]);
});

it('„padlo“ u zakázky s čekajícím termínem: stav je ztraceno, termín trvá a výsledek řekne dát vědět řemeslníkovi', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene($this->company, '602999111', $this->tradesman);
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    BlindFake::knows($scene->jobId, 'zakázka s termínem z přípravy testu');
    $card = jobStatusQuestion($this->company, $scene->jobId, 'job');
    jobStatusAnswer($this->company, $this->tradesman, $card);

    $model = jobStatusThought($this->company, $scene->jobId, 'job', [jobStatusCall($scene->jobId, $card), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(ChangeJobStatusOnAnswerTool::CHANGED, 'enquiry', 'lost').' '.ChangeJobStatusOnAnswerTool::LIVE_APPOINTMENT, false])
        ->and(Jobs::load($this->company, $scene->jobId)->status)->toBe(JobStatus::Lost);
});

it('„vrať ji“ u zakázky vzniklé uzavřené: stav se nezmění a výsledek řekne dát vědět řemeslníkovi', function () {
    $closed = (string) Jobs::asTradesman($this->company, new CreateJob($this->person, 'Stará koupelna', status: JobStatus::Completed))->data['job_id'];
    BlindFake::knows($closed, 'zakázka založená rovnou dokončená z přípravy testu');
    $card = jobStatusQuestion($this->company, $closed, 'job');
    jobStatusAnswer($this->company, $this->tradesman, $card);

    $model = jobStatusThought($this->company, $closed, 'job', [jobStatusCall($closed, $card, ['status' => JobStatusChange::REOPEN, 'close_reason' => null]), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe([ChangeJobStatusOnAnswerTool::NOT_REOPENABLE_CLOSED, true])
        ->and(Jobs::load($this->company, $closed)->status)->toBe(JobStatus::Completed);
});
