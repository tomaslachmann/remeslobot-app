<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Script\Script;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;

/** Bára nabídla zákazníkovi scény čas (#714), v testech podržení a sloučení. */
final class TimeOfferFixtures
{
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
