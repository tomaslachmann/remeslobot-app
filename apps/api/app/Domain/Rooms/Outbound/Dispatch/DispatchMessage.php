<?php

namespace App\Domain\Rooms\Outbound\Dispatch;

use App\Domain\Actions\Result;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Time\DatabaseTime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * Odeslání jedné zprávy ve frontě hned po konci okna na vrácení, ať odpověď ve výloze nečeká
 * na další minutu plánovače. Opakování je bezpečné: dispečer vezme jen zprávu ve frontě
 * a pokus, který už se odesílá, znovu nepošle. Zprávu zadrženou tichými hodinami a ztracený
 * job dožene plánovač ({@see DispatchCommand}).
 */
final class DispatchMessage implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $companyId, public string $messageId) {}

    /**
     * Časy zařazení pro {@see self::whenDue()} ve výsledku akce, která zprávu dala do fronty
     * (první zařazení i nový pokus).
     *
     * @return array{dispatch_after: string|null, held_until: string|null}
     */
    public static function times(RoomMessage $message): array
    {
        return [
            'dispatch_after' => $message->dispatch_after?->toIso8601ZuluString('microsecond'),
            'held_until' => $message->held_until?->toIso8601ZuluString('microsecond'),
        ];
    }

    /** Po provedeném (ne zopakovaném) zařazení naplánuje odeslání ({@see self::whenDue()}); výsledek vrátí. */
    public static function afterQueued(string $companyId, Result $queued): Result
    {
        if ($queued->ok() && ! $queued->replayed) {
            self::whenDue($companyId, $queued->data);
        }

        return $queued;
    }

    /**
     * Po commitu zařazení pošle job, který zprávu odešle po konci okna na vrácení; zadrženou
     * zprávu nechá plánovači. Zpoždění je relativní k hodinám databáze, ze kterých je `dispatch_after`
     * i převzetí (#756 A5), zaokrouhlené nahoru: job nepřijde dřív, než je zpráva zralá, ať odpověď
     * nečeká na minutový plánovač.
     *
     * @param  array<string, mixed>  $queued  výsledek zařazení (`message_id`, `dispatch_after`, `held_until`)
     */
    public static function whenDue(string $companyId, array $queued): void
    {
        if ($queued['held_until'] !== null || ! is_string($queued['message_id']) || ! is_string($queued['dispatch_after'])) {
            return;
        }
        $wait = DatabaseTime::secondsUntil(Carbon::parse($queued['dispatch_after']), app(RoomTimeline::class)->clock());
        dispatch(new self($companyId, $queued['message_id']))->afterCommit()->delay(max(0, $wait));
    }

    public function handle(Dispatcher $dispatcher): void
    {
        $dispatcher->dispatchQueued($this->companyId, $this->messageId);
    }
}
