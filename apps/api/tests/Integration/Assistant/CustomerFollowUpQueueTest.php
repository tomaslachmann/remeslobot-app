<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\SubjectLock;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Rooms;

/*
 * Navazující tah přes skutečnou frontu (#731, review #737 kolo 2 B1): job jde databázovou frontou
 * a workerem, tedy přes middleware se zámkem subjektu i přes `failed()`. Volání `handle` přímo by
 * špatný typ jobu v zámku neodhalilo.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $company = $this->scene->company;
    $this->room = FollowUpTurns::room($company);
    $handoff = FollowUpTurns::handoff($company, $this->room);
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    $this->job = new RunFollowUpTurn($company->id, 'room', $this->room, AssistantMode::Customer, $handoff);
    FollowUpTurns::realQueue();
    dispatch($this->job);
});

function followUpQueueCount(string $table): int
{
    return DB::connection(Connections::OWNER)->table($table)->count();
}

it('job projde zámkem subjektu ve workeru a zákazník dostane odpověď', function () {
    FollowUpTurns::fake([ReplyTurns::call('Řemeslník se ozve.'), ReplyTurns::checkPasses()]);

    FollowUpTurns::work();

    expect(FollowUpTurns::outbound($this->scene->company, $this->room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Řemeslník se ozve.'])
        ->and(FollowUpTurns::turns($this->scene->company)[0]->state)->toBe('done')
        ->and(FollowUpTurns::queued())->toBe([])
        ->and(followUpQueueCount('failed_jobs'))->toBe(0);
});

it('obsazený zámek job vrátí do fronty a nic se nespustí', function () {
    $model = FollowUpTurns::fake([]);
    $held = Cache::store(config()->string('cache.lock_store'))->lock((new SubjectLock($this->job->companyId, 'room', $this->room))->key(), 60);
    expect($held->get())->toBeTrue();

    FollowUpTurns::work();
    $held->release();

    expect((int) DB::connection(Connections::OWNER)->table('queue_jobs')->value('available_at'))->toBeGreaterThan(time())
        ->and($model->prompts())->toBe([])
        ->and(FollowUpTurns::turns($this->scene->company))->toBe([])
        ->and(FollowUpTurns::queued())->toHaveCount(1)
        ->and(FollowUpTurns::queued()[0]->round)->toBe(0)
        ->and(followUpQueueCount('failed_jobs'))->toBe(0);
});

it('tah, který padá dokola, projde přes failed(): uklidí se a job zkusí další kolo', function () {
    $company = $this->scene->company;
    $input = Rooms::sms($company, '+420602111222', 'A kdy?');
    $foreign = app(TurnJournal::class)->start($company->id, AssistantMode::Customer, 'room', $this->room, null, (string) $input->messageId, 'v');
    FollowUpTurns::fake([]);

    foreach (range(1, 3) as $attempt) {
        FollowUpTurns::work();
    }

    $recover = DB::connection(Connections::OWNER)->table('queue_jobs')->get()->map(fn (object $row) => unserialize(json_decode((string) $row->payload, true)['data']['command']))->first(fn (object $job) => $job instanceof RecoverAssistantTurn);

    expect(followUpQueueCount('failed_jobs'))->toBe(1)
        ->and($recover?->turnId)->toBe($foreign?->id)
        ->and(array_column(FollowUpTurns::queued(), 'round'))->toBe([1]);
});

it('job, který vypršel ve frontě, projde přes failed() a zkusí další kolo', function () {
    FollowUpTurns::fake([]);
    $this->travel(RunAssistantTurn::RETRY_MINUTES + 1)->minutes();

    FollowUpTurns::work();

    expect(followUpQueueCount('failed_jobs'))->toBe(1)
        ->and(FollowUpTurns::queued())->toHaveCount(1)
        ->and(FollowUpTurns::queued()[0]->round)->toBe(1)
        ->and(FollowUpTurns::queued()[0]->proposalId)->toBe($this->job->proposalId);
});

it('nad kartou vymazaného člověka navazující tah nevznikne: job skončí bez tahu, modelu i předání', function () {
    $model = FollowUpTurns::fake([]);
    $before = FollowUpTurns::outbound($this->scene->company, $this->room);
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $this->job->proposalId)->update(['erased_at' => now()]);

    FollowUpTurns::work();

    expect(FollowUpTurns::turns($this->scene->company))->toBe([])
        ->and($model->prompts())->toBe([])
        ->and(FollowUpTurns::outbound($this->scene->company, $this->room))->toBe($before)
        ->and(FollowUpTurns::queued())->toBe([])
        ->and(followUpQueueCount('failed_jobs'))->toBe(0);
});
