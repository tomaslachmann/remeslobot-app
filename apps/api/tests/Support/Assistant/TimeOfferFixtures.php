<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Appointments\Offers\RecordTimeOffers;
use App\Domain\Assistant\Script\Script;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms\RecordingOutbound;

/** Čas, který Bára zákazníkovi scény nabídla (#714), v testech podržení. */
final class TimeOfferFixtures
{
    public static function markStatus(string $messageId, string $status): void
    {
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $messageId)->update(['status' => $status]);
    }

    /** @return list<array{worker_user_id: string, kind: string, starts_at: string, ends_at: string}> */
    public static function rows(Appointments $scene, TimeRange $during, string $kind = 'survey', ?string $workerId = null): array
    {
        return [['worker_user_id' => $workerId ?? $scene->workerId, 'kind' => $kind, 'starts_at' => $during->start->toIso8601String(), 'ends_at' => $during->end->toIso8601String()]];
    }

    /** Bára nabídla `$during` zákazníkovi scény zprávou ve stavu `$status`; vrátí ID zprávy. */
    public static function offer(Appointments $scene, TimeRange $during, string $status = 'sent', string $kind = 'survey', ?string $workerId = null): string
    {
        $message = RecordingOutbound::write($scene->company, HoldTurns::room($scene));
        self::markStatus($message, $status);
        CompanyActions::run($scene->company, new RecordTimeOffers($scene->customerId, $message, CarbonImmutable::now()->toIso8601String(), self::rows($scene, $during, $kind, $workerId)));

        return $message;
    }

    /**
     * Bára v tahu nabídne první čas ze scénáře v čase `$at`; volající přibije stejný čas do {@see ScriptClock::pin()},
     * jinak by slot v tahu nebyl. Vrátí místnost a nabídnutý čas.
     *
     * @return array{0: string, 1: TimeRange}
     */
    public static function offerInTurn(Appointments $scene, CarbonImmutable $at): array
    {
        $room = HoldTurns::room($scene);
        $slot = app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', $at)->slots[1];
        FakeModel::swap([ReplyTurns::call('Můžu {claim:1}.', [['kind' => 'slot', 'slot_id' => $slot->id]]), ReplyTurns::checkPasses()]);
        Turns::run($scene->company, $room);

        return [$room, $slot->during];
    }

    /** Poslední karta ke schválení firmy scény. */
    public static function approvalCard(Appointments $scene): string
    {
        return (string) CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderByDesc('created_at')->value('id'));
    }
}
