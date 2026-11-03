<?php

namespace App\Domain\Rooms\Outbound\Dispatch;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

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
     * Po commitu zařazení pošle job, který zprávu odešle po konci okna na vrácení; zadrženou
     * zprávu nechá plánovači.
     *
     * @param  array<string, mixed>  $queued  výsledek zařazení (`message_id`, `dispatch_after`, `held_until`)
     */
    public static function whenDue(string $companyId, array $queued): void
    {
        if ($queued['held_until'] !== null || ! is_string($queued['message_id']) || ! is_string($queued['dispatch_after'])) {
            return;
        }
        dispatch(new self($companyId, $queued['message_id']))->afterCommit()->delay(CarbonImmutable::parse($queued['dispatch_after']));
    }

    public function handle(Dispatcher $dispatcher): void
    {
        $dispatcher->dispatchQueued($this->companyId, $this->messageId);
    }
}
