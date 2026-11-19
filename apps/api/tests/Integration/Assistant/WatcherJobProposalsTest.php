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
use App\Domain\Proposals\Internal\ProposalCustomer;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Job\JobSubject;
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
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Proposals;

/*
 * Myšlení nad zakázkou zakládá návrhy nad zakázkou (#1158, ADR 0044), šev 3 s fake modelem:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Hlídač nad zakázkou oznámí řemeslníkovi | karta nad zakázkou čeká, tah zapíše `acted`, krok deníku nese tah |
 * | Hlídač nad zakázkou se zeptá, další myšlení nad toutéž zakázkou | otázka je ve složce jako čekající věc |
 * | stejné oznámení nad zakázkou ještě čeká | `already_pending`, nad jinou zakázkou projde |
 * | návrh nad zakázkou, která není, nebo nad zakázkou jiné firmy | 404, karta nevznikne |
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

/** Myšlení nad zakázkou (výchozí je zakázka scény) z podnětu `event`; vrátí model tahu. @param list<Reply> $replies */
function jobThought(Appointments $scene, array $replies, ?string $jobId = null): FakeModel
{
    $jobId ??= $scene->jobId;
    CompanyActions::run($scene->company, new RecordCue('job', $jobId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap($replies);
    app(AssistantTurns::class)->run($scene->company->id, 'job', $jobId, AssistantMode::Watcher);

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
        ->and($card->turn_id)->toBe($decision->turn_id)
        // Zákazník karty pro akce nad ní, které ho deklarují (ConcernsCustomer): zákazník zakázky.
        ->and(CompanyContext::run($this->scene->company->id, fn () => ProposalCustomer::of($card->id)))->toBe($this->scene->customerId);
});

it('otázka z myšlení nad zakázkou: další myšlení nad toutéž zakázkou ji má ve složce jako čekající', function () {
    jobThought($this->scene, [Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám Novákové připomenout fakturu?'], id: 'call_ask'), Reply::withText('Zeptala jsem se.')]);
    [$question] = jobCards($this->scene);

    $model = jobThought($this->scene, [ReplyTurns::silent()]);

    expect([$question->type, $question->subject_type, $question->subject_id])->toBe(['question', JobSubject::NAME, $this->scene->jobId])
        ->and($model->prompts()[0]->system)->toContain($question->id);
});

it('stejné čekající oznámení nad zakázkou se nepošle podruhé; nad jinou zakázkou projde (review #1177 L5)', function () {
    $other = Jobs::create($this->scene->company, $this->scene->customerId, 'Kuchyň Nováková');
    $notify = fn (string $id, ?string $job = null) => jobThought($this->scene, [Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Faktura za koupelnu pořád není.'], id: $id), ReplyTurns::silent()], $job);

    $notify('call_first');
    [$first] = jobCards($this->scene);
    $again = $notify('call_again');
    $elsewhere = $notify('call_other', $other);

    expect(ReplyTurns::results($again)[0][0])->toStartWith(sprintf(NotifyTradesmanTool::ALREADY_PENDING, $first->id))
        ->and(ReplyTurns::results($elsewhere)[0][0])->toStartWith(NotifyTradesmanTool::NOTIFIED)
        ->and(array_map(fn (Proposal $card) => $card->subject_id, jobCards($this->scene)))->toBe([$this->scene->jobId, $other]);
});

it('karta nad zakázkou, která není, nebo nad zakázkou jiné firmy nevznikne: 404 (review #1177 L3, L4)', function (Closure $job) {
    $id = $job();

    expect(fn () => Proposals::raise($this->scene->company, 'notice', ['text' => 'Hotovo.'], $id, subjectType: JobSubject::NAME))->toThrow(ModelNotFoundException::class)
        ->and(jobCards($this->scene))->toBe([]);
})->with([
    'zakázka není' => fn () => (string) Str::uuid7(),
    'zakázka jiné firmy' => fn () => Appointments::scene(Companies::create('Novák střechy'), '602333444')->jobId,
]);
