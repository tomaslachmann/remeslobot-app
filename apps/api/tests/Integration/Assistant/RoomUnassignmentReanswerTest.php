<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Zastavená odpověď (zakladatel: „Odpověď neodejde nikomu. Řemeslník uvidí, že byla zastavená, a Bára
 * pak odpoví Petrovi znovu, už ve správné místnosti.“). Konzument vidí jen commitnuté události.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    app(EventConsumers::class)->run();
    [$this->company] = Companies::two();
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->person = People::create($this->company, 'Jana', '+420731000111');
    $this->source = Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'first', 'Původní dotaz.', conversationKey: 'test'));
});

/** Běžící tah původní místnosti, přiřazení přijde během něj: odpověď se zařadí k Janě. */
function queueReplyDuringAssignment(mixed $test): string
{
    FakeModel::swap([
        function () use ($test) {
            expect(CompanyActions::run($test->company, new AssignRoom($test->source->roomId, $test->person))->ok())->toBeTrue();

            return ReplyTurns::call('Odpověď psaná při přiřazení.');
        },
        ReplyTurns::checkPasses(),
        ReplyTurns::call('Odpověď znovu ve správné místnosti.'),
        // Kontrola odpovědi v místnosti bez člověka, kam jde odepsat (e-mail); skrytá SMS ji nezavolá.
        ReplyTurns::checkPasses(),
    ]);
    Turns::run($test->company, $test->source->roomId);
    $reply = CompanyContext::run($test->company->id, fn () => RoomMessage::query()->where('reply_to_id', $test->source->messageId)->first());
    expect($reply?->status)->toBe(OutboundStatus::Queued)
        ->and($reply?->room_id)->not->toBe($test->source->roomId);

    return (string) $reply?->id;
}

function unassignRoom(Company $company, string $room, User $owner, ?string $key = null): void
{
    expect(CompanyActions::run($company, new UnassignRoom($room), $key ?? (string) Str::uuid7(), Actor::tradesman($company->id, $owner->id))->ok())->toBeTrue();
}

/** @return list<string> místnosti, nad kterými po událostech čeká job zákaznického tahu */
function reanswerJobs(Company $company): array
{
    Queue::fake();
    app(EventConsumers::class)->run();

    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Customer && $job->companyId === $company->id)
        ->map(fn (RunAssistantTurn $job) => $job->subjectId)->values()->all();
}

it('zastavená odpověď spustí právě jeden tah nad původní místností a ten odpoví znovu', function (string $channel, string $body) {
    if ($channel === 'email') {
        Outbound::registerTestModules();
        $this->source = Rooms::receive($this->company, new IncomingMessage('email', 'test', 'first-email', 'Původní dotaz.', conversationKey: 'test-email'));
    }
    app(EventConsumers::class)->run();
    $stopped = queueReplyDuringAssignment($this);
    app(EventConsumers::class)->run();

    unassignRoom($this->company, $this->source->roomId, $this->owner);

    expect(reanswerJobs($this->company))->toBe([$this->source->roomId]);
    Turns::run($this->company, $this->source->roomId);
    $turns = Turns::all($this->company);
    $replies = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('reply_to_id', $this->source->messageId)->whereKeyNot($stopped)->get());
    expect($turns)->toHaveCount(2)
        ->and($turns[1]->subject_id)->toBe($this->source->roomId)
        ->and($turns[1]->last_input_id)->toBe($this->source->messageId)
        ->and($replies)->toHaveCount(1)
        ->and($replies[0]->room_id)->toBe($this->source->roomId)
        ->and($replies[0]->body)->toBe($body)
        ->and(Rooms::message($this->company, $stopped)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(Turns::run($this->company, $this->source->roomId))->toBeFalse()
        ->and(Turns::all($this->company))->toHaveCount(2);
})->with([
    // Skryté číslo: SMS neznámému nedojde, jede záloha s předáním (dnešní produkce).
    'skrytá SMS' => ['sms', ReplyTurns::HANDOFF_TEXT],
    // Kanál, který místnost bez člověka doručí (e-mail v testu vždy, #244): Bára odpoví znovu sama (#478).
    'e-mail' => ['email', 'Odpověď znovu ve správné místnosti.'],
]);

it('druhý cyklus přiřazení a vrácení otevře jen nový tah, první zůstane beze změny', function () {
    app(EventConsumers::class)->run();
    queueReplyDuringAssignment($this);
    app(EventConsumers::class)->run();
    unassignRoom($this->company, $this->source->roomId, $this->owner);
    expect(reanswerJobs($this->company))->toBe([$this->source->roomId]);
    FakeModel::swap([
        function () {
            expect(CompanyActions::run($this->company, new AssignRoom($this->source->roomId, $this->person))->ok())->toBeTrue();

            return ReplyTurns::call('Odpověď z druhého přiřazení.');
        },
        ReplyTurns::checkPasses(),
        ReplyTurns::call('Odpověď po druhém vrácení.'),
    ]);
    Turns::run($this->company, $this->source->roomId);
    app(EventConsumers::class)->run();
    $reopenedFirst = Turns::all($this->company)[0]->reopened_at;

    unassignRoom($this->company, $this->source->roomId, $this->owner);

    expect(reanswerJobs($this->company))->toBe([$this->source->roomId]);
    [$first, $second] = Turns::all($this->company);
    expect($reopenedFirst)->not->toBeNull()
        ->and($first->reopened_at)->toBe($reopenedFirst)
        ->and($second->reopened_at)->not->toBeNull();
    Turns::run($this->company, $this->source->roomId);
    expect(Turns::all($this->company))->toHaveCount(3)
        ->and(Turns::all($this->company)[2]->last_input_id)->toBe($this->source->messageId);
});

it('nad místností přiřazeného člověka zastavení podnět nezaloží', function () {
    app(EventConsumers::class)->run();
    $stopped = queueReplyDuringAssignment($this);
    $target = Rooms::message($this->company, $stopped)->room_id;
    app(EventConsumers::class)->run();

    unassignRoom($this->company, $this->source->roomId, $this->owner);
    app(EventConsumers::class)->run();

    expect(CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('subject_id', $target)->count()))->toBe(0);
    Queue::assertNotPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectId === $target);
});

it('vrácení bez zastavené odpovědi spustí tah nad původní místností, ať vrácená zpráva nezůstane viset', function () {
    expect(CompanyActions::run($this->company, new AssignRoom($this->source->roomId, $this->person))->ok())->toBeTrue();
    app(EventConsumers::class)->run();

    unassignRoom($this->company, $this->source->roomId, $this->owner);

    expect(reanswerJobs($this->company))->toBe([$this->source->roomId]);
});

it('opakování vrácení se stejným klíčem druhý tah nespustí', function () {
    app(EventConsumers::class)->run();
    queueReplyDuringAssignment($this);
    app(EventConsumers::class)->run();
    $key = (string) Str::uuid7();

    unassignRoom($this->company, $this->source->roomId, $this->owner, $key);
    unassignRoom($this->company, $this->source->roomId, $this->owner, $key);

    expect(reanswerJobs($this->company))->toBe([$this->source->roomId])
        ->and(CompanyActions::events($this->company, 'room.unassigned'))->toHaveCount(1);
});
