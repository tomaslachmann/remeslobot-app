<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Prompt;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Room\RoomUnassignmentSettlement;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rooms;
use Throwable;

/**
 * Scéna k vrácení přiřazení (#692): Petr je člověk z původní místnosti, Jana ta, ke které se jeho
 * zpráva omylem přiřadila. Jeho první dotaz je v Janině místnosti jen historií, další zpráva vstupem.
 */
final class RoomReturnScene
{
    public static function build(mixed $test): void
    {
        self::meet($test);
        self::assign($test);
        self::petrWrites($test);
    }

    /** Jana a Petr si píšou každý ve své místnosti, nic přiřazeného. */
    public static function meet(mixed $test): void
    {
        Queue::fake();
        Turns::registerTestModules();
        app()->bind(OutboundMessages::class, OutboundQueue::class);
        app(EventConsumers::class)->run();
        [$test->company] = Companies::two();
        $test->owner = Companies::user();
        Companies::addMember($test->company, $test->owner);
        $test->person = People::create($test->company, 'Jana', '+420731000111');
        $test->jana = Rooms::sms($test->company, '+420731000111', 'Zpráva Jany.');
        $test->petr = Rooms::receive($test->company, new IncomingMessage('sms', 'test', 'first', 'První dotaz Petra.', conversationKey: 'petr'));
    }

    public static function assign(mixed $test): void
    {
        expect(CompanyActions::run($test->company, new AssignRoom($test->petr->roomId, $test->person))->ok())->toBeTrue();
    }

    /** Petrova další zpráva po přiřazení: v Janině místnosti je vstupem tahu. */
    public static function petrWrites(mixed $test): void
    {
        $test->later = Rooms::receive($test->company, new IncomingMessage('sms', 'test', 'later', 'Petr píše dál.', conversationKey: 'petr'));
        expect($test->later->roomId)->toBe($test->jana->roomId);
        app(EventConsumers::class)->run();
    }

    public static function undo(mixed $test): void
    {
        expect(CompanyActions::run($test->company, new UnassignRoom($test->petr->roomId), (string) Str::uuid7(), Actor::tradesman($test->company->id, $test->owner->id))->ok())->toBeTrue();
    }

    /** @return list<string> místnosti, nad kterými po událostech čeká nový tah Báry */
    public static function turnJobs(mixed $test): array
    {
        Queue::fake();
        app(EventConsumers::class)->run();

        return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Customer && $job->companyId === $test->company->id)
            ->map(fn (RunAssistantTurn $job) => $job->subjectId)->values()->all();
    }

    /** @return list<Proposal> */
    public static function cards(mixed $test, string $type): array
    {
        return CompanyContext::run($test->company->id, fn () => array_values(Proposal::query()->where('type', $type)->orderBy('id')->get()->all()));
    }

    /** Zpráva Báry v Janině místnosti ve stavu „možná došla“, jako po výpadku poskytovatele. */
    public static function outboundUnknown(mixed $test, string $replyTo): RoomMessage
    {
        $id = (string) Str::uuid7();
        People::run($test->company, new InsertRow('room_messages', [
            'id' => $id, 'company_id' => $test->company->id, 'room_id' => $test->jana->roomId,
            'direction' => 'outbound', 'author_kind' => 'assistant', 'channel' => 'sms',
            'body' => 'Odpověď, u které se neví, jestli došla.', 'status' => 'unknown', 'initiated_by' => 'reply',
            'reply_to_id' => $replyTo, 'dispatch_after' => now()->subMinute(), 'local_date' => '2026-11-05', 'send_window' => 'company',
            'dispatched_room_id' => $test->jana->roomId,
        ]));

        return Rooms::message($test->company, $id);
    }

    /** @return list<RoomMessage> odchozí zprávy Janiny místnosti od nejstarší */
    public static function outbound(mixed $test): array
    {
        return CompanyContext::run($test->company->id, fn () => array_values(RoomMessage::query()->where('room_id', $test->jana->roomId)->where('direction', 'outbound')->orderBy('created_at')->orderBy('id')->get()->all()));
    }

    public static function replay(mixed $test): void
    {
        CompanyContext::run($test->company->id, fn () => app(RoomUnassignmentSettlement::class)->handle(self::lastEvent($test, 'room.unassigned')));
    }

    public static function lastEvent(mixed $test, string $type): StoredEvent
    {
        return CompanyContext::run($test->company->id, fn () => StoredEvent::fromRow(DB::table('domain_events')->where('type', $type)->orderByDesc('seq')->first(), app(EventTypes::class)));
    }

    /** Čas vrácení s mikrosekundami, které čas v události (milisekundy) nezachytí. */
    public static function returnedBetweenMilliseconds(mixed $test): void
    {
        $ms = self::lastEvent($test, 'room.unassigned')->payload['unassigned_at_ms'];
        DB::connection(Connections::OWNER)->update("update rooms set assignment_returned_at = to_timestamp(?::double precision / 1000) + interval '400 microseconds' where id = ?", [$ms, $test->jana->roomId]);
    }

    /** Stav odchozí zprávy Báry, jako by ji dispečer vzal v Janině místnosti. */
    public static function markOutbound(mixed $test, RoomMessage $message, OutboundStatus $status = OutboundStatus::Sent): void
    {
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['status' => $status->value, 'dispatched_room_id' => $test->jana->roomId]);
    }

    /** Pád workeru mezi odesláním a koncem tahu: odpověď je ve frontě, tah pořád běží. */
    public static function crashAfterReply(mixed $test): void
    {
        Turns::breakTurnEnd();
        try {
            Turns::run($test->company, $test->jana->roomId);
        } catch (Throwable) {
            // Konec tahu je rozbitý schválně.
        }
        Turns::repairInserts();
    }

    /** @return list<string> kdy byly znovu otevřené tahy firmy */
    public static function reopenedTurns(mixed $test): array
    {
        return array_values(array_filter(array_column(Turns::all($test->company), 'reopened_at')));
    }

    /** Přesune založení běžícího tahu nad Janinou místností na `$moment` (výraz nad sloupci `rooms`). */
    public static function moveTurn(mixed $test, string $moment): void
    {
        $room = $test->jana->roomId;
        DB::connection(Connections::OWNER)->update("update assistant_turns set created_at = (select {$moment} from rooms where id = ?) where subject_id = ? and state = 'running'", [$room, $room]);
    }

    /** Celý prompt jako text: i historie, kterou `Turns::inputsOf` nevidí. */
    public static function wholePrompt(Prompt $prompt): string
    {
        return print_r($prompt, true);
    }
}
