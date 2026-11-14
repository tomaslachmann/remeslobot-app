<?php

use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms;

/*
 * Triáž #792 (chyba potvrzena, neopravuje se v #794): navazující tah nad Janinou vlastní zprávou běží ve chvíli, kdy se vrátí Petrovo přiřazení.
 * Petrovu zprávu ten tah nevzal, takže řemeslník u Petra nemá dostat předání „zákazník se nic nedozvěděl“.
 */
uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
});

it('navazující tah nad Janinou zprávou při vrácení Petra nezaloží předání do Petrovy místnosti (TODO(#792): dnes předání vznikne)', function () {
    $company = $this->scene->company;
    $jana = FollowUpTurns::room($company, '+420731000111');
    $handoff = FollowUpTurns::handoff($company, $jana);
    $petr = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'První dotaz Petra.', conversationKey: 'petr'));
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    $person = CompanyContext::run($company->id, fn () => (string) Room::query()->findOrFail($jana)->person_id);
    expect(CompanyActions::run($company, new AssignRoom($petr->roomId, $person))->ok())->toBeTrue();

    FollowUpTurns::run(FollowUpTurns::job(), [
        function () use ($company, $petr) {
            Rooms::receive($company, new IncomingMessage('sms', 'test', 'later', 'Petr píše dál.', conversationKey: 'petr'));
            CompanyActions::run($company, new UnassignRoom($petr->roomId), (string) Str::uuid7(), Actor::tradesman($company->id, $this->scene->workerId));

            return ReplyTurns::call('Řemeslník si to projde a ozve se vám.');
        },
        ReplyTurns::checkPasses(),
    ]);
    app(EventConsumers::class)->run();

    $subjects = CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'question')->where('idempotency_key', 'like', '%:handoff:last-resort')->pluck('subject_id')->all());
    expect($subjects)->not->toContain($petr->roomId);
})->todo();
