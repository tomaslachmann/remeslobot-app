<?php

namespace Tests\Support\Assistant;

use App\Domain\Appointments\Offers\RecordTimeOffers;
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
}
