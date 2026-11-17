<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Myšlení nad zakázkou zakládá návrhy nad zakázkou (#1158, ADR 0044), šev 3 s fake modelem:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Hlídač nad zakázkou oznámí řemeslníkovi | karta nad zakázkou čeká, tah zapíše `acted`, krok deníku nese tah |
 * | Hlídač nad zakázkou se zeptá, další myšlení nad toutéž zakázkou | otázka je ve složce jako čekající věc |
 * | karta nad zakázkou | z karty se přejde do místnosti zákazníka zakázky |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    $this->scene = Appointments::scene();
});

/** Myšlení nad zakázkou scény z podnětu `event`; vrátí model tahu. @param list<Reply> $replies */
function jobThought(Appointments $scene, array $replies): FakeModel
{
    CompanyActions::run($scene->company, new RecordCue('job', $scene->jobId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap($replies);
    app(AssistantTurns::class)->run($scene->company->id, 'job', $scene->jobId, AssistantMode::Watcher);

    return $model;
}

/** @return list<Proposal> */
function jobCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->orderBy('created_at')->get()->all());
}

it('oznámení z myšlení nad zakázkou: karta nad zakázkou čeká, tah tím rozhodl a krok deníku nese tah', function () {
    jobThought($this->scene, [Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Koupelna je hotová, ale není vyfakturovaná.'], id: 'call_notice'), Reply::withText('Hotovo.')]);
    app(EventConsumers::class)->run();

    [$card] = jobCards($this->scene);
    $decision = CompanyContext::run($this->scene->company->id, fn () => AssistantDecision::query()->sole());
    $step = CompanyContext::run($this->scene->company->id, fn () => AssistantStep::query()->where('proposal_id', $card->id)->sole());
    expect(jobCards($this->scene))->toHaveCount(1)
        ->and([$card->type, $card->subject_type, $card->subject_id, $card->status])->toBe(['notice', JobSubject::NAME, $this->scene->jobId, ProposalStatus::Pending])
        ->and([$decision->kind, $decision->proposal_id])->toBe([DecisionKind::Acted, $card->id])
        ->and([$step->kind, $step->turn_id])->toBe([StepKind::Proposed, $decision->turn_id])
        ->and($card->turn_id)->toBe($decision->turn_id);
});

it('otázka z myšlení nad zakázkou: další myšlení nad toutéž zakázkou ji má ve složce jako čekající', function () {
    jobThought($this->scene, [Reply::withToolCall(AskForDecisionTool::NAME, ['question' => 'Mám Novákové připomenout fakturu?'], id: 'call_ask'), Reply::withText('Zeptala jsem se.')]);
    [$question] = jobCards($this->scene);

    $model = jobThought($this->scene, [ReplyTurns::silent()]);

    expect([$question->type, $question->subject_type, $question->subject_id])->toBe(['question', JobSubject::NAME, $this->scene->jobId])
        ->and($model->prompts()[0]->system)->toContain($question->id);
});

it('karta nad zakázkou vede do místnosti zákazníka zakázky; zakázka, která není, místnost nemá a karta nad ní nevznikne', function () {
    $room = CompanyContext::run($this->scene->company->id, fn () => RoomCustomer::roomIdOfPerson($this->scene->customerId));
    $subject = app(ProposalSubjects::class)->get(JobSubject::NAME);
    $missing = (string) Str::uuid7();

    expect(CompanyContext::run($this->scene->company->id, fn () => $subject->roomIds([$this->scene->jobId, $missing])))->toBe([$this->scene->jobId => $room])
        ->and(CompanyContext::run($this->scene->company->id, fn () => $subject->customerId($this->scene->jobId)))->toBe($this->scene->customerId)
        ->and($room)->not->toBeNull()
        ->and(fn () => CompanyContext::run($this->scene->company->id, fn () => $subject->assertExists($missing)))->toThrow(ModelNotFoundException::class);
});
